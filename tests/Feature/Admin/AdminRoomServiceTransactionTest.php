<?php

declare(strict_types=1);

namespace App\Tests\Feature\Admin;

use App\Database\UtcMySqlConnection;
use App\Services\AdminRoomService;
use App\Services\RoomException;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\VerifyDatabaseIdentity;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * AdminRoomService trên connection Laravel (P6 T7, r2 A3/A5/A6/B1/C1/C4/C5): thứ tự khóa rạp → loại ghế
 * → ghi; phòng → loại ghế (chỉ set_type) → ghế id tăng; token và trạng thái connection sau lỗi.
 * Connection dựng thẳng trên FaultInjectingPdo; fixture commit thật, dọn theo id.
 */
final class AdminRoomServiceTransactionTest extends TestCase
{
    private const SET_RC = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';

    private PDO $fixturePdo;
    private FaultInjectingPdo $pdo;
    private UtcMySqlConnection $connection;
    /** @var list<PDO> */
    private array $reconnected = [];
    private ?int $cinemaId = null;
    /** @var list<int> */
    private array $roomIds = [];

    protected function setUp(): void
    {
        $this->fixturePdo = self::plainPdo();
        VerifyDatabaseIdentity::assert($this->fixturePdo);
        $tag = bin2hex(random_bytes(6));
        $this->fixturePdo->prepare('INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)')
            ->execute(['p6-rm-tx-' . $tag, 'Rạp tx ' . $tag, 'addr', 'Asia/Ho_Chi_Minh']);
        $this->cinemaId = (int) $this->fixturePdo->lastInsertId();
        $this->usePdo(new FaultInjectingPdo(self::dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD')));
    }

    protected function tearDown(): void
    {
        // Dọn theo rạp fixture: cả phòng mà ca hỏng giữa chừng chưa kịp ghi nhận id.
        if ($this->cinemaId !== null) {
            $this->fixturePdo->prepare('DELETE s FROM seats s JOIN rooms r ON r.id = s.room_id WHERE r.cinema_id = ?')->execute([$this->cinemaId]);
            $this->fixturePdo->prepare('DELETE FROM rooms WHERE cinema_id = ?')->execute([$this->cinemaId]);
            $this->fixturePdo->prepare('DELETE FROM cinemas WHERE id = ?')->execute([$this->cinemaId]);
        }
    }

    public function test_create_locks_cinema_then_seat_type_before_writes(): void
    {
        $result = $this->create(2, 3);

        $this->assertSame(6, $result['seatCount']);
        $this->assertEvents([
            self::SET_RC, 'BEGIN',
            '/\Aselect `id` from `cinemas` where `id` = \? and `is_active` = \? limit 1 lock in share mode\z/',
            '/\Aselect `id` from `seat_types` where `code` = \? and `is_active` = \? limit 1 lock in share mode\z/',
            '/\Ainsert into `rooms` /',
            '/\Ainsert into `seats` .* values (\(\?, \?, \?, \?, \?, \?, 1, UTC_TIMESTAMP\(6\), UTC_TIMESTAMP\(6\)\)(, )?){6}\z/',
            '/\Aselect count\(\*\) as `aggregate` from `seats` where `room_id` = \?\z/',
            '/\Aselect `id`, `cinema_id`, .* from `rooms` where `id` = \? limit 1 for update\z/',
            'COMMIT',
        ]);
    }

    public function test_seat_update_keeps_lock_order_and_writes_only_changed_seats(): void
    {
        $room = $this->create(1, 3);
        $seatIds = $this->seatIds($room['roomId']);
        $service = new AdminRoomService($this->connection);

        $this->freshPdo();
        $result = $service->updateSeats($room['roomId'], $room['updatedAt'], 'set_type', [$seatIds[2], $seatIds[0]], 'vip');
        $this->assertSame(2, $result['changedCount']);
        $this->assertEvents([
            self::SET_RC, 'BEGIN',
            '/\Aselect `id`, `cinema_id`, .* from `rooms` where `id` = \? limit 1 for update\z/',
            '/\Aselect `id` from `seat_types` where `code` = \? .* lock in share mode\z/',
            '/\Aselect `id`, `seat_type_id`, `is_active` from `seats` where `room_id` = \? and `id` in \(\?, \?\) order by `id` asc for update\z/',
            '/\Aupdate `seats` set `seat_type_id` = \?, `updated_at` = UTC_TIMESTAMP\(6\) where `room_id` = \? and `id` in \(\?, \?\)\z/',
            '/\Aupdate `rooms` set `updated_at` = COALESCE\(GREATEST\(.* where `id` = \? and `updated_at` <=> \?\z/',
            '/ for update\z/',
            'COMMIT',
        ]);
        $this->assertGreaterThan($room['updatedAt'], $result['updatedAt']);

        // Khóa/mở không chạm seat_types; chỉ ghế khác trạng thái đích bị ghi.
        $this->freshPdo();
        $result = $service->updateSeats($room['roomId'], $result['updatedAt'], 'deactivate', [$seatIds[1]], null);
        $this->assertSame(1, $result['changedCount']);
        $this->assertSame([], preg_grep('/seat_types/', $this->pdo->events()));

        // No-op: không DML, token giữ nguyên.
        $this->freshPdo();
        $same = $service->updateSeats($room['roomId'], $result['updatedAt'], 'deactivate', [$seatIds[1]], null);
        $this->assertSame(AdminRoomService::UNCHANGED, $same['outcome']);
        $this->assertSame($result['updatedAt'], $same['updatedAt']);
        $this->assertSame([], preg_grep('/\Aupdate /', $this->pdo->events()));
        $this->assertSame($result['updatedAt'], $this->tokenOf($room['roomId']));
    }

    public function test_duplicate_seat_ids_are_rejected_before_connection_use(): void
    {
        $room = $this->create(1, 2);
        $seatIds = $this->seatIds($room['roomId']);
        $resolved = 0;
        $lazy = new UtcMySqlConnection(function () use (&$resolved): PDO {
            $resolved++;
            return $this->pdo;
        }, 'cinema_booking_test', '', ['driver' => 'mysql', 'name' => 'p6-room-lazy']);

        try {
            (new AdminRoomService($lazy))->updateSeats($room['roomId'], $room['updatedAt'], 'deactivate', [$seatIds[0], $seatIds[0]], null);
            $this->fail('Cần INVALID_INPUT.');
        } catch (RoomException $e) {
            $this->assertSame(RoomException::INVALID_INPUT, $e->reason());
            $this->assertSame('seat_ids', $e->context()['field'] ?? null);
        }
        $this->assertSame(0, $resolved, 'Không mở PDO trước khi từ chối id trùng.');
    }

    public function test_write_keeps_updated_at_token_semantics(): void
    {
        $room = $this->create(1, 1);
        $this->fixturePdo->prepare('UPDATE rooms SET updated_at = ? WHERE id = ?')->execute(['2099-01-01 00:00:00.000000', $room['roomId']]);
        $service = new AdminRoomService($this->connection);

        $result = $service->update($room['roomId'], '2099-01-01 00:00:00.000000', ['code' => 'RM-NEW-' . bin2hex(random_bytes(3)), 'name' => 'Phòng mới']);
        $this->assertSame('2099-01-01 00:00:00.000001', $result['updatedAt']);

        $this->fixturePdo->prepare('UPDATE rooms SET updated_at = NULL WHERE id = ?')->execute([$room['roomId']]);
        $result = $service->update($room['roomId'], null, ['code' => 'RM-NUL-' . bin2hex(random_bytes(3)), 'name' => 'Phòng null']);
        $this->assertNotNull($result['updatedAt']);
        $this->assertSame($result['updatedAt'], $this->tokenOf($room['roomId']));

        $this->assertReason(RoomException::STALE, fn () => $service->update($room['roomId'], '2000-01-01 00:00:00.000000', ['code' => 'X1', 'name' => 'X']));
        $this->assertSame(0, $this->connection->transactionLevel());
    }

    public function test_failed_commit_disconnects_and_reports_unknown(): void
    {
        $room = $this->create(1, 1);
        $this->pdo->failNextCommit('commit_then_throw');

        $this->assertReason(RoomException::COMMIT_OUTCOME_UNKNOWN, fn () => (new AdminRoomService($this->connection))
            ->update($room['roomId'], $room['updatedAt'], ['code' => 'RM-ACK-' . bin2hex(random_bytes(3)), 'name' => 'Mất ACK']));
        $this->assertDisconnected();

        $this->assertWriteAfterFaultCommits();
        $this->assertCount(1, $this->reconnected);
        $this->assertFalse($this->reconnected[0]->inTransaction());
    }

    public function test_server_rollback_during_seat_insert_stops_dml(): void
    {
        $before = $this->roomCount();
        $this->pdo->failExecute('/\Ainsert into `seats`/', 1, 1213, serverRollback: true);

        try {
            (new AdminRoomService($this->connection))->create($this->createFields(2, 2));
            $this->fail('Deadlock phải nổi lên.');
        } catch (PDOException $e) {
            $this->assertNotInstanceOf(RoomException::class, $e);
            $this->assertSame(1213, (int) ($e->errorInfo[1] ?? 0));
        }

        $events = $this->pdo->events();
        $this->assertMatchesRegularExpression('/\Ainsert into `seats`/', (string) end($events));
        $this->assertSame(0, $this->pdo->rollbackCallCount());
        $this->assertDisconnected();
        $this->assertSame($before, $this->roomCount(), 'DB đã rollback cả phòng.');
        $this->assertWriteAfterFaultCommits();
    }

    public function test_begin_reconnected_to_other_pdo_is_rejected(): void
    {
        $before = $this->roomCount();
        $this->pdo->failNextBegin('MySQL server has gone away', 2006);

        $this->assertReason(RoomException::TRANSACTION_BEGIN_FAILED, fn () => (new AdminRoomService($this->connection))->create($this->createFields(1, 1)));

        $this->assertCount(1, $this->reconnected);
        $this->assertFalse($this->reconnected[0]->inTransaction());
        $this->assertSame([self::SET_RC, 'BEGIN'], $this->pdo->events());
        $this->assertSame([], $this->dmlEvents($this->reconnected[0]), 'Không DML trên PDO Laravel vừa nối lại.');
        $this->assertDisconnected();
        $this->assertSame($before, $this->roomCount());
        $this->assertWriteAfterFaultCommits();
    }

    public function test_caller_transaction_is_rejected_on_pdo_level(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->assertReason(RoomException::CALLER_TRANSACTION, fn () => (new AdminRoomService($this->connection))->create($this->createFields(1, 1)));
        } finally {
            $this->pdo->rollBack();
        }
        $this->assertSame(0, $this->pdo->executeCount('/\A(insert|update)/'));
    }

    // ==============================================================

    /** @return array{outcome:string,roomId:int,seatCount:int,updatedAt:string} */
    private function create(int $rows, int $cols): array
    {
        $result = (new AdminRoomService($this->connection))->create($this->createFields($rows, $cols));
        $this->roomIds[] = $result['roomId'];

        return $result;
    }

    /** @return array<string,string> */
    private function createFields(int $rows, int $cols): array
    {
        return [
            'cinema_id' => (string) $this->cinemaId,
            'code' => 'RM-' . strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Phòng tx',
            'row_count' => (string) $rows,
            'col_count' => (string) $cols,
        ];
    }

    /** @return list<int> */
    private function seatIds(int $roomId): array
    {
        $statement = $this->fixturePdo->prepare('SELECT id FROM seats WHERE room_id = ? ORDER BY id');
        $statement->execute([$roomId]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function tokenOf(int $roomId): ?string
    {
        $statement = $this->fixturePdo->prepare('SELECT updated_at FROM rooms WHERE id = ?');
        $statement->execute([$roomId]);
        $value = $statement->fetchColumn();

        return $value === null ? null : (string) $value;
    }

    private function roomCount(): int
    {
        $statement = $this->fixturePdo->prepare('SELECT COUNT(*) FROM rooms WHERE cinema_id = ?');
        $statement->execute([$this->cinemaId]);

        return (int) $statement->fetchColumn();
    }

    private function assertReason(string $reason, callable $call): void
    {
        try {
            $call();
            $this->fail("Cần RoomException {$reason}.");
        } catch (RoomException $e) {
            $this->assertSame($reason, $e->reason(), $e->getMessage());
        }
    }

    /** Câu ghi kế tiếp trên cùng connection (như lưu session) tự commit, đọc lại được từ PDO độc lập. */
    private function assertWriteAfterFaultCommits(): void
    {
        $name = 'Rạp tx ' . random_int(100, 999);
        $this->connection->table('cinemas')->where('id', $this->cinemaId)->update(['name' => $name]);
        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertFalse($this->connection->getPdo()->inTransaction());
        $statement = $this->fixturePdo->prepare('SELECT name FROM cinemas WHERE id = ?');
        $statement->execute([$this->cinemaId]);
        $this->assertSame($name, $statement->fetchColumn());
    }

    private function assertDisconnected(): void
    {
        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertNull($this->connection->getRawPdo(), 'Connection phải bị ngắt.');
        $this->assertFalse($this->pdo->inTransaction());
    }

    /** @param list<string> $expected chuỗi nguyên văn hoặc regex `/…/` */
    private function assertEvents(array $expected): void
    {
        $events = $this->pdo->events();
        $this->assertCount(count($expected), $events, implode("\n", $events));
        foreach ($expected as $index => $pattern) {
            if ($pattern[0] === '/') {
                $this->assertMatchesRegularExpression($pattern, $events[$index]);
            } else {
                $this->assertSame($pattern, $events[$index]);
            }
        }
    }

    private function freshPdo(): void
    {
        $this->pdo = new FaultInjectingPdo(self::dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'));
        $this->connection->setPdo($this->pdo);
    }

    private function usePdo(FaultInjectingPdo $pdo): void
    {
        $this->pdo = $pdo;
        $this->connection = new UtcMySqlConnection($pdo, 'cinema_booking_test', '', ['driver' => 'mysql', 'name' => 'p6-room-test']);
        $this->connection->setReconnector(function (UtcMySqlConnection $connection): void {
            $fresh = new FaultInjectingPdo(self::dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'));
            $this->reconnected[] = $fresh;
            $connection->setPdo($fresh);
        });
    }

    /** Sự kiện ngoài danh sách được phép (đọc, đặt isolation, mốc transaction), cả `execute` lẫn `exec`. @return list<string> */
    private function dmlEvents(PDO $pdo): array
    {
        if (!$pdo instanceof FaultInjectingPdo) {
            return ['PDO không ghi log'];
        }

        return array_values(array_filter(
            $pdo->events(),
            static fn (string $event): bool => preg_match(
                '/\A(?:select [^;]+|SET TRANSACTION ISOLATION LEVEL READ COMMITTED|BEGIN|COMMIT|ROLLBACK)\z/s',
                $event
            ) !== 1
        ));
    }

    private static function dsn(): string
    {
        return sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT'));
    }

    private static function plainPdo(): PDO
    {
        return new PDO(self::dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
}
