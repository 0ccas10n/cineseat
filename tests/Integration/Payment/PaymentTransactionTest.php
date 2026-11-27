<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Contracts\Payment\VerifiedNotification;
use App\Database\UtcMySqlConnection;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\ApplyOutcome;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReconciler;
use App\Services\Payment\PaymentService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Transaction của core payment trên connection Laravel dùng chung (P8 Q-P8-3): retry sau deadlock thật,
 * commit lỗi, caller đang có transaction, setting phiên được phục hồi, ghép vé với raw token và lỗi không
 * mang binding. Chỉ chạy trên verify stack.
 */
final class PaymentTransactionTest extends TestCase
{
    use BookingFixtureTrait;

    private const SECRET = 'transaction-secret';

    private TokenVault $vault;
    private PaymentGatewayRegistry $registry;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
        $this->vault = TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)));
        $this->registry = new PaymentGatewayRegistry(['fake'], 'test', ['secret' => self::SECRET]);
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('PaymentTransactionTest');
    }

    public function testRetryAfterServerDeadlockRunsOnFreshReadCommittedTransaction(): void
    {
        [$attempt, $capture] = $this->pendingCapture();
        $first = $this->faultPdo();
        $first->failExecute('/INSERT INTO payment_notifications/', 1, 1213, true);
        $connection = LaravelConnection::on($first);
        $second = null;
        $connection->setReconnector(function (UtcMySqlConnection $connection) use (&$second): void {
            $second = $this->faultPdo();
            $connection->setPdo($second);
        });

        $outcome = $this->service($connection)->applyVerified('fake', $capture, 'raw', 'ipn');

        $this->assertSame(ApplyOutcome::CONFIRMED, $outcome->outcome);
        $this->assertNotNull($second, 'Retry phải chạy trên kết nối mới.');
        $this->assertSame($second, $connection->getRawPdo());
        $this->assertNotContains('COMMIT', $first->events());
        $events = $second->events();
        $set = array_search('SET TRANSACTION ISOLATION LEVEL READ COMMITTED', $events, true);
        $this->assertNotFalse($set);
        $this->assertSame('BEGIN', $events[$set + 1]);
        $this->assertSame('COMMIT', $events[array_key_last($events)]);
        // Không câu ghi nào chạy ngoài transaction (autocommit) trên kết nối mới.
        foreach (array_slice($events, 0, $set) as $before) {
            $this->assertDoesNotMatchRegularExpression('/\A\s*(insert|update|delete)\b/i', $before);
        }
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($second->inTransaction());
        $this->assertSame('succeeded', $this->attemptStatus($attempt['id']));
    }

    /** Lỗi commit phía client: transaction còn mở bị đóng và connection bị bỏ trước câu ghi kế tiếp (V3). */
    public function testCommitFailureDropsConnectionBeforeLaterStatements(): void
    {
        [$attempt, $capture] = $this->pendingCapture();
        $fault = $this->faultPdo();
        $fault->failNextCommit('throw_keep_open');
        $connection = LaravelConnection::on($fault);

        try {
            $this->service($connection)->applyVerified('fake', $capture, 'raw', 'ipn');
            $this->fail('Commit lỗi phải ném.');
        } catch (PaymentException $e) {
            $this->assertSame(PaymentException::COMMIT_OUTCOME_UNKNOWN, $e->reason());
        }

        $this->assertFalse($fault->inTransaction(), 'Không còn hàng chưa commit bị giữ.');
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNotSame($fault, $connection->getRawPdo());
        $this->assertSame('pending', $this->attemptStatus($attempt['id']));
        // Câu kế tiếp trên connection dùng chung chạy được, ngoài transaction.
        $this->assertSame(1, $connection->table('payment_transactions')->where('id', $attempt['id'])->count());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    public static function callerTransactions(): array
    {
        return ['Laravel' => ['laravel'], 'PDO' => ['pdo']];
    }

    #[DataProvider('callerTransactions')]
    public function testCallerTransactionIsRejected(string $kind): void
    {
        [$attempt, $capture, $booking, $customer] = $this->pendingCapture();
        $pdo = $this->faultPdo();
        $connection = LaravelConnection::on($pdo);
        $service = $this->service($connection);
        $kind === 'laravel' ? $connection->beginTransaction() : $pdo->beginTransaction();
        $calls = [
            'apply' => fn () => $service->applyVerified('fake', $capture, 'raw', 'ipn'),
            'start' => fn () => $service->startAttempt($booking, 'fake', $customer['userId'], $customer['sessionId']),
            'reconcile' => fn () => (new PaymentReconciler($connection, $this->registry, $service))->run(),
        ];
        try {
            foreach ($calls as $name => $call) {
                try {
                    $call();
                    $this->fail($name . ' phải từ chối transaction của caller.');
                } catch (PaymentException $e) {
                    $this->assertSame(PaymentException::CALLER_TRANSACTION, $e->reason(), $name);
                }
            }
            $this->assertTrue($pdo->inTransaction(), 'Transaction của caller giữ nguyên.');
        } finally {
            $kind === 'laravel' ? $connection->rollBack() : $pdo->rollBack();
        }
        $this->assertSame('pending', $this->attemptStatus($attempt['id']));
    }

    public function testQueryApplyRestoresLockWaitTimeout(): void
    {
        [$attempt] = $this->pendingCapture();
        $owner = bin2hex(random_bytes(16));
        $this->pdo->prepare('UPDATE payment_transactions SET reconcile_locked_by=?,reconcile_locked_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 60 SECOND) WHERE id=?')
            ->execute([$owner, $attempt['id']]);
        $pdo = $this->faultPdo();
        $pdo->exec('SET SESSION innodb_lock_wait_timeout=17');

        $this->service(LaravelConnection::on($pdo))->deferReconcile('fake', (int) $attempt['id'], $owner);

        $this->assertContains('SET SESSION innodb_lock_wait_timeout=0', $pdo->events());
        $this->assertSame(17, (int) $pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn());
    }

    /** Raw token thứ i trong payload là của đúng vé thứ i theo `seat_id` tăng dần. */
    public function testIssuedRawTokensMatchTicketsBySeat(): void
    {
        [$attempt, $capture] = $this->pendingCapture(seats: 3);

        $this->service(LaravelConnection::on($this->pdo))->applyVerified('fake', $capture, 'raw', 'ipn');

        $outbox = $this->pdo->prepare("SELECT payload_ciphertext,key_id FROM outbox_messages WHERE aggregate_type='booking' AND aggregate_id=?");
        $outbox->execute([$attempt['booking_id']]);
        $row = $outbox->fetch();
        $payload = json_decode($this->vault->decrypt($row['payload_ciphertext'], $row['key_id']), true, 512, JSON_THROW_ON_ERROR);
        $tickets = $this->pdo->prepare('SELECT id,seat_id,qr_token_hash FROM tickets WHERE booking_id=? ORDER BY seat_id');
        $tickets->execute([$attempt['booking_id']]);
        $stored = $tickets->fetchAll();
        $this->assertCount(3, $stored);
        $this->assertSame(array_map(static fn (array $t): int => (int) $t['id'], $stored), array_column($payload['tickets'], 'ticketId'));
        foreach ($stored as $index => $ticket) {
            $this->assertSame($ticket['qr_token_hash'], TokenVault::hashToken($payload['tickets'][$index]['rawToken']));
        }
    }

    public static function failingStatements(): array
    {
        return [
            'đọc trước transaction' => ['/`merchant_ref` = \?/'],
            'câu ghi trong transaction' => ['/INSERT INTO payment_notifications/'],
        ];
    }

    #[DataProvider('failingStatements')]
    public function testQueryFailureLeavesServiceAsTheDriverError(string $sql): void
    {
        [$attempt, $capture] = $this->pendingCapture();
        $fault = $this->faultPdo();
        $fault->failExecute($sql, 1, 1452);
        $caught = null;
        try {
            $this->service(LaravelConnection::on($fault))->applyVerified('fake', $capture, 'raw', 'ipn');
        } catch (PDOException $e) {
            $caught = $e;
        }

        $this->assertNotNull($fault->lastInjected(), 'Lỗi phải thật sự được tiêm.');
        $this->assertSame($fault->lastInjected(), $caught);
        $this->assertStringNotContainsString($attempt['merchant_ref'], $caught->getMessage());
    }

    private function service(UtcMySqlConnection $connection): PaymentService
    {
        return new PaymentService($connection, $this->registry, $this->vault);
    }

    /**
     * Attempt `pending` của một khách đăng nhập (hoặc vãng lai khi nhiều ghế) và capture đúng số tiền.
     *
     * @return array{0:array<string,mixed>,1:VerifiedNotification,2:string,3:array{userId:?int,sessionId:int}}
     */
    private function pendingCapture(int $seats = 1): array
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fx['showtimeId'], array_slice($fx['seats'], 0, $seats));
        $connection = LaravelConnection::on($this->pdo);
        $code = (new BookingService($connection))->createFromHold($customer['sessionId'], $customer['userId'], $hold)['code'];
        $view = $this->service($connection)->startAttempt($code, 'fake', $customer['userId'], $customer['sessionId']);
        $query = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code=?');
        $query->execute([$view['paymentCode']]);
        $attempt = $query->fetch();
        $capture = new VerifiedNotification(
            $attempt['merchant_ref'],
            null,
            (int) $attempt['amount_vnd'],
            VerifiedNotification::CAPTURED,
            random_bytes(32),
            null,
            ['merchant_ref' => $attempt['merchant_ref']]
        );

        return [$attempt, $capture, $code, $customer];
    }

    private function attemptStatus(int $id): string
    {
        $query = $this->pdo->prepare('SELECT status FROM payment_transactions WHERE id=?');
        $query->execute([$id]);

        return (string) $query->fetchColumn();
    }

    private function faultPdo(): FaultInjectingPdo
    {
        return new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD')
        );
    }
}
