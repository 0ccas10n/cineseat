<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\GatewayAckResponse;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\PaymentGateway;
use App\Core\Database;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\IdempotencyService;
use App\Services\Payment\PaymentException;
use App\Services\Payment\FakeGateway;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Services\StaleIdempotencyLease;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * `PaymentService::startAttempt()` (M2a) — booking thật từ `BookingService`, gateway fake
 * hoặc test double theo từng ca.
 *
 * @group integration
 */
final class PaymentServiceStartAttemptTest extends TestCase
{
    use BookingFixtureTrait;

    private const FAKE_SECRET = 'unit-secret';

    private BookingService $bookingService;
    private TokenVault $tokenVault;
    /** @var array{userId:int,sessionId:int} */
    private array $customer;
    private int $showtimeId;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->bookingService = new BookingService(LaravelConnection::on($this->pdo));
        $this->tokenVault = TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('PaymentServiceStartAttemptTest');
    }

    public function testStartAttemptCreatesPendingWithRedirectUrl(): void
    {
        $bookingCode = $this->pendingBooking();

        $view = $this->service()->startAttempt($bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']);

        $this->assertSame('pending', $view['outcome']);
        $this->assertSame('pending', $view['status']);
        $this->assertNotNull($view['redirectUrl']);
        $row = $this->paymentByCode($view['paymentCode']);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('fake', $row['provider']);
        $this->assertSame('FAKE', $row['merchant_account_code']);
        $this->assertNotNull($row['payment_url_ciphertext']);
        $this->assertStringNotContainsString('/payments/fake/pay', $row['payment_url_ciphertext']);
        $decrypted = $this->tokenVault->decrypt($row['payment_url_ciphertext'], $row['encryption_key_id']);
        $this->assertSame($view['redirectUrl'], $decrypted);
    }

    public function testCreatePaymentCallIsOutsideAnyTransaction(): void
    {
        $bookingCode = $this->pendingBooking();
        $observed = null;
        $gateway = $this->recordingGateway(function () use (&$observed): void {
            $observed = $this->pdo->inTransaction();
        });

        $this->serviceWithGateway($gateway)->startAttempt(
            $bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']
        );

        $this->assertSame(false, $observed, 'createPayment() không được chạy trong lúc transaction DB còn mở.');
    }

    public function testCreatingCaptureBeforeCreateResponseIsNotDowngraded(): void
    {
        $this->assertEarlyNotificationWins(VerifiedNotification::CAPTURED, CreateResult::ACCEPTED);
    }

    public function testCreatingFailureBeforeCreateResponseStaysFailed(): void
    {
        $this->assertEarlyNotificationWins(VerifiedNotification::FAILED, CreateResult::ACCEPTED);
    }

    public function testCreateUnknownAfterEarlyCaptureDoesNotDowngradeSucceeded(): void
    {
        $this->assertEarlyNotificationWins(VerifiedNotification::CAPTURED, CreateResult::UNKNOWN);
    }

    /** Callback dùng service thật khi create chưa trả về; assertion nằm ngoài catch gateway. */
    private function assertEarlyNotificationWins(string $notificationOutcome, string $createOutcome): void
    {
        $bookingCode = $this->pendingBooking();
        $callbackError = null;
        $gateway = $this->doubleGateway(function (PaymentRequest $request) use ($notificationOutcome, $createOutcome, &$callbackError): CreateResult {
            $notification = new VerifiedNotification(
                $request->merchantRef, 'early-' . $request->merchantRef, $request->amountVnd,
                $notificationOutcome, hash('sha256', $request->merchantRef . $notificationOutcome, true), null, []
            );
            try {
                $this->service()->applyVerified('fake', $notification, 'early-notification', 'ipn');
            } catch (Throwable $e) {
                $callbackError = $e;
            }
            $accepted = (new FakeGateway(self::FAKE_SECRET))->createPayment($request);
            return new CreateResult($accepted->redirectUrl, null, [], $createOutcome);
        });

        $view = $this->serviceWithGateway($gateway)->startAttempt(
            $bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']
        );

        $this->assertNull($callbackError, 'IPN verified phải xử lý được attempt creating: ' . ($callbackError?->getMessage() ?? ''));
        $status = $notificationOutcome === VerifiedNotification::CAPTURED ? 'succeeded' : 'failed';
        $this->assertSame($status, $view['status']);
        $this->assertNull($view['redirectUrl']);
        $row = $this->paymentByCode($view['paymentCode']);
        $this->assertSame($status, $row['status']);
        $this->assertNull($row['payment_url_ciphertext']);
        $this->assertSame($notificationOutcome === VerifiedNotification::CAPTURED ? 75000 : null, $row['captured_amount_vnd']);
        $this->assertSame($notificationOutcome === VerifiedNotification::CAPTURED ? 'confirmed' : 'pending_payment', $this->bookingByCode($bookingCode)['status']);
    }

    /** B01/P07 khuôn: 2 connection thật cùng gọi startAttempt trên cùng booking. */
    public function testConcurrentStartAttemptOnlyOneSucceeds(): void
    {
        $bookingCode = $this->pendingBooking();

        $outcomes = $this->runRace($this->showtimeId, [
            ['role' => 'w1', 'session' => $this->customer['sessionId'], 'user' => $this->customer['userId'], 'code' => $bookingCode],
            ['role' => 'w2', 'session' => $this->customer['sessionId'], 'user' => $this->customer['userId'], 'code' => $bookingCode],
        ]);

        $pending = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === 'pending'));
        $rejected = array_values(array_filter(
            $outcomes,
            static fn (array $o): bool => $o['outcome'] === 'exception' && $o['reason'] === PaymentException::ATTEMPT_IN_PROGRESS
        ));
        $this->assertCount(1, $pending, 'Đúng một worker tạo attempt pending: ' . json_encode($outcomes));
        $this->assertCount(1, $rejected, 'Worker còn lại phải bị ATTEMPT_IN_PROGRESS: ' . json_encode($outcomes));

        $booking = $this->bookingByCode($bookingCode);
        $this->assertSame(1, $this->countActiveAttempts((int) $booking['id']));
    }

    public function testStartAttemptRejectsWhenLessThan120SecondsRemaining(): void
    {
        $bookingCode = $this->pendingBooking();
        $soon = $this->at($this->dbNow()->modify('+90 seconds'));
        $this->pdo->prepare('UPDATE bookings SET expires_at = ? WHERE public_code = ?')->execute([$soon, $bookingCode]);

        $this->assertThrowsReason(
            fn () => $this->service()->startAttempt($bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']),
            PaymentException::PAYMENT_WINDOW_TOO_SHORT
        );
        $this->assertSame(0, $this->countAttemptsForBooking($bookingCode));
    }

    /** @dataProvider paymentWindowCases */
    public function testNewAttemptRequiresFull120SecondsAtMicrosecondPrecision(string $delta, bool $allowed): void
    {
        $bookingCode = $this->pendingBooking();
        try {
            $this->pdo->exec('SET timestamp = ' . $this->dbNow()->getTimestamp() . '.500000');
            $now = $this->dbNow();
            $this->assertSame('500000', $now->format('u'), 'Clock fixture phải giữ phần microsecond.');
            $expires = $this->at($now->modify($delta));
            $this->pdo->prepare('UPDATE bookings SET expires_at = ? WHERE public_code = ?')->execute([$expires, $bookingCode]);
            if (!$allowed) {
                $this->assertThrowsReason(
                    fn () => $this->service()->startAttempt($bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']),
                    PaymentException::PAYMENT_WINDOW_TOO_SHORT
                );
                $this->assertSame(0, $this->countAttemptsForBooking($bookingCode));
            } else {
                $view = $this->service()->startAttempt($bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']);
                $this->assertSame('pending', $view['status']);
            }
        } finally {
            $this->pdo->exec('SET timestamp = 0');
        }
    }

    public static function paymentWindowCases(): array
    {
        return ['below' => ['+120 seconds -1 microsecond', false], 'equal' => ['+120 seconds', true]];
    }

    /** @dataProvider fakeRedirectCases */
    public function testUntrustedFakeCreateUrlBecomesUnknownWithoutRedirect(string $case, bool $trusted): void
    {
        $bookingCode = $this->pendingBooking();
        $calls = 0;
        $gateway = $this->doubleGateway(function (PaymentRequest $request) use ($case, &$calls): CreateResult {
            $calls++;
            $ref = $case === 'wrong_ref' ? 'other-ref' : $request->merchantRef;
            $amount = $request->amountVnd + ($case === 'wrong_amount' ? 1 : 0);
            $query = ['code' => $ref, 'amount' => (string) $amount, 'sig' => hash_hmac('sha256', $ref . '|' . $amount, self::FAKE_SECRET)];
            if ($case === 'bad_sig') {
                $query['sig'] = str_repeat('0', 64);
            } elseif ($case === 'array') {
                $query['amount'] = ['75000'];
            } elseif ($case === 'extra') {
                $query['return'] = 'https://evil.invalid';
            }
            $url = ($case === 'wrong_path' ? '/other' : '/payments/fake/pay') . '?'
                . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            if ($case === 'external') {
                $url = 'https://evil.invalid' . $url;
            } elseif ($case === 'fragment') {
                $url .= '#fragment';
            } elseif ($case === 'duplicate') {
                $url .= '&amount=' . $amount;
            }
            return new CreateResult($url, null, [], CreateResult::ACCEPTED);
        });

        $view = $this->serviceWithGateway($gateway)->startAttempt($bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']);

        $this->assertSame(1, $calls, 'Không gọi create lại để kiểm URL.');
        $this->assertSame($trusted ? 'pending' : 'unknown', $view['status']);
        $row = $this->paymentByCode($view['paymentCode']);
        if (!$trusted) {
            $this->assertNull($view['redirectUrl']);
            $this->assertNull($row['payment_url_ciphertext']);
        } else {
            $this->assertSame($view['redirectUrl'], $this->tokenVault->decrypt($row['payment_url_ciphertext'], $row['encryption_key_id']));
        }
    }

    public static function fakeRedirectCases(): array
    {
        $cases = [];
        foreach (['external', 'wrong_path', 'wrong_ref', 'wrong_amount', 'bad_sig', 'array', 'extra', 'fragment', 'duplicate'] as $case) {
            $cases[$case] = [$case, false];
        }
        $cases['valid'] = ['valid', true];
        return $cases;
    }

    public function testStartAttemptRejectsBookingNotPending(): void
    {
        $bookingCode = $this->pendingBooking();
        $this->pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE public_code = ?")->execute([$bookingCode]);

        $this->assertThrowsReason(
            fn () => $this->service()->startAttempt($bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']),
            PaymentException::BOOKING_NOT_PENDING
        );
    }

    /**
     * Deadline/trạng thái thay đổi khi gateway đang xử lý không được sinh URL mới.
     * @dataProvider closedCreateResultCases
     */
    public function testAcceptedCreateResultForClosedBookingNeverStoresOrReturnsUrl(string $state): void
    {
        $bookingCode = $this->pendingBooking();
        $gateway = $this->recordingGateway(function () use ($state, $bookingCode): void {
            if (in_array($state, ['expired', 'cancelled'], true)) {
                $this->pdo->prepare('UPDATE bookings SET status = ? WHERE public_code = ?')->execute([$state, $bookingCode]);
            } elseif ($state === 'booking_deadline') {
                $this->pdo->prepare('UPDATE bookings SET expires_at = UTC_TIMESTAMP(6) WHERE public_code = ?')->execute([$bookingCode]);
            } else {
                $this->pdo->prepare('UPDATE showtimes SET sales_close_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$this->showtimeId]);
            }
        });
        $view = $this->serviceWithGateway($gateway)->startAttempt(
            $bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']
        );
        $this->assertNull($view['redirectUrl'], 'Booking đóng/quá hạn không được trả URL của response muộn.');
        $payment = $this->paymentByCode($view['paymentCode']);
        $this->assertNull($payment['payment_url_ciphertext']);
        $this->assertSame('expired', $payment['status']);
        $this->assertSame('expired', $view['status']);
        $this->assertSame('pending', $payment['reconciliation_state']);
        $this->assertNotNull($payment['local_closed_at']);
        $this->assertSame($payment['local_closed_at'], $payment['next_reconcile_at']);
    }

    public static function closedCreateResultCases(): array
    {
        return [
            'expired' => ['expired'],
            'cancelled' => ['cancelled'],
            'booking_deadline' => ['booking_deadline'],
            'sales_deadline' => ['sales_deadline'],
        ];
    }

    public function testStartAttemptRejectsForeignSessionOrUser(): void
    {
        $bookingCode = $this->pendingBooking();
        $stranger = $this->makeCustomer();

        $this->assertThrowsReason(
            fn () => $this->service()->startAttempt($bookingCode, 'fake', $stranger['userId'], $stranger['sessionId']),
            PaymentException::BOOKING_NOT_FOUND
        );
    }

    public function testStartAttemptRejectsFakeProviderInProduction(): void
    {
        $bookingCode = $this->pendingBooking();
        $registry = PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['momo', 'vnpay']], 'production');
        $service = new PaymentService(new Database(null, $this->pdo), $registry, $this->tokenVault);

        $before = $this->countAttemptsForBooking($bookingCode);
        $this->assertThrowsReason(
            fn () => $service->startAttempt($bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']),
            PaymentException::PROVIDER_NOT_ALLOWED
        );
        $this->assertSame($before, $this->countAttemptsForBooking($bookingCode));
    }

    public function testGatewayUnknownOutcomeMarksAttemptUnknown(): void
    {
        $bookingCode = $this->pendingBooking();
        $gateway = $this->fixedResultGateway(new CreateResult('/x', null, [], CreateResult::UNKNOWN));

        $view = $this->serviceWithGateway($gateway)->startAttempt(
            $bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']
        );

        $this->assertSame('unknown', $view['outcome']);
        $this->assertNull($view['redirectUrl']);
        $this->assertSame('unknown', $this->paymentByCode($view['paymentCode'])['status']);
    }

    public function testGatewayExceptionDuringCreatePaymentMarksAttemptUnknown(): void
    {
        $bookingCode = $this->pendingBooking();
        $gateway = $this->throwingGateway();

        $view = $this->serviceWithGateway($gateway)->startAttempt(
            $bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']
        );

        $this->assertSame('unknown', $view['outcome']);
        $this->assertSame('unknown', $this->paymentByCode($view['paymentCode'])['status']);
    }

    public function testStartAttemptWithoutClaimWritesNoIdempotencyRow(): void
    {
        $bookingCode = $this->pendingBooking();
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM idempotency_keys')->fetchColumn();

        $view = $this->service()->startAttempt($bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']);

        $this->assertSame('pending', $view['outcome']);
        $after = (int) $this->pdo->query('SELECT COUNT(*) FROM idempotency_keys')->fetchColumn();
        $this->assertSame($before, $after, 'Không gửi claim thì không được tự ghi idempotency_keys nào.');
    }

    /** Claim phải hoàn tất TRONG tx1 (trước khi gọi gateway), không phải sau applyCreateResult. */
    public function testIdempotencyClaimCompletesBeforeGatewayCall(): void
    {
        $bookingCode = $this->pendingBooking();
        $idempotency = new IdempotencyService(LaravelConnection::on($this->pdo));
        $claim = $idempotency->claim(
            IdempotencyService::sessionScope($this->customer['sessionId']),
            'POST /api/bookings/pay',
            bin2hex(random_bytes(12)),
            IdempotencyService::hashPayload(['booking_code' => $bookingCode])
        );

        $statusDuringGatewayCall = null;
        // Connection riêng: chỉ thấy được dữ liệu đã commit.
        $observer = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $gateway = $this->recordingGateway(function () use (&$statusDuringGatewayCall, $claim, $observer): void {
            $statement = $observer->prepare('SELECT status FROM idempotency_keys WHERE id = ?');
            $statement->execute([$claim->id]);
            $statusDuringGatewayCall = $statement->fetchColumn();
        });

        $view = $this->serviceWithGateway($gateway)->startAttempt(
            $bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId'], $claim
        );

        $this->assertSame('completed', $statusDuringGatewayCall, 'Claim phải completed TRƯỚC khi gateway chạy (đã commit tx1).');
        $this->assertSame('pending', $view['outcome']);
        $statement = $this->pdo->prepare('SELECT status, resource_type, resource_id FROM idempotency_keys WHERE id = ?');
        $statement->execute([$claim->id]);
        $row = $statement->fetch();
        $this->assertSame('completed', $row['status']);
        $this->assertSame('payment_transaction', $row['resource_type']);
        $payment = $this->paymentByCode($view['paymentCode']);
        $this->assertSame((string) $payment['id'], (string) $row['resource_id']);
    }

    /** Lease đã bị tiếp quản ⇒ complete trong tx cũ ném, rollback cả attempt, gateway không được gọi. */
    public function testStaleLeaseRollsBackWholeAttempt(): void
    {
        $bookingCode = $this->pendingBooking();
        $idempotency = new IdempotencyService(LaravelConnection::on($this->pdo));
        $scope = IdempotencyService::sessionScope($this->customer['sessionId']);
        $key = bin2hex(random_bytes(12));
        $hash = IdempotencyService::hashPayload(['booking_code' => $bookingCode]);
        $stale = $idempotency->claim($scope, 'POST /api/bookings/pay', $key, $hash);
        $this->pdo->prepare('UPDATE idempotency_keys SET lease_until = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE id = ?')
            ->execute([$stale->id]);
        $owner = $idempotency->claim($scope, 'POST /api/bookings/pay', $key, $hash);
        $gatewayCalls = 0;
        $gateway = $this->recordingGateway(function () use (&$gatewayCalls): void {
            $gatewayCalls++;
        });

        $error = null;
        try {
            $this->serviceWithGateway($gateway)->startAttempt(
                $bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId'], $stale
            );
        } catch (StaleIdempotencyLease $caught) {
            $error = $caught;
        }

        $this->assertNotNull($error);
        $this->assertSame(0, $gatewayCalls);
        $this->assertSame(0, $this->countAttemptsForBooking($bookingCode));
        $this->assertFalse($this->pdo->inTransaction());
        $statement = $this->pdo->prepare('SELECT status, lease_token FROM idempotency_keys WHERE id = ?');
        $statement->execute([$owner->id]);
        $row = $statement->fetch();
        $this->assertSame(['processing', $owner->leaseToken], [$row['status'], $row['lease_token']]);
    }

    // ==============================================================
    // Helper — fixture
    // ==============================================================

    private function pendingBooking(): string
    {
        $fx = $this->makeFixture();
        $this->showtimeId = $fx['showtimeId'];
        $this->customer = $this->makeCustomer();
        $holdCode = $this->holdFor($this->customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $view = $this->bookingService->createFromHold($this->customer['sessionId'], $this->customer['userId'], $holdCode);
        return $view['code'];
    }

    private function service(): PaymentService
    {
        return new PaymentService(
            new Database(null, $this->pdo),
            PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['fake'], 'fake' => ['secret' => self::FAKE_SECRET]], 'test'),
            $this->tokenVault
        );
    }

    private function serviceWithGateway(PaymentGateway $gateway): PaymentService
    {
        return new PaymentService(
            new Database(null, $this->pdo),
            PaymentGatewayRegistry::fromConfig(
                ['enabled_providers' => ['fake'], 'fake' => ['secret' => self::FAKE_SECRET]],
                'test',
                ['fake' => $gateway]
            ),
            $this->tokenVault
        );
    }

    /** @return array<string,mixed> */
    private function paymentByCode(string $code): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code = ?');
        $statement->execute([$code]);
        $row = $statement->fetch();
        $this->assertIsArray($row, 'Không thấy payment_transactions của test.');
        return $row;
    }

    private function countAttemptsForBooking(string $bookingCode): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM payment_transactions p JOIN bookings b ON b.id = p.booking_id
             WHERE b.public_code = ?'
        );
        $statement->execute([$bookingCode]);
        return (int) $statement->fetchColumn();
    }

    private function countActiveAttempts(int $bookingId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM payment_transactions WHERE booking_id = ? AND active_booking_id IS NOT NULL'
        );
        $statement->execute([$bookingId]);
        return (int) $statement->fetchColumn();
    }

    /** @param callable():mixed $work */
    private function assertThrowsReason(callable $work, string $reason): void
    {
        try {
            $work();
        } catch (PaymentException $e) {
            $this->assertSame($reason, $e->reason());
            return;
        }
        $this->fail("Phải ném PaymentException reason={$reason}.");
    }

    // ==============================================================
    // Helper — test double gateway (không DB/HTTP)
    // ==============================================================

    private function recordingGateway(callable $onCreate): PaymentGateway
    {
        return $this->doubleGateway(function (PaymentRequest $request) use ($onCreate): CreateResult {
            $onCreate();
            return (new FakeGateway(self::FAKE_SECRET))->createPayment($request);
        });
    }

    private function fixedResultGateway(CreateResult $result): PaymentGateway
    {
        return $this->doubleGateway(static fn (): CreateResult => $result);
    }

    private function throwingGateway(): PaymentGateway
    {
        return $this->doubleGateway(static function (): never {
            throw new RuntimeException('gateway timeout (giả lập)');
        });
    }

    private function doubleGateway(\Closure $createPayment): PaymentGateway
    {
        return new class ($createPayment) implements PaymentGateway {
            public function __construct(private readonly \Closure $createPaymentFn)
            {
            }
            public function provider(): string
            {
                return 'fake';
            }
            public function merchantAccountCode(): string
            {
                return 'FAKE';
            }
            public function protocolVersion(): string
            {
                return 'fake-v1';
            }
            public function createPayment(PaymentRequest $request): CreateResult
            {
                return ($this->createPaymentFn)($request);
            }
            public function verifyNotification(array $query, array $body, string $rawBody): VerifiedNotification
            {
                throw new RuntimeException('not used in this test');
            }
            public function query(PaymentQuery $query): QueryResult
            {
                return new QueryResult('not_found', null, []);
            }
            public function acknowledge(NotificationOutcome $outcome): GatewayAckResponse
            {
                return new GatewayAckResponse(200, '{}', []);
            }
        };
    }

    // ==============================================================
    // Điều phối worker 2 connection — chép từ BookingRaceTest::runRace, đổi script/tham số
    // cho đúng payment_worker.php.
    // ==============================================================

    /**
     * @param list<array{role:string,session:int,user:int,code:string}> $specs
     * @return array<string,array<string,mixed>> kết quả theo role
     */
    private function runRace(int $showtimeId, array $specs): array
    {
        $script = dirname(__DIR__, 2) . '/Support/payment_worker.php';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT'));
        $tmpDir = sys_get_temp_dir() . '/paymentrace-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $barrier = $tmpDir . '/barrier';
        $procs = [];
        $primary = null;
        $outcomes = [];

        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare('SELECT id FROM showtimes WHERE id = ? FOR UPDATE')->execute([$showtimeId]);
            $coordinator = (int) $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

            foreach ($specs as $spec) {
                $ready = "{$tmpDir}/ready_{$spec['role']}.json";
                $result = "{$tmpDir}/result_{$spec['role']}.json";
                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, $script, $dsn, (string) getenv('CINEMA_DB_USER'), $spec['role'], 'fake',
                        (string) $spec['session'], (string) $spec['user'], (string) $showtimeId, $spec['code'],
                        self::FAKE_SECRET, $barrier, $ready, $result],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    null,
                    [
                        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                        'HOME' => getenv('HOME') ?: '/tmp',
                        'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
                    ]
                );
                $this->assertIsResource($proc, "Không fork được worker {$spec['role']}.");
                $procs[] = ['proc' => $proc, 'pipes' => $pipes, 'ready' => $ready, 'result' => $result, 'role' => $spec['role']];
            }

            $connectionIds = $this->waitForReady($procs);
            file_put_contents($barrier, 'go');
            $this->assertTrue(
                $this->waitForShowtimeWaits($connectionIds, $coordinator, $showtimeId),
                'Chưa thấy đủ ' . count($connectionIds) . ' worker chờ khóa hàng showtimes.'
            );
            if ($this->pdo->commit() !== true) {
                throw new RuntimeException('Coordinator commit() trả về false.');
            }

            $outcomes = $this->collect($procs);
        } catch (Throwable $e) {
            $primary = $e;
        }

        $exited = $this->stopWorkers($procs);
        if (!$exited) {
            $this->cleanupBlocked = "worker chưa xác nhận thoát; giữ thư mục {$tmpDir}";
        } else {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach (glob($tmpDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($tmpDir);
        }

        if ($primary !== null) {
            throw $primary;
        }
        if ($this->cleanupBlocked !== null) {
            throw new RuntimeException($this->cleanupBlocked);
        }
        return $outcomes;
    }

    /** @param list<array<string,mixed>> $procs @return list<int> */
    private function waitForReady(array $procs): array
    {
        $deadline = microtime(true) + 60.0;
        while (true) {
            $ids = [];
            foreach ($procs as $entry) {
                $decoded = is_file($entry['ready']) ? json_decode((string) file_get_contents($entry['ready']), true) : null;
                if (!is_array($decoded)) {
                    break;
                }
                $ids[] = (int) $decoded['connection_id'];
            }
            if (count($ids) === count($procs)) {
                return $ids;
            }
            if (microtime(true) > $deadline) {
                $this->fail('Barrier timeout: không đủ worker báo connection id.');
            }
            usleep(2000);
        }
    }

    /** @param list<int> $workerIds */
    private function waitForShowtimeWaits(array $workerIds, int $coordinator, int $showtimeId): bool
    {
        $in = implode(', ', array_fill(0, count($workerIds), '?'));
        $statement = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT requester_thread.PROCESSLIST_ID)
             FROM performance_schema.data_lock_waits waits
             JOIN performance_schema.data_locks requested ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
             JOIN performance_schema.threads requester_thread ON requester_thread.THREAD_ID = requested.THREAD_ID
             JOIN performance_schema.data_locks blocking ON blocking.ENGINE_LOCK_ID = waits.BLOCKING_ENGINE_LOCK_ID
             JOIN performance_schema.threads blocker_thread ON blocker_thread.THREAD_ID = blocking.THREAD_ID
             WHERE requested.OBJECT_SCHEMA = DATABASE()
               AND requested.OBJECT_NAME = 'showtimes'
               AND requested.INDEX_NAME = 'PRIMARY'
               AND requested.LOCK_TYPE = 'RECORD'
               AND requested.LOCK_DATA = ?
               AND requester_thread.PROCESSLIST_ID IN ({$in})
               AND blocker_thread.PROCESSLIST_ID = ?"
        );
        $deadline = microtime(true) + 30.0;
        while (true) {
            $statement->execute([(string) $showtimeId, ...$workerIds, $coordinator]);
            if ((int) $statement->fetchColumn() === count($workerIds)) {
                return true;
            }
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(5000);
        }
    }

    /** @param list<array<string,mixed>> $procs @return array<string,array<string,mixed>> */
    private function collect(array $procs): array
    {
        $deadline = microtime(true) + 90.0;
        foreach ($procs as $entry) {
            while (proc_get_status($entry['proc'])['running']) {
                if (microtime(true) > $deadline) {
                    $this->fail('Worker timeout.');
                }
                usleep(2000);
            }
        }

        $outcomes = [];
        foreach ($procs as $entry) {
            $decoded = json_decode((string) @file_get_contents($entry['result']), true);
            $this->assertIsArray($decoded, "Worker {$entry['role']} phải ghi JSON hợp lệ.");
            $this->assertNotSame('worker_error', $decoded['outcome'], json_encode($decoded));
            $outcomes[$entry['role']] = $decoded;
        }
        return $outcomes;
    }

    /** Dừng mọi worker còn chạy (TERM rồi KILL), đóng pipe; true khi mọi process đã thoát. */
    private function stopWorkers(array $procs): bool
    {
        foreach ([15, 9] as $signal) {
            foreach ($procs as $entry) {
                if (proc_get_status($entry['proc'])['running']) {
                    proc_terminate($entry['proc'], $signal);
                }
            }
            $deadline = microtime(true) + 5.0;
            do {
                $running = array_filter($procs, static fn (array $e): bool => proc_get_status($e['proc'])['running']);
                if ($running === []) {
                    break 2;
                }
                usleep(5000);
            } while (microtime(true) < $deadline);
        }

        $allExited = true;
        foreach ($procs as $entry) {
            foreach ($entry['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (proc_get_status($entry['proc'])['running']) {
                $allExited = false;
            } else {
                proc_close($entry['proc']);
            }
        }
        return $allExited;
    }
}
