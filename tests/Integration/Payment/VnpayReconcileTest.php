<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\PaymentGateway;
use App\Database\UtcMySqlConnection;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReconciler;
use App\Services\Payment\PaymentService;
use App\Services\Payment\VnpayGateway;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Đối soát lượt VNPay bằng kết quả query đã chuẩn hóa (M3b): cổng giả đứng thay adapter, pipeline và DB thật.
 *
 * @group integration
 */
final class VnpayReconcileTest extends TestCase
{
    use BookingFixtureTrait;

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
        $this->tearDownHoldFixture('VnpayReconcileTest');
    }

    public function testQueryRecoversWhenIpnBlocked(): void
    {
        $fx = $this->attempt();

        $run = $this->reconcile(new QueryResult('captured', 75000, [], '14900001', '2026-11-29 08:00:00.000000'));

        $this->assertSame([1, 1, 0], [$run['queried'], $run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['succeeded', 75000, '14900001', 'settled', null],
            [$row['status'], (int) $row['captured_amount_vnd'], $row['gateway_transaction_id'], $row['reconciliation_state'], $row['next_reconcile_at']]
        );
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame(1, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
    }

    public function testQueryCaptureWithoutTransactionNoConfirms(): void
    {
        $fx = $this->attempt();

        $this->reconcile(new QueryResult('captured', 75000, []));

        $row = $this->row($fx['id']);
        $this->assertSame(['succeeded', null, 'settled'], [$row['status'], $row['gateway_transaction_id'], $row['reconciliation_state']]);
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
    }

    public function testQueryFailedUnlocksRetry(): void
    {
        $fx = $this->attempt();

        $this->reconcile(new QueryResult('failed', null, [], null, null, 75000));

        $row = $this->row($fx['id']);
        $this->assertSame(['failed', 'settled'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame('pending', $this->pay($fx)['status']);
    }

    #[DataProvider('undecidedStatuses')]
    public function testQueryPendingAndNotFoundKeepAttemptActive(string $status): void
    {
        $fx = $this->attempt();

        $run = $this->reconcile(new QueryResult($status, null, []));

        $this->assertSame([1, 0], [$run['deferred'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(['pending', 'pending'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame(0, $this->countWhere('payment_reviews', 'transaction_id', $fx['id']));
        $this->assertPayBlocked($fx);
    }

    public static function undecidedStatuses(): array
    {
        return ['pending' => ['pending'], 'not found' => ['not_found'], 'unknown' => ['unknown']];
    }

    public function testQuerySuspectHoldsForReview(): void
    {
        $fx = $this->attempt();
        $codes = [
            'vnp_ResponseCode' => '00', 'vnp_TransactionStatus' => '07', 'vnp_TransactionType' => '01',
            'vnp_TransactionNo' => '14900002',
        ];

        $run = $this->reconcile(new QueryResult('suspect', null, $codes + [
            'vnp_SecureHash' => 'không-được-lưu', 'vnp_Message' => 'không-được-lưu',
        ], null, null, 75000));

        $this->assertSame([1, 0], [$run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['pending', null, 'manual_review', null],
            [$row['status'], $row['captured_amount_vnd'], $row['reconciliation_state'], $row['next_reconcile_at']]
        );
        $this->assertSame([['unknown_outcome', 'provider_suspect']], $this->reviews($fx['id']));
        $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
        $payload = json_decode((string) $this->pdo->query(
            'SELECT safe_payload FROM payment_notifications WHERE transaction_id = ' . $fx['id']
        )->fetchColumn(), true, 4, JSON_THROW_ON_ERROR);
        $expected = ['status' => 'suspect', 'captured_amount_vnd' => null] + $codes;
        ksort($expected);
        ksort($payload);
        $this->assertSame($expected, $payload);
        $this->assertPayBlocked($fx);
    }

    #[DataProvider('mismatchStatuses')]
    public function testQueryWithWrongAmountRecordsMismatch(string $status): void
    {
        $fx = $this->attempt();

        $this->reconcile(new QueryResult($status, null, [], null, null, 76000));

        $row = $this->row($fx['id']);
        $this->assertSame(['pending', null, 'manual_review'], [$row['status'], $row['captured_amount_vnd'], $row['reconciliation_state']]);
        $this->assertSame([['amount_mismatch', 'amount_mismatch_without_capture']], $this->reviews($fx['id']));
        $this->assertSame(0, $this->countWhere('refunds', 'transaction_id', $fx['id']));
        $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
    }

    public static function mismatchStatuses(): array
    {
        return ['failed' => ['failed'], 'pending' => ['pending'], 'suspect' => ['suspect']];
    }

    public function testQueryAfterExpiryRecordsLateCapture(): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare('UPDATE bookings SET expires_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$fx['booking_id']]);
        $this->assertSame(1, (new BookingService(LaravelConnection::on($this->pdo)))->expireDueBookings($fx['showtimeId']));

        $this->reconcile(new QueryResult('captured', 75000, [], '14900003'));

        $row = $this->row($fx['id']);
        $this->assertSame(['succeeded', 'manual_review'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame([['late_capture', 'late_capture']], $this->reviews($fx['id']));
        $this->assertSame(1, $this->countWhere('refunds', 'transaction_id', $fx['id']));
        $this->assertSame(0, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
    }

    #[DataProvider('ipnOutcomesDuringQuery')]
    public function testCapturedQueryIsNotLostWhenIpnArrivesDuringQuery(string $ipnOutcome): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];

        $run = $this->reconcile(new QueryResult('captured', 75000, [], '14900004'), function () use ($ref, $ipnOutcome): void {
            $ipn = new VerifiedNotification($ref, null, 75000, $ipnOutcome, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
        });

        $this->assertSame([1, 0], [$run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['succeeded', 75000, 'settled', null],
            [$row['status'], (int) $row['captured_amount_vnd'], $row['reconciliation_state'], $row['reconcile_locked_by']]
        );
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame(1, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
        $this->assertSame(2, $this->countWhere('payment_notifications', 'transaction_id', $fx['id']));
    }

    public static function ipnOutcomesDuringQuery(): array
    {
        return ['IPN thất bại' => [VerifiedNotification::FAILED], 'IPN đã thu' => [VerifiedNotification::CAPTURED]];
    }

    public function testFailedIpnDuringQueryIsSettledByThatQuery(): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];

        $this->reconcile(new QueryResult('failed', null, []), function () use ($ref): void {
            $ipn = new VerifiedNotification($ref, null, 75000, VerifiedNotification::FAILED, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
            $this->assertNotNull($this->pdo->query('SELECT reconcile_locked_by FROM payment_transactions')->fetchColumn(),
                'IPN không được xóa lease đang còn hạn.');
        });

        $row = $this->row($fx['id']);
        $this->assertSame(['failed', 'settled', null], [$row['status'], $row['reconciliation_state'], $row['reconcile_locked_by']]);
    }

    #[DataProvider('undecidedStatuses')]
    public function testMismatchedQueryNeverMovesCreatingAttempt(string $status): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare("UPDATE payment_transactions SET status = 'creating', payment_url_ciphertext = NULL,
            created_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 61 SECOND) WHERE id = ?")->execute([$fx['id']]);

        $this->reconcile(new QueryResult($status, null, [], null, null, 76000));

        $row = $this->row($fx['id']);
        $this->assertSame(['creating', 'manual_review'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame([['amount_mismatch', 'amount_mismatch_without_capture']], $this->reviews($fx['id']));
    }

    public function testSuspectWithDifferentProviderCodesIsAuditedAgain(): void
    {
        $fx = $this->attempt();
        $suspect = static fn (string $code): QueryResult => new QueryResult('suspect', null, ['vnp_TransactionStatus' => $code]);

        foreach (['07', '04', '04'] as $code) {
            $this->pdo->prepare("UPDATE payment_transactions SET reconciliation_state = 'pending', next_reconcile_at = NULL
                WHERE id = ?")->execute([$fx['id']]);
            $this->assertSame(0, $this->reconcile($suspect($code))['failed']);
        }

        $this->assertSame(2, $this->countWhere('payment_notifications', 'transaction_id', $fx['id']));
        $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);
    }

    /** Một lượt đối soát với cổng giả trả đúng `$result`. @return array<string,int> */
    private function reconcile(QueryResult $result, ?\Closure $duringQuery = null): array
    {
        $registry = $this->registry($result, $duringQuery);

        return (new PaymentReconciler($this->database, $registry, new PaymentService($this->database, $registry, $this->vault)))->run();
    }

    /** Tạo lượt bằng adapter thật; query bị thay bằng cổng giả mang cùng mã merchant. */
    private function registry(?QueryResult $result = null, ?\Closure $duringQuery = null): PaymentGatewayRegistry
    {
        $overrides = [];
        if ($result !== null) {
            $gateway = $this->createStub(PaymentGateway::class);
            $gateway->method('provider')->willReturn('vnpay');
            $gateway->method('merchantAccountCode')->willReturn('TESTTMN1');
            $gateway->method('protocolVersion')->willReturn('2.1.0');
            $gateway->method('createPayment')->willReturn(new CreateResult('https://example.test/pay', null, [], CreateResult::ACCEPTED));
            $gateway->method('query')->willReturnCallback(static function () use ($result, $duringQuery): QueryResult {
                if ($duringQuery !== null) {
                    $duringQuery();
                }

                return $result;
            });
            $overrides['vnpay'] = $gateway;
        }

        return PaymentGatewayRegistry::fromConfig([
            'enabled_providers' => ['vnpay'],
            'vnpay' => ['tmn_code' => 'TESTTMN1', 'hash_secret' => 'reconcile-secret', 'return_base_url' => 'http://localhost:8080'],
        ], 'test', $overrides);
    }

    /** @return array<string,mixed> attempt `pending` đã đến hạn đối soát */
    private function attempt(): array
    {
        $fixture = $this->makeFixture();
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fixture['showtimeId'], [$fixture['seats'][0]]);
        $booking = (new BookingService(LaravelConnection::on($this->pdo)))->createFromHold($customer['sessionId'], $customer['userId'], $hold);
        $fx = ['bookingCode' => $booking['code'], 'showtimeId' => $fixture['showtimeId'], 'customer' => $customer];
        $view = $this->pay($fx);
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code = ?');
        $statement->execute([$view['paymentCode']]);
        $row = $statement->fetch();
        $this->pdo->prepare('UPDATE payment_transactions SET next_reconcile_at = NULL WHERE id = ?')->execute([$row['id']]);

        return ['id' => (int) $row['id'], 'booking_id' => (int) $row['booking_id']] + $fx;
    }

    private function pay(array $fx): array
    {
        return (new PaymentService($this->database, $this->registry(), $this->vault))
            ->startAttempt($fx['bookingCode'], 'vnpay', $fx['customer']['userId'], $fx['customer']['sessionId']);
    }

    private function assertPayBlocked(array $fx): void
    {
        try {
            $this->pay($fx);
            $this->fail('Đơn còn khoản chưa xác định không được mở lượt mới.');
        } catch (PaymentException $e) {
            $this->assertSame(PaymentException::ATTEMPT_IN_PROGRESS, $e->reason());
        }
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch();
    }

    /** @return list<array{0:string,1:string}> */
    private function reviews(int $attemptId): array
    {
        $statement = $this->pdo->prepare('SELECT reason, notes FROM payment_reviews WHERE transaction_id = ? ORDER BY id');
        $statement->execute([$attemptId]);

        return array_map(static fn (array $row): array => [$row['reason'], $row['notes']], $statement->fetchAll());
    }

    private function countWhere(string $table, string $column, int $id): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table} WHERE {$column} = " . $id)->fetchColumn();
    }
}
