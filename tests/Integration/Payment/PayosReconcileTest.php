<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Database\UtcMySqlConnection;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReconciler;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PayosGateway;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Đối soát payOS (M4): adapter thật, HTTP giả, pipeline và DB thật.
 *
 * @group integration
 */
final class PayosReconcileTest extends TestCase
{
    use BookingFixtureTrait;

    private const KEY = 'payos-reconcile-checksum';
    private const CONFIG = [
        'enabled_providers' => ['payos', 'fake'],
        'fake' => ['secret' => 'reconcile-fake-secret'],
        'payos' => [
            'client_id' => 'reconcile-client', 'api_key' => 'reconcile-api-key', 'checksum_key' => self::KEY,
            'return_base_url' => 'http://localhost:8080', 'max_amount_vnd' => '100000000',
        ],
    ];
    private const PAYER = 'PAYER-NAME-SENTINEL';

    private UtcMySqlConnection $database;
    private TokenVault $vault;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->database = LaravelConnection::on($this->pdo);
        $this->vault = TokenVault::fromKeySpec('k1:' . base64_encode(str_repeat('a', 32)));
        $this->lockAndSnapshot();
        $this->assertSame([], $this->baseline['payment_transactions'], 'Fail-closed trước DML: reconciler global không được đụng attempt ngoài fixture.');
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('PayosReconcileTest');
    }

    public function testFirstQueryWaits30Seconds(): void
    {
        $fx = $this->attempt();

        $row = $this->row($fx['id']);
        $this->assertSame(30, (int) $this->pdo->query(
            "SELECT TIMESTAMPDIFF(SECOND, created_at, next_reconcile_at) FROM payment_transactions WHERE id = {$fx['id']}"
        )->fetchColumn(), (string) $row['next_reconcile_at']);
        $this->assertSame(0, $this->runWith($this->registry(fn () => $this->fail('Chưa tới hạn hỏi.')))['claimed']);
    }

    public function testQueryConfirmsWhenWebhookMissing(): void
    {
        $fx = $this->attempt();

        $run = $this->reconcile($fx, 'PAID', $fx['amount']);

        $this->assertSame([1, 1, 0], [$run['queried'], $run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['succeeded', $fx['amount'], 'FT' . $fx['ref'], '2026-11-29 15:44:18.000000', 'settled', null],
            [
                $row['status'], (int) $row['captured_amount_vnd'], $row['gateway_transaction_id'],
                $row['provider_paid_at'], $row['reconciliation_state'], $row['next_reconcile_at'],
            ]
        );
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame(1, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
        $stored = $this->pdo->query("SELECT safe_payload FROM payment_notifications WHERE transaction_id = {$fx['id']}")->fetchColumn();
        $this->assertStringContainsString('"payos_status": "PAID"', (string) $stored);
        $this->assertStringNotContainsString(self::PAYER, (string) $stored);
    }

    /** @return array<string,array{0:bool}> */
    public static function orders(): array
    {
        return ['webhook trước' => [true], 'tra cứu trước' => [false]];
    }

    #[DataProvider('orders')]
    public function testWebhookAndQueryConfirmOnce(bool $webhookFirst): void
    {
        $fx = $this->attempt();
        if ($webhookFirst) {
            $this->webhook($fx);
            // Ép hỏi lại sau khi webhook đã chốt.
            $this->pdo->exec("UPDATE payment_transactions SET reconciliation_state = 'pending' WHERE id = {$fx['id']}");
            $this->reconcile($fx, 'PAID', $fx['amount']);
        } else {
            $this->reconcile($fx, 'PAID', $fx['amount']);
            $this->webhook($fx);
        }

        $row = $this->row($fx['id']);
        $this->assertSame(['succeeded', 'settled'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame(1, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
        $this->assertSame(0, $this->countWhere('payment_reviews', 'transaction_id', $fx['id']));
    }

    /** @return array<string,array{0:string}> */
    public static function closedStatuses(): array
    {
        return ['khách hủy' => ['CANCELLED'], 'link hết hạn' => ['EXPIRED']];
    }

    #[DataProvider('closedStatuses')]
    public function testUnpaidClosedLinkUnlocksAnotherGateway(string $status): void
    {
        $fx = $this->attempt();

        $this->reconcile($fx, $status, 0);

        $row = $this->row($fx['id']);
        $this->assertSame(['failed', 'settled'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame('pending', $this->pay($fx, 'fake')['status']);
    }

    /**
     * Khách hủy link A, mở link B, rồi tiền vẫn tới A khi đơn còn hạn: đơn xác nhận bằng A (luật pipeline sẵn có),
     * B bị đóng nhưng vẫn được hỏi, nên khoản trả vào B là thu trùng và có yêu cầu hoàn.
     */
    public function testMoneyOnCancelledLinkConfirmsAndSecondPaymentIsRefunded(): void
    {
        $first = $this->attempt();
        $this->reconcile($first, 'CANCELLED', 0);
        $view = $this->pay($first, 'payos');
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code = ?');
        $statement->execute([$view['paymentCode']]);
        $row = $statement->fetch();
        $second = ['id' => (int) $row['id'], 'ref' => (string) $row['merchant_ref']] + $first;

        $this->webhook($first);

        $this->assertSame('confirmed', $this->bookingByCode($first['bookingCode'])['status']);
        $closed = $this->row($second['id']);
        $this->assertSame(['expired', 'pending'], [$closed['status'], $closed['reconciliation_state']]);

        $this->reconcile($second, 'PAID', $second['amount']);

        $this->assertSame('succeeded', $this->row($second['id'])['status']);
        $this->assertSame(1, $this->countWhere('refunds', 'transaction_id', $second['id']));
        $this->assertSame(0, $this->countWhere('refunds', 'transaction_id', $first['id']));
        $this->assertSame(1, $this->countWhere('tickets', 'booking_id', $first['booking_id']));
    }

    public function testCannotSwitchProviderWhileUnknown(): void
    {
        $fx = $this->attempt(503);
        $this->assertSame('unknown', $this->row($fx['id'])['status']);

        $this->assertPayBlocked($fx);
    }

    public function testPendingKeepsAttemptActiveAndAsksAgainIn30Seconds(): void
    {
        $fx = $this->attempt();

        $run = $this->reconcile($fx, 'PENDING', 0);

        $this->assertSame([1, 0], [$run['deferred'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(['pending', 'pending'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame(30, (int) $this->pdo->query(
            "SELECT TIMESTAMPDIFF(SECOND, last_queried_at, next_reconcile_at) FROM payment_transactions WHERE id = {$fx['id']}"
        )->fetchColumn());
        $this->assertPayBlocked($fx);
    }

    public function testNotFoundKeepsAttemptActive(): void
    {
        $fx = $this->attempt();

        $run = $this->runDue($fx, $this->registry(
            static fn (Request $request, Factory $http) => $http->response(['code' => '101', 'desc' => 'x'])
        ));

        $this->assertSame([1, 0], [$run['deferred'], $run['failed']]);
        $this->assertSame('pending', $this->row($fx['id'])['status']);
        $this->assertSame(0, $this->countWhere('payment_reviews', 'transaction_id', $fx['id']));
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT signature_valid FROM payment_notifications WHERE transaction_id = {$fx['id']}"
        )->fetchColumn());
    }

    public function testUnderpaidHoldsForReviewWithoutRefund(): void
    {
        $fx = $this->attempt();

        $run = $this->reconcile($fx, 'UNDERPAID', $fx['amount'] - 1000);

        $this->assertSame([1, 0], [$run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['pending', null, 'manual_review'],
            [$row['status'], $row['captured_amount_vnd'], $row['reconciliation_state']]
        );
        $this->assertSame(0, $this->countWhere('refunds', 'transaction_id', $fx['id']));
        $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertPayBlocked($fx);
    }

    public function testPaidAfterBookingExpiredRequestsRefund(): void
    {
        $fx = $this->attempt();
        $this->pdo->exec("UPDATE bookings SET expires_at = UTC_TIMESTAMP(6) WHERE id = {$fx['booking_id']}");
        (new BookingService(LaravelConnection::on($this->pdo)))->expireDueBookings($fx['showtimeId']);

        $this->reconcile($fx, 'PAID', $fx['amount']);

        $this->assertSame('expired', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame(1, $this->countWhere('refunds', 'transaction_id', $fx['id']));
        $this->assertSame(0, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
        $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);
    }

    public function testQueryFailureLogsReasonOnly(): void
    {
        $fx = $this->attempt();
        $log = (string) tempnam(sys_get_temp_dir(), 'reconcile-');
        $previous = ini_set('error_log', $log);
        try {
            $run = $this->runDue($fx, $this->registry(
                static fn (Request $request, Factory $http) => $http->response(self::PAYER, 429)
            ));
            $written = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertSame(1, $run['failed']);
        $this->assertStringContainsString(
            '[reconcile-payments] query_failed provider=payos attempt=' . $fx['id'] . ' reason=http_429',
            $written
        );
        foreach ([self::PAYER, self::KEY, 'reconcile-api-key', $fx['ref']] as $private) {
            $this->assertStringNotContainsString($private, $written);
        }
        $this->assertSame(['pending', 'pending'], [$this->row($fx['id'])['status'], $this->row($fx['id'])['reconciliation_state']]);
    }

    public function testClosedBookingPendingLinkIsCancelled(): void
    {
        $fx = $this->attempt();
        $this->cancelBooking($fx);
        $calls = [];

        $run = $this->reconcileThenCancel($fx, 'PENDING', ['code' => '00'], $calls);

        $this->assertSame(['GET', 'POST'], array_column($calls, 0));
        $this->assertStringEndsWith('/v2/payment-requests/' . $fx['ref'] . '/cancel', $calls[1][1]);
        $this->assertSame([1, 0], [$run['deferred'], $run['failed']]);
        // Response hủy không đổi trạng thái: lượt vẫn chờ query xác nhận.
        $this->assertSame('pending', $this->row($fx['id'])['reconciliation_state']);

        $this->reconcile($fx, 'CANCELLED', 0);

        $row = $this->row($fx['id']);
        $this->assertSame([null, 'settled'], [$row['captured_amount_vnd'], $row['reconciliation_state']]);
        $this->assertSame(0, $this->countWhere('payment_reviews', 'transaction_id', $fx['id']));
    }

    public function testOpenBookingLinkNotCancelled(): void
    {
        $fx = $this->attempt();
        $calls = [];

        $this->reconcileThenCancel($fx, 'PENDING', ['code' => '00'], $calls);

        $this->assertSame(['GET'], array_column($calls, 0));
    }

    /** Quá 24 giờ lượt rời hàng đối soát: không còn lượt query nào xác nhận kết quả hủy nên không gọi hủy. */
    public function testNoCancelWhenAttemptLeavesReconcileQueue(): void
    {
        $fx = $this->attempt();
        $this->cancelBooking($fx);
        $this->pdo->exec("UPDATE payment_transactions SET created_at = created_at - INTERVAL 25 HOUR WHERE id = {$fx['id']}");
        $calls = [];

        $this->reconcileThenCancel($fx, 'PENDING', ['code' => '00'], $calls);

        $this->assertSame(['GET'], array_column($calls, 0));
        $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);
    }

    public function testNoCancelWhenBudgetShort(): void
    {
        $fx = $this->attempt();
        $this->cancelBooking($fx);
        $calls = [];

        // Query tốn hơn phần dư của ngân sách 7 giây nên không còn đủ một lượt gọi cổng.
        $this->reconcileThenCancel($fx, 'PENDING', ['code' => '00'], $calls, 7, 2_100_000);

        $this->assertSame(['GET'], array_column($calls, 0));
        $this->assertSame('pending', $this->row($fx['id'])['reconciliation_state']);
        // Lượt kế của scheduler hỏi và hủy ngay, không chờ thêm nhịp giãn cách.
        $this->assertSame(1, (int) $this->pdo->query("SELECT next_reconcile_at <= UTC_TIMESTAMP(6)
            FROM payment_transactions WHERE id = {$fx['id']}")->fetchColumn());
    }

    public function testCancelFailureKeepsAttemptScheduled(): void
    {
        $fx = $this->attempt();
        $this->cancelBooking($fx);
        $calls = [];
        $log = (string) tempnam(sys_get_temp_dir(), 'reconcile-');
        $previous = ini_set('error_log', $log);
        try {
            $run = $this->reconcileThenCancel($fx, 'PENDING', ['code' => '231', 'desc' => self::PAYER], $calls);
            $written = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertSame(0, $run['failed'], 'Query vẫn thành công.');
        $this->assertStringContainsString(
            '[reconcile-payments] cancel_failed provider=payos attempt=' . $fx['id'] . ' reason=api_231',
            $written
        );
        foreach ([self::PAYER, self::KEY, 'reconcile-api-key', $fx['ref']] as $private) {
            $this->assertStringNotContainsString($private, $written);
        }
        $row = $this->row($fx['id']);
        $this->assertSame('pending', $row['reconciliation_state']);
        $this->assertNotNull($row['next_reconcile_at']);
        $this->assertNull($row['reconcile_locked_until']);
    }

    public function testPaidBeforeCancelBecomesLateCapture(): void
    {
        $fx = $this->attempt();
        $this->cancelBooking($fx);
        $calls = [];
        // Khách trả giữa lượt query và lượt hủy: cổng không hủy được.
        $this->reconcileThenCancel($fx, 'PENDING', ['code' => '231'], $calls);

        $this->reconcile($fx, 'PAID', $fx['amount']);

        $this->assertSame('cancelled', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame('succeeded', $this->row($fx['id'])['status']);
        $this->assertSame(1, $this->countWhere('refunds', 'transaction_id', $fx['id']));
        $this->assertSame(0, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
    }

    private function cancelBooking(array $fx): void
    {
        (new BookingService(LaravelConnection::on($this->pdo)))
            ->cancelPending($fx['userId'], $fx['sessionId'], $fx['bookingCode']);
    }

    /**
     * Một lượt đối soát: query trả `$status` chưa có tiền, yêu cầu hủy trả `$cancel`.
     *
     * @param array<string,mixed>            $cancel
     * @param list<array{0:string,1:string}> $calls method và URL theo thứ tự gọi
     * @return array<string,int>
     */
    private function reconcileThenCancel(
        array $fx,
        string $status,
        array $cancel,
        array &$calls,
        int $budget = 20,
        int $queryMicroseconds = 0
    ): array {
        $data = [
            'amount' => $fx['amount'], 'amountPaid' => 0, 'orderCode' => (int) $fx['ref'], 'status' => $status,
            'transactions' => [],
        ];
        $this->pdo->exec("UPDATE payment_transactions SET next_reconcile_at = NULL WHERE id = {$fx['id']}");
        $registry = $this->registry(function (Request $request, Factory $http) use ($data, $cancel, &$calls, $queryMicroseconds) {
            $this->assertFalse($this->pdo->inTransaction(), 'Gọi cổng ngoài transaction.');
            $calls[] = [$request->method(), $request->url()];
            if ($request->method() === 'POST') {
                return $http->response($cancel);
            }
            usleep($queryMicroseconds);

            return $http->response(['code' => '00', 'data' => $data, 'signature' => $this->sign($data)]);
        });

        return (new PaymentReconciler(
            $this->database,
            $registry,
            new PaymentService($this->database, $registry, $this->vault)
        ))->run(20, $budget);
    }

    /** @return array{id:int,booking_id:int,bookingCode:string,showtimeId:int,sessionId:int,userId:int,ref:string,amount:int} */
    private function attempt(int $createStatus = 200): array
    {
        $fixture = $this->makeFixture();
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fixture['showtimeId'], [$fixture['seats'][0]]);
        $bookingCode = (new BookingService(LaravelConnection::on($this->pdo)))
            ->createFromHold($customer['sessionId'], $customer['userId'], $hold)['code'];
        $fx = ['bookingCode' => $bookingCode, 'showtimeId' => $fixture['showtimeId']] + $customer;
        $view = $this->pay($fx, 'payos', $createStatus);
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code = ?');
        $statement->execute([$view['paymentCode']]);
        $row = $statement->fetch();

        return $fx + [
            'id' => (int) $row['id'], 'booking_id' => (int) $row['booking_id'], 'ref' => (string) $row['merchant_ref'],
            'amount' => (int) $row['amount_vnd'],
        ];
    }

    /** @return array{outcome:string, paymentCode:string, redirectUrl:?string, status:string} */
    private function pay(array $fx, string $provider, int $createStatus = 200): array
    {
        $registry = $this->registry(function (Request $request, Factory $http) use ($createStatus) {
            $data = [
                'amount' => $request['amount'], 'checkoutUrl' => PayosGateway::CHECKOUT_PREFIX . 'abc123',
                'expiredAt' => $request['expiredAt'], 'orderCode' => $request['orderCode'],
            ];

            return $http->response(['code' => '00', 'data' => $data, 'signature' => $this->sign($data)], $createStatus);
        });

        return (new PaymentService($this->database, $registry, $this->vault))
            ->startAttempt($fx['bookingCode'], $provider, $fx['userId'], $fx['sessionId']);
    }

    private function assertPayBlocked(array $fx): void
    {
        try {
            $this->pay($fx, 'fake');
            $this->fail('Không được đổi cổng khi lượt cũ chưa ngã ngũ.');
        } catch (PaymentException $e) {
            $this->assertSame(PaymentException::ATTEMPT_IN_PROGRESS, $e->reason());
        }
    }

    private function webhook(array $fx): void
    {
        $data = [
            'orderCode' => (int) $fx['ref'], 'amount' => $fx['amount'], 'reference' => 'FT' . $fx['ref'],
            'transactionDateTime' => '2026-11-29 22:44:18', 'currency' => 'VND', 'code' => '00',
            'counterAccountName' => self::PAYER,
        ];
        $registry = $this->registry(fn () => $this->fail('Webhook không gọi payOS.'));
        $verified = $registry->forProvider('payos')
            ->verifyNotification([], ['data' => $data, 'signature' => $this->sign($data)], '');
        (new PaymentService($this->database, $registry, $this->vault))->applyVerified('payos', $verified, '{}', 'ipn');
    }

    /** @return array<string,int> */
    private function reconcile(array $fx, string $status, int $paid): array
    {
        $transactions = $paid > 0 ? [[
            'amount' => $paid, 'counterAccountName' => self::PAYER, 'reference' => 'FT' . $fx['ref'],
            'transactionDateTime' => '2026-11-29T22:44:18+07:00', 'virtualAccountName' => null,
        ]] : [];
        $data = [
            'amount' => $fx['amount'], 'amountPaid' => $paid, 'orderCode' => (int) $fx['ref'], 'status' => $status,
            'transactions' => $transactions,
        ];

        return $this->runDue($fx, $this->registry(function (Request $request, Factory $http) use ($data) {
            // Gọi cổng ngoài transaction và sau khi đã claim.
            $this->assertFalse($this->pdo->inTransaction());

            return $http->response(['code' => '00', 'data' => $data, 'signature' => $this->sign($data)]);
        }));
    }

    /** @return array<string,int> */
    private function runDue(array $fx, PaymentGatewayRegistry $registry): array
    {
        $this->pdo->exec("UPDATE payment_transactions SET next_reconcile_at = NULL WHERE id = {$fx['id']}");

        return $this->runWith($registry);
    }

    /** @return array<string,int> */
    private function runWith(PaymentGatewayRegistry $registry): array
    {
        return (new PaymentReconciler(
            $this->database,
            $registry,
            new PaymentService($this->database, $registry, $this->vault)
        ))->run();
    }

    private function registry(\Closure $handler): PaymentGatewayRegistry
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(static fn (Request $request) => $handler($request, $http));

        return PaymentGatewayRegistry::fromConfig(self::CONFIG, 'test', [], $http);
    }

    /** @param array<string,mixed> $data */
    private function sign(array $data): string
    {
        ksort($data);
        $pairs = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                foreach ($value as &$item) {
                    ksort($item);
                }
                unset($item);
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $pairs[] = $key . '=' . $value;
        }

        return hash_hmac('sha256', implode('&', $pairs), self::KEY);
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch();
    }

    private function countWhere(string $table, string $column, int $value): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table} WHERE {$column} = {$value}")->fetchColumn();
    }
}
