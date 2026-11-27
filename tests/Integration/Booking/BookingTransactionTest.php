<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Services\BookingException;
use App\Services\BookingService;
use App\Services\IdempotencyService;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use Illuminate\Database\Connection;
use PDOException;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Giao dịch, isolation và thứ tự khóa của BookingService trên connection Laravel (P7 T7).
 *
 * @group integration
 */
final class BookingTransactionTest extends TestCase
{
    use BookingFixtureTrait;

    private BookingService $service;
    /** @var list<FaultInjectingPdo> */
    private array $faultPdos = [];

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->service = new BookingService(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        foreach ($this->faultPdos as $fault) {
            if ($fault->inTransaction()) {
                $this->cleanupBlocked = 'fault PDO còn transaction mở';
            }
        }
        $this->faultPdos = [];
        $this->tearDownHoldFixture('BookingTransactionTest');
    }

    /** Suất → thu hồi → hold → ghế → đồ ăn (FOR SHARE); hoàn tất key là câu ghi cuối trước COMMIT. */
    public function testCreateLocksInCanonicalOrderAndCompletesKeyLast(): void
    {
        [$fx, $customer, $hold] = $this->heldSeats();
        $concession = $this->seedConcession();
        $claim = (new IdempotencyService(LaravelConnection::on($this->pdo)))->claim(
            IdempotencyService::sessionScope($customer['sessionId']),
            'POST /api/bookings',
            'tx-order-' . bin2hex(random_bytes(4)),
            hash('sha256', 'order', true)
        );
        [$fault, $connection] = $this->faultConnection();

        (new BookingService($connection))->createFromHold(
            $customer['sessionId'],
            $customer['userId'],
            $hold,
            [],
            [['concession_id' => $concession, 'quantity' => 1]],
            $claim
        );

        $events = $fault->events();
        $begin = array_search('BEGIN', $events, true);
        $this->assertSame('SET TRANSACTION ISOLATION LEVEL READ COMMITTED', $events[$begin - 1]);
        $this->assertSame(
            ['showtimes', 'seat_holds', 'bookings', 'seat_holds', 'showtime_seats', 'concessions'],
            $this->lockedTables($events)
        );
        $this->assertNotEmpty(preg_grep('/from `concessions` where `id` in \(\?\) for share\z/', $events));
        // Sau completion chỉ còn đọc lại dòng đơn để dựng kết quả.
        $writes = array_values(preg_grep('/\A\s*(insert|update|delete)\b/i', array_slice($events, $begin)));
        $this->assertMatchesRegularExpression('/\AUPDATE idempotency_keys\s+SET status = \'completed\'/', (string) end($writes));
        $this->assertSame('COMMIT', end($events));
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function testCancelLocksBookingThenAttemptsThenSeats(): void
    {
        [$fx, $customer, $hold] = $this->heldSeats();
        $code = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $hold)['code'];
        [$fault, $connection] = $this->faultConnection();

        (new BookingService($connection))->cancelPending($customer['userId'], $customer['sessionId'], $code);

        $this->assertSame(
            ['showtimes', 'seat_holds', 'bookings', 'bookings', 'payment_transactions', 'showtime_seats'],
            $this->lockedTables($fault->events())
        );
        $this->assertSame('cancelled', $this->bookingByCode($code)['status']);
    }

    /** READ COMMITTED thật: đọc thường lần hai trong cùng transaction thấy commit chen ngang. */
    public function testTransactionReadsLatestCommittedRows(): void
    {
        [$fx, $customer, $hold] = $this->heldSeats();
        $concession = $this->seedConcession(['price_vnd' => 20000]);
        [$fault, $connection] = $this->faultConnection();
        $prices = [];
        $read = static fn (): int => (int) $fault->query("SELECT price_vnd FROM concessions WHERE id = {$concession}")->fetchColumn();
        $fault->afterExecute('/\Aselect .* from `showtimes`/', function () use ($read, &$prices, $concession): void {
            $prices[] = $read();
            $this->pdo->prepare('UPDATE concessions SET price_vnd = 31000 WHERE id = ?')->execute([$concession]);
            $prices[] = $read();
        });

        $view = (new BookingService($connection))->createFromHold(
            $customer['sessionId'],
            $customer['userId'],
            $hold,
            [],
            [['concession_id' => $concession, 'quantity' => 1]]
        );

        $this->assertSame([20000, 31000], $prices);
        $this->assertSame(31000, $view['concessions'][0]['unitPriceVnd']);
    }

    public function testCommitFailureWithOpenTransactionDropsConnection(): void
    {
        [$fx, $customer, $hold] = $this->heldSeats();
        [$fault, $connection] = $this->faultConnection();
        $fault->failNextCommit('throw_keep_open');

        $error = $this->caught(fn () => (new BookingService($connection))->createFromHold($customer['sessionId'], $customer['userId'], $hold));

        $this->assertInstanceOf(BookingException::class, $error);
        $this->assertSame(BookingException::COMMIT_OUTCOME_UNKNOWN, $error->reason());
        $this->assertFalse($fault->inTransaction());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull($connection->getRawPdo());
        $this->assertSame(0, $this->bookingCount($fx['showtimeId']));
        $this->assertSame('active', $this->holdByCode($hold)['status']);
    }

    public function testBeginReconnectingToAnotherPdoIsRejected(): void
    {
        [$fx, $customer, $hold] = $this->heldSeats();
        [$fault, $connection] = $this->faultConnection();
        $fault->failNextBegin('MySQL server has gone away', 2006);

        $error = $this->caught(fn () => (new BookingService($connection))->createFromHold($customer['sessionId'], $customer['userId'], $hold));

        $this->assertNotNull($error);
        $this->assertStringContainsString('BEGIN không mở đúng một transaction', $error->getMessage());
        $this->assertSame(0, $fault->executeCount('/for update\z/'));
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame(0, $this->bookingCount($fx['showtimeId']));
    }

    public function testServerRollbackStopsAllFurtherStatements(): void
    {
        [$fx, $customer, $hold] = $this->heldSeats();
        [$fault, $connection] = $this->faultConnection();
        $fault->failExecute('/\Ainsert into `bookings`/', 1, 1213, serverRollback: true);

        $error = $this->caught(fn () => (new BookingService($connection))->createFromHold($customer['sessionId'], $customer['userId'], $hold));

        $this->assertNotNull($error);
        $this->assertSame(PDOException::class, $error::class, $error->getMessage());
        $this->assertSame(1213, $error->errorInfo[1] ?? null);
        $events = $fault->events();
        $this->assertStringStartsWith('insert into `bookings`', (string) end($events));
        $this->assertSame(0, $fault->rollbackCallCount());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull($connection->getRawPdo());
        $this->assertSame(0, $this->bookingCount($fx['showtimeId']));
    }

    public function testCallerLaravelTransactionIsRejected(): void
    {
        [$fx, $customer, $hold] = $this->heldSeats();
        $connection = LaravelConnection::on($this->pdo);
        $connection->beginTransaction();
        try {
            $error = $this->caught(fn () => (new BookingService($connection))->createFromHold($customer['sessionId'], $customer['userId'], $hold));
            $this->assertSame(1, $connection->transactionLevel());
        } finally {
            $connection->rollBack();
        }

        $this->assertInstanceOf(BookingException::class, $error);
        $this->assertSame(BookingException::CALLER_TRANSACTION, $error->reason());
    }

    /** Transaction mở thẳng trên PDO (Laravel level 0) cũng bị từ chối, tx của caller giữ nguyên. */
    public function testCallerPdoTransactionIsRejected(): void
    {
        [$fx, $customer, $hold] = $this->heldSeats();
        $connection = LaravelConnection::on($this->pdo);
        $this->pdo->beginTransaction();
        try {
            $error = $this->caught(fn () => (new BookingService($connection))->createFromHold($customer['sessionId'], $customer['userId'], $hold));
            $this->assertTrue($this->pdo->inTransaction(), 'Tx của caller vẫn mở.');
            $this->assertSame(0, $connection->transactionLevel());
        } finally {
            $this->pdo->rollBack();
        }

        $this->assertInstanceOf(BookingException::class, $error);
        $this->assertSame(BookingException::CALLER_TRANSACTION, $error->reason());
        $this->assertSame(0, $this->bookingCount($fx['showtimeId']));
    }

    /** Ghế `held` lưu lệch hoa thường vẫn được đặt như trước (collation không phân biệt hoa/thường). */
    public function testMixedCaseSeatStatusIsStillBooked(): void
    {
        [$fx, $customer, $hold] = $this->heldSeats();
        $this->pdo->prepare("UPDATE showtime_seats SET status = 'HeLd' WHERE showtime_id = ? AND status = 'held'")
            ->execute([$fx['showtimeId']]);

        $view = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $hold);

        $this->assertSame(BookingService::CREATED, $view['outcome']);
        $this->assertCount(2, $view['items']);
        foreach ([$fx['seats'][0], $fx['seats'][1]] as $seatId) {
            $this->assertSame('pending_payment', $this->seat($fx['showtimeId'], $seatId)['status']);
        }
    }

    /** `status` lệch hoa thường giữ hành vi cũ: hold ⇒ từ chối nghiệp vụ, đơn ⇒ trạng thái bất nhất, không ghi. */
    public function testMixedCaseStatusKeepsExistingOutcome(): void
    {
        [$fx, $customer, $hold] = $this->heldSeats();
        $this->pdo->prepare("UPDATE seat_holds SET status = 'ACTIVE' WHERE public_code = ?")->execute([$hold]);
        $error = $this->caught(fn () => $this->service->createFromHold($customer['sessionId'], $customer['userId'], $hold));
        $this->assertInstanceOf(BookingException::class, $error);
        $this->assertSame(BookingException::HOLD_NOT_ACTIVE, $error->reason());

        $this->pdo->prepare("UPDATE seat_holds SET status = 'active' WHERE public_code = ?")->execute([$hold]);
        $code = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $hold)['code'];
        $this->pdo->prepare("UPDATE bookings SET status = 'Pending_Payment' WHERE public_code = ?")->execute([$code]);
        $before = $this->inventorySnapshot($fx['showtimeId']);

        $error = $this->caught(fn () => $this->service->cancelPending($customer['userId'], $customer['sessionId'], $code));

        $this->assertInstanceOf(BookingException::class, $error);
        $this->assertSame(BookingException::INCONSISTENT_STATE, $error->reason());
        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
    }

    /** Câu đọc trước transaction lỗi ⇒ lỗi driver, message không mang mã công khai đã bind. */
    public function testLookupFailureOutsideTransactionKeepsCodeOutOfMessage(): void
    {
        $code = bin2hex(random_bytes(24));
        [$fault, $connection] = $this->faultConnection();
        $lookup = '/from `bookings` where `public_code`/';
        $fault->failExecute($lookup, 1, 1205);

        $error = $this->caught(fn () => (new BookingService($connection))->cancelPending(null, $this->makeSession(), $code));

        $this->assertSame(1, $fault->executeCount($lookup), 'Lỗi phải được tiêm đúng một lần.');
        $this->assertContains($code, $fault->injectedBindings());
        $this->assertNotNull($error);
        $this->assertSame(PDOException::class, $error::class, $error->getMessage());
        $this->assertStringNotContainsString($code, $error->getMessage());
    }

    /** @return array{0:array{showtimeId:int,roomId:int,seats:list<int>},1:array{userId:int,sessionId:int},2:string} */
    private function heldSeats(): array
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();

        return [$fx, $customer, $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]])];
    }

    private function bookingCount(int $showtimeId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM bookings WHERE showtime_id = ?');
        $statement->execute([$showtimeId]);
        return (int) $statement->fetchColumn();
    }

    /**
     * @param list<string> $events
     * @return list<string> bảng của từng câu khóa (`for update` / `for share`), đúng thứ tự
     */
    private function lockedTables(array $events): array
    {
        $tables = [];
        foreach ($events as $sql) {
            if (preg_match('/ for (update|share)\z/', $sql) === 1 && preg_match('/ from `(\w+)`/', $sql, $m) === 1) {
                $tables[] = $m[1];
            }
        }
        return $tables;
    }

    /** @return array{0:FaultInjectingPdo,1:Connection} */
    private function faultConnection(): array
    {
        $pdo = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->faultPdos[] = $pdo;

        return [$pdo, LaravelConnection::on($pdo)];
    }

    private function caught(callable $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $e) {
            return $e;
        }
        return null;
    }
}
