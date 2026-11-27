<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Services\HoldException;
use App\Services\HoldExpiry;
use App\Services\HoldService;
use App\Services\SeatAllocationQueries;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use Illuminate\Database\Connection;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Giao dịch, isolation, biên hết hạn của HoldService trên connection Laravel (P7 T6). Lỗi tiêm qua
 * FaultInjectingPdo; connection fixture dùng để kiểm dữ liệu và commit chen ngang.
 *
 * @group integration
 */
final class HoldTransactionTest extends TestCase
{
    use HoldFixtureTrait;

    private HoldService $service;
    /** @var list<FaultInjectingPdo> */
    private array $faultPdos = [];

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->service = new HoldService(LaravelConnection::on($this->pdo));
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
        $this->tearDownHoldFixture('HoldTransactionTest');
    }

    /** Commit ném khi transaction còn mở ⇒ chưa biết kết quả, không còn hàng dở, connection bị bỏ. */
    public function testCommitFailureWithOpenTransactionDropsConnection(): void
    {
        $fx = $this->makeFixture();
        [$fault, $connection] = $this->faultConnection();
        $fault->failNextCommit('throw_keep_open');

        $error = $this->caught(fn () => (new HoldService($connection))->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]));

        $this->assertInstanceOf(HoldException::class, $error);
        $this->assertSame(HoldException::COMMIT_OUTCOME_UNKNOWN, $error->reason());
        $this->assertFalse($fault->inTransaction());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull($connection->getRawPdo());
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
        $this->assertSame(self::SEATS_PER_ROOM, $this->availableCount($fx['showtimeId']));
    }

    /** BEGIN nối sang PDO khác (không có READ COMMITTED) ⇒ lỗi trước mọi câu khóa. */
    public function testBeginReconnectingToAnotherPdoIsRejected(): void
    {
        $fx = $this->makeFixture();
        [$fault, $connection] = $this->faultConnection();
        $fault->failNextBegin('MySQL server has gone away', 2006);

        $error = $this->caught(fn () => (new HoldService($connection))->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]));

        $this->assertNotNull($error);
        $this->assertStringContainsString('BEGIN không mở đúng một transaction', $error->getMessage());
        $this->assertSame(0, $fault->executeCount('/./'));
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    /** DB tự rollback vì deadlock ⇒ không câu lệnh nào chạy sau đó, lỗi gốc là lỗi driver. */
    public function testServerRollbackStopsAllFurtherStatements(): void
    {
        $fx = $this->makeFixture();
        [$fault, $connection] = $this->faultConnection();
        $fault->failExecute('/\Ainsert into `seat_holds`/', 1, 1213, serverRollback: true);

        $error = $this->caught(fn () => (new HoldService($connection))->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]));

        $this->assertNotNull($error);
        $this->assertSame(PDOException::class, $error::class, $error->getMessage());
        $this->assertSame(1213, $error->errorInfo[1] ?? null);
        $events = $fault->events();
        $this->assertStringStartsWith('insert into `seat_holds`', (string) end($events));
        $this->assertSame(0, $fault->rollbackCallCount());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull($connection->getRawPdo());
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    public function testCallerLaravelTransactionIsRejected(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $connection = LaravelConnection::on($this->pdo);
        $connection->beginTransaction();
        try {
            $error = $this->caught(fn () => (new HoldService($connection))->create($session, $fx['showtimeId'], [$fx['seats'][0]]));
            $this->assertSame(1, $connection->transactionLevel());
        } finally {
            $connection->rollBack();
        }

        $this->assertInstanceOf(HoldException::class, $error);
        $this->assertSame(HoldException::CALLER_TRANSACTION, $error->reason());
    }

    /** READ COMMITTED thật: đọc thường lần hai trong cùng transaction thấy commit chen ngang. */
    public function testTransactionReadsLatestCommittedRows(): void
    {
        $fx = $this->makeFixture();
        $seat = $fx['seats'][7];
        [$fault, $connection] = $this->faultConnection();
        $versions = [];
        $read = static fn (): int => (int) $fault->query(
            "SELECT version FROM showtime_seats WHERE showtime_id = {$fx['showtimeId']} AND seat_id = {$seat}"
        )->fetchColumn();
        $fault->afterExecute('/\Aselect .* from `showtimes`/', function () use ($read, &$versions, $fx, $seat): void {
            $versions[] = $read();
            $this->pdo->prepare('UPDATE showtime_seats SET version = 40 WHERE showtime_id = ? AND seat_id = ?')
                ->execute([$fx['showtimeId'], $seat]);
            $versions[] = $read();
        });

        (new HoldService($connection))->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]);

        $this->assertSame([1, 40], $versions);
    }

    /** Biên micro giây: tới hạn khi `expires_at <= now`, còn hiệu lực khi `expires_at > now`. */
    public function testExpiryBoundaryIsInclusive(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $view = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);
        $connection = LaravelConnection::on($this->pdo);
        $queries = new SeatAllocationQueries($connection);
        $oneMicroEarlier = $this->at($this->utc($view['expiresAt'])->modify('-1 microsecond'));

        $this->assertNotNull($queries->currentHold($session, $fx['showtimeId'], $oneMicroEarlier));
        $this->assertNull($queries->currentHold($session, $fx['showtimeId'], $view['expiresAt']));

        $connection->beginTransaction();
        try {
            $expiry = new HoldExpiry($connection);
            $this->assertSame(0, $expiry->expireDue($fx['showtimeId'], $oneMicroEarlier));
            $this->assertSame(1, $expiry->expireDue($fx['showtimeId'], $view['expiresAt']));
        } finally {
            $connection->rollBack();
        }
    }

    /** `status` lệch hoa thường (collation không phân biệt) giữ hành vi cũ: từ chối nghiệp vụ, không lỗi lạ. */
    public function testMixedCaseStatusIsRejectedAsBusinessError(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $view = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);
        $this->pdo->prepare("UPDATE seat_holds SET status = 'ACTIVE' WHERE public_code = ?")->execute([$view['publicCode']]);
        $this->pdo->prepare("UPDATE showtime_seats SET status = 'Available' WHERE showtime_id = ? AND seat_id = ?")
            ->execute([$fx['showtimeId'], $fx['seats'][3]]);
        $before = $this->inventorySnapshot($fx['showtimeId']);

        foreach ([
            'replace' => fn () => $this->service->replace($session, $view['publicCode'], [$fx['seats'][1]]),
            'release' => fn () => $this->service->release($session, $view['publicCode']),
        ] as $operation => $call) {
            $error = $this->caught($call);
            $this->assertInstanceOf(HoldException::class, $error, $operation);
            $this->assertSame(HoldException::HOLD_NOT_ACTIVE, $error->reason(), $operation);
        }
        $error = $this->caught(fn () => $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][3]]));
        $this->assertInstanceOf(HoldException::class, $error);
        $this->assertSame(HoldException::SEATS_UNAVAILABLE, $error->reason());

        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
    }

    /** Câu đọc trước transaction lỗi ⇒ lỗi driver, message không mang mã công khai đã bind. */
    public function testLookupFailureOutsideTransactionKeepsCodeOutOfMessage(): void
    {
        $code = bin2hex(random_bytes(24));
        [$fault, $connection] = $this->faultConnection();
        $lookup = '/from `seat_holds` where `public_code`/';
        $fault->failExecute($lookup, 1, 1205);

        $error = $this->caught(fn () => (new HoldService($connection))->release($this->makeSession(), $code));

        $this->assertSame(1, $fault->executeCount($lookup), 'Lỗi phải được tiêm đúng một lần.');
        $this->assertContains($code, $fault->injectedBindings());
        $this->assertNotNull($error);
        $this->assertSame(PDOException::class, $error::class, $error->getMessage());
        $this->assertStringNotContainsString($code, $error->getMessage());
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
