<?php

declare(strict_types=1);

namespace App\Tests\Feature\Admin;

use App\Database\UtcMySqlConnection;
use App\Services\CancelShowtimeException;
use App\Services\CreateShowtimeException;
use App\Services\PublishException;
use App\Services\ShowtimeCanceller;
use App\Services\ShowtimeCreator;
use App\Services\ShowtimePublisher;
use App\Services\ShowtimeQueries;
use App\Services\ShowtimeUpdater;
use App\Services\UpdateShowtimeException;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\VerifyDatabaseIdentity;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Service ghi suất chiếu trên connection Laravel (P6 T8–T9, r2 A3/A4/A6/B1/B4/C1/C4): thứ tự câu lệnh và
 * khóa, READ COMMITTED trên đúng PDO, token `updated_at`, đổi phòng giữa pre-read và khóa, trạng thái
 * connection sau lỗi. Connection dựng thẳng trên FaultInjectingPdo; fixture commit thật, dọn theo id.
 */
final class ShowtimeWriteTransactionTest extends TestCase
{
    private const SET_RC = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';

    private PDO $fixturePdo;
    private FaultInjectingPdo $pdo;
    private UtcMySqlConnection $connection;
    /** @var list<PDO> */
    private array $reconnected = [];
    /** @var array<string,list<int>> */
    private array $ids = [];
    private int $roomId;
    private int $otherRoomId;
    private int $movieId;
    private DateTimeImmutable $startsAt;
    private int $cinemaId;

    protected function setUp(): void
    {
        $this->fixturePdo = self::plainPdo();
        VerifyDatabaseIdentity::assert($this->fixturePdo);
        $tag = bin2hex(random_bytes(6));
        $cinemaId = $this->cinemaId = $this->insert('cinemas', ['code' => 'p6-st-' . $tag, 'name' => 'Rạp st ' . $tag, 'address' => 'addr', 'timezone' => 'Asia/Ho_Chi_Minh', 'is_active' => 1]);
        $room = ['cinema_id' => $cinemaId, 'name' => 'Phòng st', 'row_count' => 1, 'col_count' => 1, 'layout_version' => 1, 'is_active' => 1];
        $this->roomId = $this->insert('rooms', ['code' => 'ST-A-' . $tag] + $room);
        $this->otherRoomId = $this->insert('rooms', ['code' => 'ST-B-' . $tag] + $room);
        $this->movieId = $this->insert('movies', ['slug' => 'p6-st-' . $tag, 'title' => 'Phim st', 'duration_minutes' => 100, 'status' => 'published']);
        $standard = (int) $this->fixturePdo->query("SELECT id FROM seat_types WHERE code = 'standard' AND is_active = 1")->fetchColumn();
        $this->assertGreaterThan(0, $standard, 'DB verify cần loại ghế standard active.');
        $this->insert('seats', ['room_id' => $this->roomId, 'seat_type_id' => $standard, 'code' => 'A1', 'row_label' => 'A', 'row_index' => 1, 'col_index' => 1, 'is_active' => 1]);
        $this->insert('price_rules', ['cinema_id' => $cinemaId, 'seat_type_id' => $standard, 'format' => '2D', 'price_vnd' => 90000, 'priority' => 0, 'is_active' => 1]);
        // Loại ghế thứ hai để chứng minh giá đọc theo lô (một statement cho mọi loại).
        $vip = (int) $this->fixturePdo->query("SELECT id FROM seat_types WHERE code = 'vip' AND is_active = 1")->fetchColumn();
        $this->assertGreaterThan(0, $vip, 'DB verify cần loại ghế vip active.');
        $this->insert('seats', ['room_id' => $this->roomId, 'seat_type_id' => $vip, 'code' => 'A2', 'row_label' => 'A', 'row_index' => 1, 'col_index' => 2, 'is_active' => 1]);
        $this->insert('price_rules', ['cinema_id' => $cinemaId, 'seat_type_id' => $vip, 'format' => '2D', 'price_vnd' => 130000, 'priority' => 0, 'is_active' => 1]);
        $now = new DateTimeImmutable((string) $this->fixturePdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn(), new DateTimeZone('UTC'));
        $this->startsAt = $now->modify('+400 days')->setTime(10, 0);
        $this->usePdo();
    }

    protected function tearDown(): void
    {
        foreach ($this->ids['showtimes'] ?? [] as $id) {
            $this->fixturePdo->prepare('DELETE FROM showtime_seats WHERE showtime_id = ?')->execute([$id]);
        }
        foreach (['showtimes', 'price_rules', 'seats', 'movies', 'rooms', 'cinemas'] as $table) {
            foreach ($this->ids[$table] ?? [] as $id) {
                $this->fixturePdo->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
            }
        }
    }

    public function test_create_keeps_lock_order_and_runs_read_committed(): void
    {
        $id = $this->createDraft();

        $this->assertEvents([
            self::SET_RC, 'BEGIN',
            '/\Aselect `id`, `cinema_id`, .* from `rooms` where `id` = \? limit 1 for update\z/',
            '/\Aselect `id`, `timezone`, `is_active` from `cinemas` where `id` = \? limit 1\z/',
            '/\Aselect `id`, `title`, `duration_minutes`, `status` from `movies` where `id` = \? limit 1 for share\z/',
            '/\Aselect UTC_TIMESTAMP\(6\) as now_utc\z/',
            '/\Aselect `id`, `status`, `starts_at`, `occupied_until` from `showtimes` where `room_id` = \? and `id` <> \? and `status` <> \? and `starts_at` < \? and `occupied_until` > \? order by `starts_at` asc, `id` asc\z/',
            '/\Ainsert into `showtimes` \(.*`status`, `created_at`, `updated_at`\) values \(.*UTC_TIMESTAMP\(6\), UTC_TIMESTAMP\(6\)\)\z/',
            'COMMIT',
        ]);
        $row = $this->showtimeRow($id);
        $this->assertSame('draft', $row['status']);
        $this->assertSame($this->at($this->startsAt), $row['starts_at'], 'Giữ micro giây và UTC.');
    }

    public function test_update_keeps_lock_order_and_token_semantics(): void
    {
        $id = $this->createDraft();
        $this->fixturePdo->prepare('UPDATE showtimes SET updated_at = ? WHERE id = ?')->execute(['2099-01-01 00:00:00.000000', $id]);
        $this->freshPdo();

        $result = $this->update($id, '2099-01-01 00:00:00.000000', $this->startsAt->modify('+1 hour'));

        $this->assertSame(ShowtimeUpdater::UPDATED, $result['outcome']);
        $this->assertSame('2099-01-01 00:00:00.000001', $result['updatedAt'], 'Token tăng ít nhất 1 µs khi đồng hồ DB lùi.');
        $this->assertEvents([
            '/\Aselect `id`, `room_id` from `showtimes` where `id` = \? limit 1\z/',
            self::SET_RC, 'BEGIN',
            '/\Aselect `id`, `cinema_id`, .* from `rooms` where `id` = \? limit 1 for update\z/',
            '/\Aselect `id`, `room_id`, `movie_id`, `status`, .* from `showtimes` where `id` = \? limit 1 for update\z/',
            '/\Aselect count\(\*\) as `aggregate` from `showtime_seats` where `showtime_id` = \?\z/',
            '/\Aselect count\(\*\) as `aggregate` from `seat_holds` where `showtime_id` = \?\z/',
            '/\Aselect count\(\*\) as `aggregate` from `bookings` where `showtime_id` = \?\z/',
            '/from `cinemas` where `id` = \? limit 1\z/',
            '/from `movies` where `id` = \? limit 1\z/',
            '/\Aselect UTC_TIMESTAMP\(6\)/',
            '/\Aselect `id`, `status`, `starts_at`, `occupied_until` from `showtimes` where `room_id` = \?/',
            '/\Aupdate `showtimes` set `starts_at` = \?.*`updated_at` = GREATEST\(UTC_TIMESTAMP\(6\), updated_at \+ INTERVAL 1 MICROSECOND\) where `id` = \? and `room_id` = \? and `status` = \? and `updated_at` = \?\z/',
            '/from `showtimes` where `id` = \? limit 1 for update\z/',
            'COMMIT',
        ]);

        // No-op: không UPDATE, token giữ nguyên.
        $this->freshPdo();
        $same = $this->update($id, $result['updatedAt'], $this->startsAt->modify('+1 hour'));
        $this->assertSame(ShowtimeUpdater::UNCHANGED, $same['outcome']);
        $this->assertSame($result['updatedAt'], $same['updatedAt']);
        $this->assertSame([], preg_grep('/\Aupdate /', $this->pdo->events()));
    }

    public function test_room_changed_between_pre_read_and_lock_is_rejected_before_dml(): void
    {
        $id = $this->createDraft();
        $token = $this->showtimeRow($id)['updated_at'];
        $this->freshPdo();
        $this->pdo->afterExecute('/\Aselect `id`, `room_id` from `showtimes`/', function () use ($id): void {
            $this->fixturePdo->prepare('UPDATE showtimes SET room_id = ? WHERE id = ?')->execute([$this->otherRoomId, $id]);
        });
        $before = $this->showtimeRow($id);

        try {
            $this->update($id, (string) $token, $this->startsAt->modify('+2 hours'));
            $this->fail('Cần ROOM_CHANGED.');
        } catch (UpdateShowtimeException $e) {
            $this->assertSame(UpdateShowtimeException::ROOM_CHANGED, $e->reason());
        }

        $this->assertSame([], $this->dmlEvents($this->pdo), 'Không DML nào (execute hay exec) trên connection của service.');
        $after = $this->showtimeRow($id);
        $this->assertSame($this->otherRoomId, (int) $after['room_id']);
        $this->assertSame(['room_id' => $after['room_id']] + $before, $after, 'Lịch, trạng thái, token giữ nguyên.');
        $this->assertSame(0, $this->inventoryCount($id));
        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function test_create_commit_failure_disconnects_and_reports_candidate_id(): void
    {
        $insertedId = 0;
        $this->pdo->failNextCommit('throw_keep_open', function (PDO $pdo) use (&$insertedId): bool {
            $insertedId = (int) $pdo->lastInsertId();
            return true;
        });

        try {
            $this->createDraft();
            $this->fail('Cần COMMIT_OUTCOME_UNKNOWN.');
        } catch (CreateShowtimeException $e) {
            $this->assertSame(CreateShowtimeException::COMMIT_OUTCOME_UNKNOWN, $e->reason());
            $this->assertGreaterThan(0, $insertedId);
            $this->assertSame($insertedId, $e->context()['showtime_id'] ?? null, 'Id ứng viên đúng id vừa INSERT.');
            $this->assertFalse($this->showtimeExists($insertedId), 'Transaction còn mở đã được rollback.');
        } finally {
            // Regression lỡ commit: dọn theo id lấy từ hook, chỉ khi suất thuộc phòng fixture.
            if ($insertedId > 0 && $this->belongsToFixture($insertedId)) {
                $this->ids['showtimes'][] = $insertedId;
            }
        }
        $this->assertDisconnected();
        $this->assertWriteAfterFaultCommits();
    }

    public function test_server_rollback_during_create_stops_dml(): void
    {
        $this->pdo->failExecute('/\Ainsert into `showtimes`/', 1, 1213, serverRollback: true);

        try {
            $this->createDraft();
            $this->fail('Deadlock phải nổi lên.');
        } catch (PDOException $e) {
            $this->assertNotInstanceOf(CreateShowtimeException::class, $e);
            $this->assertSame(['40001', 1213], [$e->errorInfo[0] ?? null, (int) ($e->errorInfo[1] ?? 0)]);
        }

        $events = $this->pdo->events();
        $this->assertMatchesRegularExpression('/\Ainsert into `showtimes`/', (string) end($events));
        $this->assertSame(0, $this->pdo->rollbackCallCount());
        $this->assertDisconnected();
        $this->assertWriteAfterFaultCommits();
    }

    public function test_begin_reconnected_to_other_pdo_is_rejected_for_both_services(): void
    {
        $id = $this->createDraft();
        $token = (string) $this->showtimeRow($id)['updated_at'];
        $before = $this->showtimeRow($id);
        $drafts = $this->draftCount();

        // Creator: lỗi BEGIN đi ra nguyên trạng (không bọc reason) như bản PDO cũ.
        $this->freshPdo();
        $mark = count($this->reconnected);
        $this->pdo->failNextBegin('MySQL server has gone away', 2006);
        try {
            $this->createDraft($this->startsAt->modify('+5 days'));
            $this->fail('BEGIN lệch PDO phải bị từ chối.');
        } catch (CreateShowtimeException $e) {
            $this->fail('Creator không bọc lỗi BEGIN: ' . $e->reason());
        } catch (RuntimeException $e) {
            // Lỗi của `fail()` cũng là RuntimeException: chỉ nhận đúng lỗi BEGIN của OwnedTransaction.
            $this->assertSame(RuntimeException::class, $e::class, $e->getMessage());
            $this->assertStringContainsString('BEGIN', $e->getMessage());
        }
        $this->assertBeginRejected($mark);
        $this->assertSame($drafts, $this->draftCount());

        // Updater: TRANSACTION_BEGIN_FAILED.
        $this->freshPdo();
        $mark = count($this->reconnected);
        $this->pdo->failNextBegin('MySQL server has gone away', 2006);
        try {
            $this->update($id, $token, $this->startsAt->modify('+4 hours'));
            $this->fail('Cần TRANSACTION_BEGIN_FAILED.');
        } catch (UpdateShowtimeException $e) {
            $this->assertSame(UpdateShowtimeException::TRANSACTION_BEGIN_FAILED, $e->reason());
        }
        $this->assertBeginRejected($mark);
        $this->assertSame($before, $this->showtimeRow($id));
    }

    public function test_publish_keeps_lock_order_and_reads_price_in_same_transaction(): void
    {
        $id = $this->createDraft();
        $this->freshPdo();

        $result = (new ShowtimePublisher($this->connection))->publish($id);

        $this->assertSame(ShowtimePublisher::CREATED, $result['outcome']);
        $this->assertSame(2, $result['totalSeats']);
        $events = $this->pdo->events();
        $this->assertCount(1, preg_grep('/from\s+`?price_rules`?/i', $events), 'Giá hai loại ghế đọc bằng đúng một statement.');
        $this->assertSame(1, count(array_keys($events, 'BEGIN', true)), 'Đúng một transaction.');
        $this->assertSame(1, count(array_keys($events, 'COMMIT', true)));
        $this->assertSame([], array_keys($events, 'ROLLBACK', true));
        $begin = array_search('BEGIN', $events, true);
        $price = array_key_first(preg_grep('/from\s+`?price_rules`?/i', $events));
        $commit = array_search('COMMIT', $events, true);
        $this->assertTrue($begin < $price && $price < $commit, 'Giá đọc trong transaction publish.');
        $this->assertSame(['A1' => 90000, 'A2' => 130000], $this->snapshotPrices($id));
        $this->assertOrder([
            '/\Aselect `id`, `room_id` from `showtimes` where `id` = \? limit 1\z/',
            '/\ASET TRANSACTION ISOLATION LEVEL READ COMMITTED\z/',
            '/\ABEGIN\z/',
            '/from `rooms` where `id` = \? limit 1 for update\z/',
            '/from `showtimes` where `id` = \? limit 1 for update\z/',
            '/from `showtime_seats` where `showtime_id` = \?\z/',
            '/from `cinemas` where `id` = \? limit 1 for update\z/',
            '/\Aselect `id`, `status` from `movies` where `id` = \? limit 1 for update\z/',
            '/from `seats` where `room_id` = \? order by `id` asc\z/',
            '/from `seat_types` where `id` in/',
            '/from\s+`?price_rules`?/i',
            '/\Ainsert into `showtime_seats` /',
            '/\Aupdate `showtimes` set `status` = \?, `updated_at` = UTC_TIMESTAMP\(6\) where `id` = \? and `status` = \?\z/',
            '/\ACOMMIT\z/',
        ]);
        $this->assertSame(2, $this->inventoryCount($id));
        $this->assertSame('open', $this->showtimeRow($id)['status']);

        // Replay: already_open trước mọi kiểm nguồn, không DML.
        $this->freshPdo();
        $again = (new ShowtimePublisher($this->connection))->publish($id);
        $this->assertSame(ShowtimePublisher::ALREADY_OPEN, $again['outcome']);
        $this->assertSame([], $this->dmlEvents($this->pdo));
        $this->assertSame([], preg_grep('/price_rules|`seats`|`cinemas`|`movies`/', $this->pdo->events()));
    }

    public function test_publish_large_room_chunks_inventory_under_native_prepares(): void
    {
        // Phòng legacy lớn: một câu INSERT duy nhất sẽ vượt 65.535 placeholder của native prepare khi đủ lớn.
        $standard = (int) $this->fixturePdo->query("SELECT id FROM seat_types WHERE code = 'standard' AND is_active = 1")->fetchColumn();
        $values = [];
        $params = [];
        for ($row = 1; $row <= 35; $row++) {
            for ($col = 1; $col <= 30; $col++) {
                $values[] = '(?, ?, ?, ?, ?, ?, 1)';
                array_push($params, $this->otherRoomId, $standard, "R{$row}-{$col}", "R{$row}", $row, $col);
            }
        }
        $this->fixturePdo->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active) VALUES ' . implode(', ', $values)
        )->execute($params);
        $ids = $this->fixturePdo->prepare('SELECT id FROM seats WHERE room_id = ?');
        $ids->execute([$this->otherRoomId]);
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $seatId) {
            $this->ids['seats'][] = (int) $seatId;
        }

        $id = $this->createDraft($this->startsAt->modify('+40 days'), $this->otherRoomId);
        $this->freshPdo();
        $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

        $result = (new ShowtimePublisher($this->connection))->publish($id);

        $this->assertSame(ShowtimePublisher::CREATED, $result['outcome']);
        $this->assertSame(1050, $result['totalSeats']);
        $this->assertSame(1050, $this->inventoryCount($id));
        $this->assertCount(2, preg_grep('/\Ainsert into `showtime_seats`/', $this->pdo->events()), 'Chia lô ' . ShowtimeQueries::INVENTORY_CHUNK_ROWS . ' dòng.');
        $this->assertSame('open', $this->showtimeRow($id)['status']);
    }

    public function test_cancel_keeps_lock_order(): void
    {
        $id = $this->createDraft();
        $this->freshPdo();

        $result = (new ShowtimeCanceller($this->connection))->cancel($id);

        $this->assertSame(ShowtimeCanceller::CANCELLED, $result['outcome']);
        $this->assertEvents([
            '/\Aselect `id`, `room_id` from `showtimes` where `id` = \? limit 1\z/',
            self::SET_RC, 'BEGIN',
            '/from `rooms` where `id` = \? limit 1 for update\z/',
            '/from `showtimes` where `id` = \? limit 1 for update\z/',
            '/\Aselect count\(\*\) as `aggregate` from `showtime_seats` where `showtime_id` = \?\z/',
            '/\Aupdate `showtimes` set `status` = \?, `updated_at` = UTC_TIMESTAMP\(6\) where `id` = \? and `status` = \?\z/',
            'COMMIT',
        ]);
        $this->assertSame('cancelled', $this->showtimeRow($id)['status']);
    }

    public function test_room_changed_before_publish_or_cancel_is_rejected_before_dml(): void
    {
        foreach (['publish', 'cancel'] as $action) {
            $id = $this->createDraft($this->startsAt->modify($action === 'publish' ? '+10 days' : '+11 days'));
            $this->freshPdo();
            $this->pdo->afterExecute('/\Aselect `id`, `room_id` from `showtimes`/', function () use ($id): void {
                $this->fixturePdo->prepare('UPDATE showtimes SET room_id = ? WHERE id = ?')->execute([$this->otherRoomId, $id]);
            });
            $before = $this->showtimeRow($id);

            try {
                $action === 'publish'
                    ? (new ShowtimePublisher($this->connection))->publish($id)
                    : (new ShowtimeCanceller($this->connection))->cancel($id);
                $this->fail("{$action}: cần ROOM_CHANGED.");
            } catch (PublishException|CancelShowtimeException $e) {
                $this->assertSame('ROOM_CHANGED', $e->reason(), $action);
            }

            $this->assertSame([], $this->dmlEvents($this->pdo), $action);
            $after = $this->showtimeRow($id);
            $this->assertSame(['room_id' => $after['room_id']] + $before, $after, $action);
            $this->assertSame((string) $this->otherRoomId, (string) $after['room_id']);
            $this->assertSame(0, $this->inventoryCount($id), $action);
            $this->assertSame(0, $this->connection->transactionLevel());
        }
    }

    public function test_server_rollback_during_publish_stops_dml(): void
    {
        $id = $this->createDraft();
        $this->freshPdo();
        $this->pdo->failExecute('/\Ainsert into `showtime_seats`/', 1, 1213, serverRollback: true);

        try {
            (new ShowtimePublisher($this->connection))->publish($id);
            $this->fail('Deadlock phải nổi lên.');
        } catch (PDOException $e) {
            $this->assertNotInstanceOf(PublishException::class, $e);
            $this->assertSame(['40001', 1213], [$e->errorInfo[0] ?? null, (int) ($e->errorInfo[1] ?? 0)]);
        }

        $events = $this->pdo->events();
        $this->assertMatchesRegularExpression('/\Ainsert into `showtime_seats`/', (string) end($events));
        $this->assertSame(0, $this->pdo->rollbackCallCount());
        $this->assertDisconnected();
        $this->assertSame('draft', $this->showtimeRow($id)['status']);
        $this->assertSame(0, $this->inventoryCount($id));
        $this->assertWriteAfterFaultCommits();
    }

    public function test_begin_reconnected_is_rejected_for_publish_and_cancel(): void
    {
        foreach (['publish', 'cancel'] as $index => $action) {
            $id = $this->createDraft($this->startsAt->modify('+' . (30 + $index) . ' days'));
            $before = $this->showtimeRow($id);
            $this->freshPdo();
            $mark = count($this->reconnected);
            $this->pdo->failNextBegin('MySQL server has gone away', 2006);

            try {
                $action === 'publish'
                    ? (new ShowtimePublisher($this->connection))->publish($id)
                    : (new ShowtimeCanceller($this->connection))->cancel($id);
                $this->fail("{$action}: BEGIN lệch PDO phải bị từ chối.");
            } catch (PublishException|CancelShowtimeException $e) {
                $this->fail("{$action}: lỗi BEGIN đi ra nguyên trạng, không bọc reason {$e->reason()}.");
            } catch (RuntimeException $e) {
                // Lỗi của `fail()` cũng là RuntimeException: chỉ nhận đúng lỗi BEGIN của OwnedTransaction.
                $this->assertSame(RuntimeException::class, $e::class, $e->getMessage());
                $this->assertStringContainsString('BEGIN', $e->getMessage(), $action);
            }

            $this->assertBeginRejected($mark);
            $this->assertSame($before, $this->showtimeRow($id), $action);
            $this->assertSame(0, $this->inventoryCount($id), $action);
        }
    }

    public function test_server_rollback_during_cancel_stops_dml(): void
    {
        $id = $this->createDraft();
        $this->freshPdo();
        $this->pdo->failExecute('/\Aupdate `showtimes`/', 1, 1213, serverRollback: true);

        try {
            (new ShowtimeCanceller($this->connection))->cancel($id);
            $this->fail('Deadlock phải nổi lên.');
        } catch (PDOException $e) {
            $this->assertNotInstanceOf(CancelShowtimeException::class, $e);
            $this->assertSame(['40001', 1213], [$e->errorInfo[0] ?? null, (int) ($e->errorInfo[1] ?? 0)]);
        }

        $events = $this->pdo->events();
        $this->assertMatchesRegularExpression('/\Aupdate `showtimes`/', (string) end($events));
        $this->assertSame(0, $this->pdo->rollbackCallCount());
        $this->assertDisconnected();
        $this->assertSame('draft', $this->showtimeRow($id)['status']);
        $this->assertWriteAfterFaultCommits();
    }

    public function test_publish_and_cancel_commit_failures_disconnect(): void
    {
        $id = $this->createDraft();
        $this->freshPdo();
        $this->pdo->failNextCommit('commit_then_throw');
        try {
            (new ShowtimePublisher($this->connection))->publish($id);
            $this->fail('Cần COMMIT_OUTCOME_UNKNOWN.');
        } catch (PublishException $e) {
            $this->assertSame(PublishException::COMMIT_OUTCOME_UNKNOWN, $e->reason());
        }
        $this->assertDisconnected();
        $this->assertWriteAfterFaultCommits();

        $cancelled = $this->createDraft($this->startsAt->modify('+20 days'));
        (new ShowtimeCanceller($this->connection))->cancel($cancelled);
        $this->freshPdo();
        $this->pdo->failNextCommit('rollback_then_throw');
        try {
            (new ShowtimeCanceller($this->connection))->cancel($cancelled);
            $this->fail('Cần TRANSACTION_CLOSE_FAILED.');
        } catch (CancelShowtimeException $e) {
            $this->assertSame(CancelShowtimeException::TRANSACTION_CLOSE_FAILED, $e->reason());
        }
        $this->assertDisconnected();
        $this->assertWriteAfterFaultCommits();
    }

    public function test_update_commit_failure_disconnects(): void
    {
        $id = $this->createDraft();
        $token = (string) $this->showtimeRow($id)['updated_at'];
        $this->pdo->failNextCommit('commit_then_throw');

        try {
            $this->update($id, $token, $this->startsAt->modify('+3 hours'));
            $this->fail('Cần COMMIT_OUTCOME_UNKNOWN.');
        } catch (UpdateShowtimeException $e) {
            $this->assertSame(UpdateShowtimeException::COMMIT_OUTCOME_UNKNOWN, $e->reason());
        }
        $this->assertDisconnected();
        $this->assertWriteAfterFaultCommits();
    }

    public function test_caller_transaction_on_laravel_level_is_rejected(): void
    {
        $this->connection->beginTransaction();
        try {
            try {
                $this->createDraft();
                $this->fail('Cần CALLER_TRANSACTION.');
            } catch (CreateShowtimeException $e) {
                $this->assertSame(CreateShowtimeException::CALLER_TRANSACTION, $e->reason());
            }
            $this->assertSame(1, $this->connection->transactionLevel());
        } finally {
            $this->connection->rollBack();
        }
        $this->assertSame([], $this->dmlEvents($this->pdo));
    }

    // ==============================================================

    private function createDraft(?DateTimeImmutable $startsAt = null, ?int $roomId = null): int
    {
        $startsAt ??= $this->startsAt;
        $id = (new ShowtimeCreator($this->connection))->createDraft(
            $this->movieId,
            $roomId ?? $this->roomId,
            $startsAt,
            $startsAt->modify('-30 days'),
            $startsAt->modify('-30 minutes'),
            '2D',
            'vi',
            15
        );
        $this->ids['showtimes'][] = $id;

        return $id;
    }

    /** @return array{outcome:string,showtimeId:int,updatedAt:string} */
    private function update(int $id, string $token, DateTimeImmutable $startsAt): array
    {
        return (new ShowtimeUpdater($this->connection))->updateDraft(
            $id,
            $token,
            $startsAt,
            $startsAt->modify('-30 days'),
            $startsAt->modify('-30 minutes'),
            '2D',
            'vi',
            15
        );
    }

    /** BEGIN bị Laravel nối lại sang PDO khác: không DML, PDO mới đã đóng transaction, session vẫn lưu được. */
    private function assertBeginRejected(int $mark): void
    {
        $events = $this->pdo->events();
        $this->assertCount($mark + 1, $this->reconnected, 'Laravel nối lại đúng một lần trong BEGIN.');
        $this->assertFalse($this->reconnected[$mark]->inTransaction());
        $this->assertSame([self::SET_RC, 'BEGIN'], array_slice($events, -2), 'Không lệnh nào sau BEGIN lệch PDO.');
        $this->assertSame([], $this->dmlEvents($this->pdo));
        $this->assertSame([], $this->dmlEvents($this->reconnected[$mark]), 'Không DML trên PDO Laravel vừa nối lại.');
        $this->assertDisconnected();
        $this->assertWriteAfterFaultCommits();
    }

    private function assertWriteAfterFaultCommits(): void
    {
        // Ghi session thật trên cùng connection (như Laravel lưu session sau response), đọc lại bằng PDO độc lập.
        $sessionId = 'p6-st-tx-' . bin2hex(random_bytes(8));
        $this->connection->table('sessions')->insert(['id' => $sessionId, 'payload' => 'x', 'last_activity' => time()]);
        $statement = $this->fixturePdo->prepare('SELECT payload FROM sessions WHERE id = ?');
        $statement->execute([$sessionId]);
        $saved = $statement->fetchColumn();
        $this->fixturePdo->prepare('DELETE FROM sessions WHERE id = ?')->execute([$sessionId]);
        $this->assertSame('x', $saved, 'Session lưu được sau lỗi.');

        $title = 'Phim st ' . random_int(100, 999);
        $this->connection->table('movies')->where('id', $this->movieId)->update(['title' => $title]);
        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertFalse($this->connection->getPdo()->inTransaction());
        $statement = $this->fixturePdo->prepare('SELECT title FROM movies WHERE id = ?');
        $statement->execute([$this->movieId]);
        $this->assertSame($title, $statement->fetchColumn());
    }

    private function assertDisconnected(): void
    {
        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertNull($this->connection->getRawPdo(), 'Connection phải bị ngắt.');
        $this->assertFalse($this->pdo->inTransaction());
    }

    /** Các regex xuất hiện trong log theo đúng thứ tự (có thể xen câu khác ở giữa). */
    private function assertOrder(array $patterns): void
    {
        $events = $this->pdo->events();
        $position = -1;
        foreach ($patterns as $pattern) {
            $found = null;
            foreach ($events as $index => $event) {
                if ($index > $position && preg_match($pattern, $event) === 1) {
                    $found = $index;
                    break;
                }
            }
            $this->assertNotNull($found, "Thiếu hoặc sai thứ tự {$pattern}:\n" . implode("\n", $events));
            $position = $found;
        }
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

    /** @return array<string,mixed> */
    private function showtimeRow(int $id): array
    {
        $statement = $this->fixturePdo->prepare('SELECT room_id, status, starts_at, ends_at, occupied_until, sales_open_at, sales_close_at, format, language, cleanup_minutes, updated_at FROM showtimes WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array<string,int> giá snapshot theo mã ghế */
    private function snapshotPrices(int $id): array
    {
        $statement = $this->fixturePdo->prepare('SELECT seat_code_snapshot, price_vnd FROM showtime_seats WHERE showtime_id = ? ORDER BY seat_code_snapshot');
        $statement->execute([$id]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    private function inventoryCount(int $id): int
    {
        $statement = $this->fixturePdo->prepare('SELECT COUNT(*) FROM showtime_seats WHERE showtime_id = ?');
        $statement->execute([$id]);

        return (int) $statement->fetchColumn();
    }

    private function draftCount(): int
    {
        $statement = $this->fixturePdo->prepare('SELECT COUNT(*) FROM showtimes WHERE room_id = ?');
        $statement->execute([$this->roomId]);

        return (int) $statement->fetchColumn();
    }

    /**
     * Sự kiện ngoài danh sách được phép (đọc, đặt isolation, mốc transaction) trên PDO, cả `execute` lẫn `exec`.
     * Danh sách cho phép thay vì dò từ khóa ghi để không lọt DML có comment hoặc CTE ở đầu.
     *
     * @return list<string>
     */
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

    private function belongsToFixture(int $id): bool
    {
        $statement = $this->fixturePdo->prepare('SELECT COUNT(*) FROM showtimes WHERE id = ? AND room_id IN (?, ?)');
        $statement->execute([$id, $this->roomId, $this->otherRoomId]);

        return (int) $statement->fetchColumn() === 1;
    }

    private function showtimeExists(int $id): bool
    {
        $statement = $this->fixturePdo->prepare('SELECT COUNT(*) FROM showtimes WHERE id = ?');
        $statement->execute([$id]);
        return (int) $statement->fetchColumn() > 0;
    }

    /** @param array<string,mixed> $row */
    private function insert(string $table, array $row): int
    {
        $columns = array_keys($row);
        $this->fixturePdo->prepare(
            "INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')'
        )->execute(array_values($row));
        $id = (int) $this->fixturePdo->lastInsertId();
        $this->ids[$table][] = $id;

        return $id;
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private function usePdo(): void
    {
        $this->pdo = new FaultInjectingPdo(self::dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'));
        $this->connection = new UtcMySqlConnection($this->pdo, 'cinema_booking_test', '', ['driver' => 'mysql', 'name' => 'p6-showtime-test']);
        $this->connection->setReconnector(function (UtcMySqlConnection $connection): void {
            // PDO nối lại cũng ghi log để kiểm không có DML trên nó.
            $fresh = new FaultInjectingPdo(self::dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'));
            $this->reconnected[] = $fresh;
            $connection->setPdo($fresh);
        });
    }

    private function freshPdo(): void
    {
        $this->pdo = new FaultInjectingPdo(self::dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'));
        $this->connection->setPdo($this->pdo);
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
