<?php

declare(strict_types=1);

namespace App\Tests\Integration\Showtime;

use App\Tests\Support\TestDatabase as Database;
use App\Services\Pricing\IndeterminatePriceException;
use App\Services\PublishException;
use App\Services\ShowtimePublisher;
use App\Tests\Support\LaravelConnection;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Integration test ShowtimePublisher — MySQL THẬT. KHÔNG có nhánh SQLite:
 * publisher dùng `SET TRANSACTION ISOLATION LEVEL`, `FOR UPDATE`, `UTC_TIMESTAMP(6)`
 * và trigger fixture, những thứ SQLite không có. Không thêm nhánh driver chỉ
 * để spy — đó là lý do test này là integration thuần.
 *
 * @group integration
 *
 * Quy tắc cô lập (ràng buộc của batch này):
 * - Chỉ chạy trên `cinema_booking_test`; guard tên DB TRƯỚC mọi DML.
 * - Fixture publish/concurrency PHẢI COMMIT trên server trước lời gọi
 *   (publisher từ chối chạy trong transaction của caller), nên không thể
 *   dùng transaction bao ngoài + rollback ở tearDown như các test khác.
 *   Thay vào đó: mỗi test dựng fixture với tiền tố riêng, GHI LẠI id đã tạo
 *   vào `storage/logs/verify2/publisher_fixtures.json`, rồi xoá theo đúng id đó
 *   ở `tearDown()`. Không bao giờ xoá theo điều kiện mơ hồ.
 */
final class ShowtimePublisherTest extends TestCase
{
    private const TEST_DB = 'cinema_booking_test';
    private const TZ = 'Asia/Ho_Chi_Minh';

    /** Tiền tố fixture — đủ để nhận ra và đủ để lọc khi dọn dẹp. */
    private const PREFIX = 'pubtest-';

    private PDO $pdo;
    private ShowtimePublisher $publisher;

    /**
     * @var array<string,list<int>> id đã tạo, để xoá đúng phạm vi ở tearDown.
     *   `showtime_seats` dùng KHÓA CHÍNH (showtime_id, seat_id) chứ không có
     *   `id` ⇒ xoá riêng theo showtime_id.
     */
    private array $ids = [];

    protected function setUp(): void
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = self::TEST_DB;

        $this->pdo = new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string) $config['host'],
                (int) $config['port'],
                self::TEST_DB
            ),
            (string) $config['user'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );

        $actual = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame(self::TEST_DB, $actual, "Phải chạy trên " . self::TEST_DB . ", đang ở '{$actual}'");

        $this->publisher = new ShowtimePublisher(LaravelConnection::on($this->pdo));
        $this->ids = [];
    }

    protected function tearDown(): void
    {
        // Trigger fault phải bị gỡ TRƯỚC khi xoá dòng: trigger BEFORE INSERT
        // không ảnh hưởng DELETE, nhưng để lại trigger thì test sau sẽ bị bẩn.
        $this->pdo->exec('DROP TRIGGER IF EXISTS trg_pubtest_fail_nth_seat');
        $this->pdo->exec('DROP TRIGGER IF EXISTS trg_pubtest_fail_mark_open');
        $this->pdo->exec('DROP TRIGGER IF EXISTS trg_pubtest_neutralize_status');

        $this->dropIdsInOrder();
        $this->ids = [];
    }

    // ==============================================================
    // 1. Created — snapshot đầy đủ, đúng giá, inactive blocked/0
    // ==============================================================

    public function testCreatedSnapshotsEverySeatWithResolvedPriceAndBlocksInactive(): void
    {
        $fixture = $this->makeRoom([
            ['A', 1, 1, 1, true], ['A', 1, 2, 1, true],
            ['B', 2, 1, 2, true], ['B', 2, 2, 2, true],
            ['C', 3, 1, 2, false],
        ]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeVip'], '2D', 120000);

        $result = $this->publisher->publish($fixture['showtimeId']);

        $this->assertSame(ShowtimePublisher::CREATED, $result['outcome']);
        $this->assertSame($fixture['showtimeId'], $result['showtimeId']);
        $this->assertSame(5, $result['totalSeats'], 'totalSeats = TOÀN BỘ ghế trong phòng, kể cả inactive');

        $rows = $this->inventory($fixture['showtimeId']);
        $this->assertCount(5, $rows);

        $byCode = array_column($rows, null, 'code');

        // Ghế active: available + giá đúng theo loại ghế.
        $this->assertSame('available', $byCode['P1-1']['status']);
        $this->assertSame(75000, (int) $byCode['P1-1']['price_vnd']);
        $this->assertSame('available', $byCode['P1-2']['status']);
        $this->assertSame(75000, (int) $byCode['P1-2']['price_vnd']);
        $this->assertSame('available', $byCode['P2-1']['status']);
        $this->assertSame(120000, (int) $byCode['P2-1']['price_vnd'], 'VIP phải lấy giá riêng');

        // Ghế inactive: blocked + 0.
        $this->assertSame('blocked', $byCode['P3-1']['status']);
        $this->assertSame(0, (int) $byCode['P3-1']['price_vnd']);

        // Snapshot bắt buộc: row_index phải chụp, không NULL.
        foreach ($rows as $row) {
            $this->assertNotNull($row['row_index'], 'row_index_snapshot không được NULL');
            $this->assertGreaterThan(0, (int) $row['row_index']);
            $this->assertNotSame('', (string) $row['label']);
            $this->assertNotSame('', (string) $row['seat_type'], 'seat_type_snapshot phải có nhãn hiển thị');
        }

        // hold/booking/expires NULL theo CHECK của available+blocked.
        foreach ($rows as $row) {
            $this->assertNull($row['hold_id']);
            $this->assertNull($row['booking_id']);
            $this->assertNull($row['expires_at']);
        }

        $this->assertSame('open', $this->statusOf($fixture['showtimeId']));
    }

    public function testSeatTypeSnapshotUsesSeatTypeNameNotCode(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $this->publisher->publish($fixture['showtimeId']);

        $rows = $this->inventory($fixture['showtimeId']);
        // Fixture tự tạo seat_type với name = 'Ghế pubtest X' và code = 'pubst-*'.
        $this->assertSame('Ghế pubtest X', $rows[0]['seat_type']);
    }

    // ==============================================================
    // 2. Không ghế / toàn inactive / layout sai (kể cả ghế inactive)
    // ==============================================================

    public function testRoomWithoutAnySeatIsRejected(): void
    {
        $fixture = $this->makeRoom([], createShowtime: true);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertSame(PublishException::NO_SEATS, $e->reason());
        $this->assertEmpty($this->inventory($fixture['showtimeId']));
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
    }

    public function testRoomWithOnlyInactiveSeatsIsRejected(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, false], ['A', 1, 2, 1, false]]);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertSame(PublishException::NO_ACTIVE_SEAT, $e->reason());
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
    }

    public function testRowLabelMappedToTwoRowIndexesIsRejected(): void
    {
        // Cùng nhãn hàng 'A' nhưng hai row_index khác nhau.
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['A', 3, 1, 2, true]]);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertSame(PublishException::INVALID_ROW_MAPPING, $e->reason());
        $this->assertStringContainsString('A', $e->getMessage());
    }

    public function testOneRowIndexSharedByTwoLabelsIsRejected(): void
    {
        // Nhãn khác nhau nhưng cùng row_index (cột khác để không đụng UNIQUE key).
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['B', 1, 2, 2, true]]);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertSame(PublishException::INVALID_ROW_MAPPING, $e->reason());
    }

    public function testBrokenRowMappingOnInactiveSeatStillRejectsTheWholePublish(): void
    {
        // Lỗi nằm ở ghế INACTIVE: vẫn phải chặn, vì ghế blocked vẫn hiện trên
        // sơ đồ và làm hỏng chế độ sắp hàng của cả suất.
        $fixture = $this->makeRoom([
            ['A', 1, 1, 1, true],
            ['B', 5, 1, 2, false],
            ['B', 2, 2, 2, false],
        ]);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertSame(PublishException::INVALID_ROW_MAPPING, $e->reason());
        $this->assertStringContainsString('B', $e->getMessage());
    }

    // ==============================================================
    // 3. Giá không xác định — MISSING / TIE / BROKEN_RULE
    // ==============================================================

    public function testMissingPriceLeavesNoInventoryAndKeepsDraft(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        // KHÔNG tạo rule ⇒ MISSING.

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertInstanceOf(IndeterminatePriceException::class, $e);
        $this->assertSame(IndeterminatePriceException::MISSING, $e->reason(), 'reason gốc phải được giữ');
        $this->assertEmpty($this->inventory($fixture['showtimeId']));
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
    }

    public function testTiePriceLeavesNoInventoryAndKeepsDraft(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000, 5);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 90000, 5);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertInstanceOf(IndeterminatePriceException::class, $e);
        $this->assertSame(IndeterminatePriceException::TIE, $e->reason());
        $this->assertEmpty($this->inventory($fixture['showtimeId']));
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
    }

    public function testBrokenRuleLeavesNoInventoryAndKeepsDraft(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000, overrides: ['weekday_mask' => 255]);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertInstanceOf(IndeterminatePriceException::class, $e);
        $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
        $this->assertEmpty($this->inventory($fixture['showtimeId']));
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
    }

    public function testInactiveSeatTypeDoesNotNeedAPriceRule(): void
    {
        // Ghế active thuộc loại CÓ rule; ghế inactive thuộc loại KHÔNG có rule
        // ⇒ vẫn publish được, vì ghế inactive không cần giá.
        $fixture = $this->makeRoom([
            ['A', 1, 1, 1, true],
            ['B', 2, 1, 99, false],
        ]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $result = $this->publisher->publish($fixture['showtimeId']);

        $this->assertSame(ShowtimePublisher::CREATED, $result['outcome']);
        $rows = $this->inventory($fixture['showtimeId']);
        $this->assertSame('blocked', $rows[1]['status']);
        $this->assertSame(0, (int) $rows[1]['price_vnd']);
    }

    // ==============================================================
    // 4. Transaction của caller
    // ==============================================================

    public function testRefusesToRunInsideCallerTransactionAndLeavesItIntact(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        // Dữ liệu caller phải CÒN NGUYÊN sau khi publisher từ chối.
        $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone) VALUES (?, ?, ?, ?)'
        )->execute([self::PREFIX . 'caller-cinema', 'Caller', 'addr', self::TZ]);
        $callerCinemaId = (int) $this->pdo->lastInsertId();
        $this->ids['cinemas'][] = $callerCinemaId;

        $this->pdo->beginTransaction();
        try {
            $e = $this->assertPublishRejected($fixture['showtimeId']);
            $this->assertSame(PublishException::CALLER_TRANSACTION, $e->reason());

            $this->assertTrue(
                $this->pdo->inTransaction(),
                'Publisher KHÔNG được rollback/commit transaction của caller'
            );

            // Transaction của caller vẫn dùng được ⇒ chứng minh chưa bị đụng.
            $n = (int) $this->pdo->query('SELECT COUNT(*) FROM cinemas WHERE id = ' . $callerCinemaId)->fetchColumn();
            $this->assertSame(1, $n, 'Dữ liệu caller trong transaction phải còn nguyên');
            $this->pdo->commit();
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
        $this->assertEmpty($this->inventory($fixture['showtimeId']));
    }

    // ==============================================================
    // 5. Replay
    // ==============================================================

    public function testReplayOnOpenShowtimeWritesNothingAndReportsAlreadyOpen(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['A', 1, 2, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $this->publisher->publish($fixture['showtimeId']);
        $before = $this->inventory($fixture['showtimeId']);

        $result = $this->publisher->publish($fixture['showtimeId']);

        $this->assertSame(ShowtimePublisher::ALREADY_OPEN, $result['outcome']);
        $this->assertSame(2, $result['totalSeats']);
        $this->assertEquals($before, $this->inventory($fixture['showtimeId']), 'Replay không được ghi dòng nào');
    }

    public function testReplaySucceedsAfterEverySourceChanged(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);
        $this->publisher->publish($fixture['showtimeId']);

        $snapshotBefore = $this->inventory($fixture['showtimeId']);

        // Đổi TẤT CẢ nguồn mà lần publish đầu đã chốt:
        //  - phim bị archived
        //  - rạp + phòng bị inactive
        //  - suất đã bắt đầu (starts_at bị kéo về quá khứ)
        //  - giá bị đổi / rule bị tắt
        $this->executeWith('UPDATE movies SET status = ? WHERE id = ?', ['archived', $fixture['movieId']]);
        $this->executeWith('UPDATE cinemas SET is_active = 0 WHERE id = ?', [$fixture['cinemaId']]);
        $this->executeWith('UPDATE rooms SET is_active = 0 WHERE id = ?', [$fixture['roomId']]);
        // `sales_close_at` phải đi theo `starts_at` (CHECK
        // `ck_showtimes_sales_close_le_starts` ⇒ không đổi mốc bán một cách
        // lệch). Mục đích vẫn là "nguồn đã đổi": suất đã bắt đầu.
        $this->executeWith(
            "UPDATE showtimes SET starts_at = '2000-01-01 10:00:00.000000',
                    ends_at = '2000-01-01 12:00:00.000000',
                    occupied_until = '2000-01-01 12:30:00.000000',
                    sales_open_at = '1999-12-31 00:00:00.000000',
                    sales_close_at = '2000-01-01 09:00:00.000000'
             WHERE id = ?",
            [$fixture['showtimeId']]
        );
        $this->executeWith('UPDATE price_rules SET price_vnd = 999, is_active = 0 WHERE cinema_id = ?', [$fixture['cinemaId']]);
        // Layout đổi: xoá ghế vật lý sau khi đã có inventory (FK RESTRICT chặn,
        // nên đổi `is_active` thay thì đủ để chứng minh "layout đã đổi").
        $this->executeWith('UPDATE seats SET is_active = 0 WHERE room_id = ?', [$fixture['roomId']]);

        $result = $this->publisher->publish($fixture['showtimeId']);

        $this->assertSame(
            ShowtimePublisher::ALREADY_OPEN,
            $result['outcome'],
            'Replay KHÔNG được từ chối chỉ vì nguồn đã đổi'
        );
        $this->assertEquals(
            $snapshotBefore,
            $this->inventory($fixture['showtimeId']),
            'Snapshot/giá/trạng thái phải giữ nguyên qua replay'
        );
    }

    public function testReplayKeepsHeldAndSoldSeatsUntouched(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['A', 1, 2, 1, true], ['A', 1, 3, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);
        $this->publisher->publish($fixture['showtimeId']);

        $seatId = (int) $this->pdo->query(
            'SELECT seat_id FROM showtime_seats WHERE showtime_id = ' . $fixture['showtimeId'] . ' ORDER BY seat_id ASC LIMIT 1'
        )->fetchColumn();

        $holdId = $this->makeSeatHold($fixture['showtimeId']);
        $this->executeWith(
            "UPDATE showtime_seats SET status = 'held', hold_id = ?, expires_at = ?
             WHERE showtime_id = ? AND seat_id = ?",
            [$holdId, '2099-01-01 00:00:00.000000', $fixture['showtimeId'], $seatId]
        );

        $bookingId = $this->makeBooking($fixture['showtimeId']);
        $secondSeat = (int) $this->pdo->query(
            'SELECT seat_id FROM showtime_seats WHERE showtime_id = ' . $fixture['showtimeId']
            . ' ORDER BY seat_id ASC LIMIT 1 OFFSET 1'
        )->fetchColumn();
        // `sold` đúng nghĩa schema: booking_id NOT NULL, expires_at NULL.
        $this->executeWith(
            "UPDATE showtime_seats SET status = 'sold', booking_id = ?
             WHERE showtime_id = ? AND seat_id = ?",
            [$bookingId, $fixture['showtimeId'], $secondSeat]
        );

        $before = $this->inventory($fixture['showtimeId']);

        $result = $this->publisher->publish($fixture['showtimeId']);

        $this->assertSame(ShowtimePublisher::ALREADY_OPEN, $result['outcome']);
        $this->assertSame(3, $result['totalSeats']);
        $this->assertEquals(
            $before,
            $this->inventory($fixture['showtimeId']),
            'Replay sau held/sold phải giữ nguyên mọi dòng'
        );

        $statuses = array_column($this->inventory($fixture['showtimeId']), 'status');
        $this->assertSame('held', $statuses[0], 'Tên trạng thái đọc từ CHECK thật, không phải "sold" mặc định');
        $this->assertSame('sold', $statuses[1]);
    }

    // ==============================================================
    // 6. State / inventory bất nhất
    // ==============================================================

    public function testDraftWithInventoryIsRejected(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->seedOneInventoryRow($fixture);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertSame(PublishException::INCONSISTENT_STATE, $e->reason());
        $this->assertSame(1, (int) $e->context()['inventory']);
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
    }

    public function testOpenWithoutInventoryIsRejected(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->pdo->exec('UPDATE showtimes SET status = ' . "'open'" . ' WHERE id = ' . $fixture['showtimeId']);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertSame(PublishException::INCONSISTENT_STATE, $e->reason());
        $this->assertSame('open', $this->statusOf($fixture['showtimeId']));
    }

    /** @dataProvider deadStatusProvider */
    public function testClosedOrCancelledShowtimeIsRejected(string $status): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->pdo->exec("UPDATE showtimes SET status = '{$status}' WHERE id = " . $fixture['showtimeId']);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertSame(PublishException::INCONSISTENT_STATE, $e->reason());
        $this->assertSame($status, $this->statusOf($fixture['showtimeId']));
        $this->assertEmpty($this->inventory($fixture['showtimeId']));
    }

    /** @return array<string,array{0:string}> */
    public static function deadStatusProvider(): array
    {
        return ['closed' => ['closed'], 'cancelled' => ['cancelled'], 'completed' => ['completed']];
    }

    public function testUnknownShowtimeIsRejectedWithoutOpeningTransaction(): void
    {
        $this->assertFalse($this->pdo->inTransaction());

        $e = $this->assertPublishRejected(999999999);
        $this->assertSame(PublishException::NOT_FOUND, $e->reason());
        $this->assertFalse($this->pdo->inTransaction(), 'NOT_FOUND phải xử lý TRƯỚC SET TRANSACTION');
    }

    // ==============================================================
    // 7. Validate lịch + nguồn + boundary overlap
    // ==============================================================

    public function testSourceMustBePublishedActiveAndInTheFuture(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $this->executeWith('UPDATE movies SET status = ? WHERE id = ?', ['archived', $fixture['movieId']]);
        $this->assertSame(
            PublishException::MOVIE_NOT_PUBLISHED,
            $this->assertPublishRejected($fixture['showtimeId'])->reason()
        );

        $this->executeWith('UPDATE movies SET status = ? WHERE id = ?', ['published', $fixture['movieId']]);
        $this->executeWith('UPDATE cinemas SET is_active = 0 WHERE id = ?', [$fixture['cinemaId']]);
        $this->assertSame(
            PublishException::CINEMA_INACTIVE,
            $this->assertPublishRejected($fixture['showtimeId'])->reason()
        );

        $this->executeWith('UPDATE cinemas SET is_active = 1 WHERE id = ?', [$fixture['cinemaId']]);
        $this->executeWith('UPDATE rooms SET is_active = 0 WHERE id = ?', [$fixture['roomId']]);
        $this->assertSame(
            PublishException::ROOM_INACTIVE,
            $this->assertPublishRejected($fixture['showtimeId'])->reason()
        );

        $this->executeWith('UPDATE rooms SET is_active = 1 WHERE id = ?', [$fixture['roomId']]);
        $this->executeWith(
            "UPDATE showtimes SET starts_at = '2000-01-01 10:00:00.000000',
                    ends_at = '2000-01-01 12:00:00.000000',
                    occupied_until = '2000-01-01 12:30:00.000000',
                    sales_open_at = '1999-12-31 00:00:00.000000',
                    sales_close_at = '2000-01-01 00:00:00.000000'
             WHERE id = ?",
            [$fixture['showtimeId']]
        );
        $this->assertSame(
            PublishException::STARTS_IN_PAST,
            $this->assertPublishRejected($fixture['showtimeId'])->reason()
        );

        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
        $this->assertEmpty($this->inventory($fixture['showtimeId']));
    }

    /** @dataProvider invalidWindowProvider */
    public function testInvalidTimeWindowIsRejected(string $sql, string $needle): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->executeWith($sql, [$fixture['showtimeId']]);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertSame(PublishException::INVALID_TIME_WINDOW, $e->reason());
        $this->assertStringContainsString($needle, $e->getMessage());
        $this->assertEmpty($this->inventory($fixture['showtimeId']));
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function invalidWindowProvider(): array
    {
        return [
            'sales thiếu' => [
                'UPDATE showtimes SET sales_open_at = NULL WHERE id = ?',
                'sales_open_at',
            ],
            'sales_close NULL' => [
                'UPDATE showtimes SET sales_close_at = NULL WHERE id = ?',
                'sales_close_at',
            ],
        ];
    }

    public function testOverlappingShowtimeInSameRoomIsRejected(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        // Suất hàng xóm CÙNG chiếm phòng (mọi status trừ `cancelled`) ⇒ phải chặn.
        $this->makeNeighbourShowtime($fixture, 'closed', -30, 60);

        $e = $this->assertPublishRejected($fixture['showtimeId']);
        $this->assertSame(PublishException::ROOM_BUSY, $e->reason());
        $this->assertSame($fixture['roomId'], $e->context()['room_id']);
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
    }

    public function testCancelledNeighbourDoesNotBlock(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $this->makeNeighbourShowtime($fixture, 'cancelled', -30, 60);

        $this->assertSame(ShowtimePublisher::CREATED, $this->publisher->publish($fixture['showtimeId'])['outcome']);
    }

    public function testAdjacentOccupiedIntervalsAreAllowed(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        // Suất hàng xóm bắt đầu ĐÚNG lúc occupied_until của suất này ⇒ tiếp giáp,
        // không trùng (khoảng chiếm nửa mở).
        $this->makeNeighbourShowtime($fixture, 'closed', 0, 60);

        $this->assertSame(
            ShowtimePublisher::CREATED,
            $this->publisher->publish($fixture['showtimeId'])['outcome'],
            'Hai khoảng tiếp giáp phải được phép'
        );
    }

    public function testOneMicrosecondOverlapIsRejected(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        // Lấn vào đúng 1 microsecond ⇒ trùng.
        $this->makeNeighbourShowtime($fixture, 'closed', 0, 60, overlapMicros: 1);

        $this->assertSame(PublishException::ROOM_BUSY, $this->assertPublishRejected($fixture['showtimeId'])->reason());
    }

    public function testAnotherRoomDoesNotBlock(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $otherRoomId = $this->makeRoomNoShowtime();
        $this->makeNeighbourShowtime($fixture, 'closed', 0, 60, roomId: $otherRoomId);

        $this->assertSame(ShowtimePublisher::CREATED, $this->publisher->publish($fixture['showtimeId'])['outcome']);
    }

    // ==============================================================
    // 8. Rollback SAU khi insert ghế đã thành công
    // ==============================================================

    /**
     * Fault xác định bằng TRIGGER fixture, tạo NGOÀI transaction của publisher.
     *
     * Trigger chỉ SIGNAL khi nó THẤY dòng ghế trước đó đã tồn tại trong
     * transaction ⇒ chứng minh insert đã thực sự chạy và chạy TỪNG DÒNG, chứ
     * không phải "trigger được gọi N lần". Phân biệt rõ với trường hợp chưa
     * thấy dòng nào (trigger im lặng, publish thành công).
     *
     * KHÔNG thêm hook vào production code, KHÔNG dùng race xoá ghế/tắt rule.
     */
    public function testFaultAfterSuccessfulSeatInsertsRollsBackEverythingAndKeepsDraft(): void
    {
        $fixture = $this->makeRoom([
            ['A', 1, 1, 1, true],
            ['B', 2, 1, 1, true],
            ['C', 3, 1, 1, true],
            ['D', 4, 1, 1, true],
        ]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        // Thứ tự insert là seat_id tăng dần ⇒ dòng thứ 3 là ghế thứ 3.
        $thirdSeatId = $this->seatIdAt($fixture['roomId'], 3);
        $secondSeatId = $this->seatIdAt($fixture['roomId'], 2);

        // Trigger đếm bằng chính dữ liệu: chỉ nổ khi đã có ≥2 dòng của suất này
        // trong transaction. Như vậy "đã thấy dòng trước" và "chưa thấy" là hai
        // nhánh khác nhau, đo được bằng dữ liệu chứ không bằng đếm lần gọi.
        $this->installFaultTrigger($fixture['showtimeId'], $thirdSeatId, $secondSeatId);

        // Lỗi trigger là PDOException ⇒ KHÔNG dùng helper `assertPublishRejected`
        // (helper chỉ nhận lý do nghiệp vụ). Gọi thẳng để lỗi storage nổi
        // lên nguyên vẹn, đúng như hợp đồng "không blanket-wrap".
        try {
            $this->publisher->publish($fixture['showtimeId']);
            $this->fail('Trigger phải làm publish nổ lỗi.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('pubtest-after-insert', $e->getMessage());
        }

        $this->assertSame(
            0,
            count($this->inventory($fixture['showtimeId'])),
            'Toàn bộ inventory phải rollback, kể cả dòng đã insert thành công trước đó'
        );
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']), 'status phải về draft');
        $this->assertFalse($this->pdo->inTransaction(), 'Transaction phải đã đóng sau rollback');
    }

    /**
     * Phủ trường hợp ĐỐI XỨNG: cùng trigger, nhưng phòng chỉ có 2 ghế nên
     * trigger không bao giờ thấy đủ dòng trước ⇒ không nổ ⇒ publish thành công.
     * Đây là bằng chứng "chưa thấy dòng trước" khác với "đã thấy", nên test
     * trên không thể pass chỉ vì trigger luôn nổ.
     */
    public function testFaultTriggerStaysSilentWhenThePredecessorRowIsAbsent(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['B', 2, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $secondSeatId = $this->seatIdAt($fixture['roomId'], 2);
        $this->installFaultTrigger($fixture['showtimeId'], $secondSeatId, $secondSeatId);

        $result = $this->publisher->publish($fixture['showtimeId']);

        $this->assertSame(ShowtimePublisher::CREATED, $result['outcome']);
        $this->assertCount(2, $this->inventory($fixture['showtimeId']));
    }

    // ==============================================================
    // 8b. Rollback SAU khi statement INSERT đã HOÀN TẤT
    // ==============================================================

    /**
     * Bổ sung bằng chứng cho đúng lỗ hổng của test trigger INSERT.
     *
     * GIỚI HẠN CỦA TEST TRÊN (`testFaultAfterSuccessfulSeatInsertsRollsBackEverythingAndKeepsDraft`):
     * trigger BEFORE INSERT nổ **giữa** multi-row INSERT. Lúc đó statement
     * INSERT chưa xong ⇒ MySQL tự hủy câu đó, và chưa có bằng chứng rằng
     * *statement đã hoàn tất* rồi mới bị lỗi. Nói cách khác, test trên
     * chứng minh "rollback ghi đè được phần đã insert", nhưng CHƯA chứng
     * minh "publisher rollback được cả khi statement ghi đã xong 100%".
     *
     * Test này đóng đúng lỗ hổng đó: fault nằm ở bước **SAU** khi
     * `insertInventory()` đã trả về — tức là statement INSERT đã hoàn tất
     * thành công, mọi dòng ghế đã nằm trong transaction. Điểm nổ là
     * `UPDATE showtimes` (chuyển `draft` → `open`), nên nó chứng minh được
     * **rollback toàn transaction** của publisher, không chỉ rollback của
     * một statement.
     *
     * Vì sao dùng BEFORE UPDATE trigger trên `showtimes`:
     * - Nó nằm ĐÚNG SAU statement INSERT (multi-row INSERT đã xong).
     * - Nó đứng đúng chỗ publisher chuyển `draft` → `open`, tức là cũng
     *   kiểm tra luôn rằng `markOpen()` chỉ chạy khi inventory đã đủ.
     *
     * Trigger **tự kiểm tra** điều kiện: chỉ SIGNAL khi inventory của suất
     * này ĐÃ ĐỦ số dòng dự kiến. Nếu không thấy inventory đúng điều kiện
     * thì trigger **im lặng** (không nổ) ⇒ publish sẽ thành công ⇒ test
     * này KHÔNG THỂ pass chỉ vì trigger luôn nổ. Đó là phép đối xứng với
     * test trigger INSERT ở trên.
     */
    public function testFaultAfterCompletedSnapshotInsertRollsBackWholeTransaction(): void
    {
        $fixture = $this->makeRoom([
            ['A', 1, 1, 1, true],
            ['B', 2, 1, 1, true],
            ['C', 3, 1, 1, true],
        ]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $expectedRows = 3;
        $this->installMarkOpenFaultTrigger($fixture['showtimeId'], $expectedRows);

        // Lỗi trigger là PDOException ⇒ KHÔNG dùng helper `assertPublishRejected`
        // (helper chỉ nhận lý do nghiệp vụ). Gọi thẳng để lỗi storage nổi
        // lên nguyên vẹn, đúng như hợp đồng "không blanket-wrap".
        try {
            $this->publisher->publish($fixture['showtimeId']);
            $this->fail('Trigger phải làm publish nổ lỗi.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('pubtest-after-snapshot', $e->getMessage());
        }

        // Đọc bằng connection ĐỘC LẬP: dữ liệu đã rollback phải không còn.
        $this->assertSame(
            0,
            count($this->inventory($fixture['showtimeId'])),
            'Snapshot INSERT đã hoàn tất thành công ⇒ rollback phải xoá HẾT inventory'
        );
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']), 'status phải về draft');
        $this->assertFalse($this->pdo->inTransaction(), 'Transaction phải đã đóng sau rollback');
    }

    /**
     * Phủ trường hợp ĐỐI XỨNG cho trigger ở trên: cùng trigger, nhưng suất
     * được publish với inventory KHÔNG đủ điều kiện ⇒ trigger im lặng ⇒
     * publish thành công.
     *
     * Cách tạo "inventory không đủ điều kiện" mà không sửa production code:
     * cài trigger với số dòng dự kiến **lớn hơn** số ghế thật. Trigger kiểm
     * "inventory >= số dòng dự kiến" ⇒ không bao giờ thành đúng ⇒ im lặng.
     *
     * Chứng minh: test rollback ở trên không thể pass chỉ vì trigger luôn nổ.
     */
    public function testMarkOpenFaultTriggerStaysSilentWhenInventoryIsShortOfExpected(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['B', 2, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        // Đòi 99 dòng trong khi phòng chỉ có 2 ghế ⇒ điều kiện không bao giờ
        // đúng ⇒ trigger im lặng.
        $this->installMarkOpenFaultTrigger($fixture['showtimeId'], 99);

        $result = $this->publisher->publish($fixture['showtimeId']);

        $this->assertSame(ShowtimePublisher::CREATED, $result['outcome']);
        $this->assertCount(2, $this->inventory($fixture['showtimeId']));
        $this->assertSame('open', $this->statusOf($fixture['showtimeId']));
    }

    // ==============================================================
    // 9. Concurrency — 2 process / 2 connection độc lập
    // ==============================================================

    public function testConcurrentPublishOfSameShowtimeYieldsOneCreatedAndOneAlreadyOpen(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['A', 1, 2, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        // HAI worker publish CÙNG một suất: mỗi worker một connection riêng, cùng
        // chờ một barrier ⇒ cả hai cùng tranh giành khóa phòng.
        $outcomes = $this->runWorkers($fixture['showtimeId'], $fixture['showtimeId']);

        $this->assertCount(2, $outcomes);
        $this->assertSame(
            1,
            count(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === ShowtimePublisher::CREATED)),
            'Phải có đúng 1 created: ' . json_encode($outcomes)
        );
        $this->assertSame(
            1,
            count(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === ShowtimePublisher::ALREADY_OPEN)),
            'Phải có đúng 1 already_open: ' . json_encode($outcomes)
        );

        $this->assertCount(2, $this->inventory($fixture['showtimeId']), 'Không được chèn trùng ghế');
        $this->assertSame('open', $this->statusOf($fixture['showtimeId']));
    }
    public function testTwoOverlappingDraftsInSameRoomBothReportRoomBusy(): void
    {
        $fixtureA = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixtureA['cinemaId'], $fixtureA['seatTypeStandard'], '2D', 75000);

        // Hai draft trùng phòng + trùng lịch: TÁI DÙNG phòng của A (thêm ghế
        // mới sẽ đụng UNIQUE `(room_id, code)` / `(room_id, row_index,
        // col_index)` của phòng đó), chỉ cần thêm một suất draft nữa.
        $showtimeB = $this->makeDraftShowtime(
            $fixtureA['movieId'],
            $fixtureA['roomId'],
            24,
            bin2hex(random_bytes(4))
        );

        $outcomes = $this->runWorkers($fixtureA['showtimeId'], $showtimeB);

        $this->assertCount(2, $outcomes);
        foreach ($outcomes as $outcome) {
            $this->assertSame(
                PublishException::ROOM_BUSY,
                $outcome['reason'],
                'Hai draft trùng phòng/lịch đều phải room_busy: ' . json_encode($outcomes)
            );
        }

        $this->assertSame('draft', $this->statusOf($fixtureA['showtimeId']));
        $this->assertSame('draft', $this->statusOf($showtimeB));
    }

    public function testTwoDraftsInSameRoomWithoutOverlapBothCreate(): void
    {
        $fixtureA = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixtureA['cinemaId'], $fixtureA['seatTypeStandard'], '2D', 75000);

        // Suất B lùi hẳn về sau ⇒ không trùng. Cùng phòng ⇒ dùng chung ghế.
        $showtimeB = $this->makeDraftShowtime(
            $fixtureA['movieId'],
            $fixtureA['roomId'],
            8,
            bin2hex(random_bytes(4))
        );

        $outcomes = $this->runWorkers($fixtureA['showtimeId'], $showtimeB);

        foreach ($outcomes as $outcome) {
            $this->assertSame(
                ShowtimePublisher::CREATED,
                $outcome['outcome'],
                'Hai suất không trùng lịch phải cùng created: ' . json_encode($outcomes)
            );
        }
    }

    public function testTwoAdjacentOccupiedIntervalsBothCreate(): void
    {
        $fixtureA = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->rule($fixtureA['cinemaId'], $fixtureA['seatTypeStandard'], '2D', 75000);

        // Suất B bắt đầu đúng `occupied_until` của A ⇒ tiếp giáp. Cùng phòng.
        $showtimeB = $this->makeDraftShowtime(
            $fixtureA['movieId'],
            $fixtureA['roomId'],
            3,
            bin2hex(random_bytes(4))
        );

        $outcomes = $this->runWorkers($fixtureA['showtimeId'], $showtimeB);

        foreach ($outcomes as $outcome) {
            $this->assertSame(
                ShowtimePublisher::CREATED,
                $outcome['outcome'],
                'Hai khoảng tiếp giáp phải cùng created: ' . json_encode($outcomes)
            );
        }
    }

    // ==============================================================
    // Fixture trigger
    // ==============================================================

    /**
     * Trigger BEFORE INSERT trên `showtime_seats`: nếu đã có dòng ghế
     * `$predecessorSeatId` của CÙNG suất trong transaction hiện tại thì SIGNAL.
     *
     * Câu SQL đếm trong trigger là **plain consistent read** trên chính
     * transaction đang ghi ⇒ nhìn thấy chính các dòng mà transaction này vừa
     * insert, đó là điều làm điều kiện "đã thấy dòng trước" có ý nghĩa.
     *
     * Tạo bằng `PDO::exec` (1 statement) vì `DELIMITER` là lệnh của client
     * mysql chứ không phải của server.
     */
    private function installFaultTrigger(int $showtimeId, int $failAtSeatId, int $predecessorSeatId): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS trg_pubtest_fail_nth_seat');

        $this->pdo->exec(
            "CREATE TRIGGER trg_pubtest_fail_nth_seat BEFORE INSERT ON showtime_seats FOR EACH ROW
             BEGIN
                 DECLARE v_seen INT DEFAULT 0;
                 IF NEW.showtime_id = {$showtimeId} AND NEW.seat_id = {$failAtSeatId} THEN
                     SELECT COUNT(*) INTO v_seen FROM showtime_seats
                      WHERE showtime_id = {$showtimeId} AND seat_id = {$predecessorSeatId};
                     IF v_seen > 0 THEN
                         SIGNAL SQLSTATE '45000'
                             SET MESSAGE_TEXT = 'pubtest-after-insert: dòng ghế trước đã có trong transaction';
                     END IF;
                 END IF;
             END"
        );
    }

    /**
     * Trigger BEFORE UPDATE trên `showtimes`: nổ **SAU** khi statement INSERT
     * snapshot đã hoàn tất.
     *
     * Chỉ nổ khi inventory của suất này đã ĐỦ `$expectedRows` dòng — tức là
     * trigger tự kiểm tra điều kiện "multi-row INSERT đã xong". Nếu chưa đủ
     * thì im lặng, nên test không thể pass chỉ vì trigger luôn nổ.
     *
     * Câu đếm trong trigger là plain consistent read trên chính transaction
     * đang ghi ⇒ nhìn thấy đúng các dòng transaction này vừa insert.
     *
     * Tạo bằng `PDO::exec` (1 statement) vì `DELIMITER` là lệnh của client
     * mysql chứ không phải của server.
     */
    private function installMarkOpenFaultTrigger(int $showtimeId, int $expectedRows): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS trg_pubtest_fail_mark_open');

        $this->pdo->exec(
            "CREATE TRIGGER trg_pubtest_fail_mark_open BEFORE UPDATE ON showtimes FOR EACH ROW
             BEGIN
                 DECLARE v_seen INT DEFAULT 0;
                 IF NEW.id = {$showtimeId} AND NEW.status = 'open' THEN
                     SELECT COUNT(*) INTO v_seen FROM showtime_seats
                      WHERE showtime_id = {$showtimeId};
                     IF v_seen >= {$expectedRows} THEN
                         SIGNAL SQLSTATE '45000'
                             SET MESSAGE_TEXT = 'pubtest-after-snapshot: snapshot INSERT đã hoàn tất, chuyển open bị lỗi';
                     END IF;
                 END IF;
             END"
        );
    }

    // ==============================================================
    // 9b. `markOpen()` không ảnh hưởng dòng nào ⇒ phải hủy, không commit
    // ==============================================================

    /**
     * `markOpen()` trả số dòng bị ảnh hưởng. Nếu nó là 0 (dòng không còn ở
     * `draft`), publisher phải HỦY cả lần công bố — chứ không commit rồi báo
     * `created` trong khi suất vẫn `draft` nhưng đã có inventory. Lần publish
     * sau sẽ rơi vào nhánh `draft` + inventory > 0 và bị từ chối vĩnh viễn.
     *
     * Cách tạo "affected rows = 0" mà không sửa production code: trigger
     * BEFORE UPDATE giữ nguyên `status` cũ ⇒ câu `UPDATE ... WHERE status =
     * 'draft'` không khớp dòng nào ⇒ affected rows = 0.
     */
    public function testMarkOpenAffectingNoRowAbortsInsteadOfCommittingInventory(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['B', 2, 1, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $this->installNeutralizeStatusUpdateTrigger($fixture['showtimeId']);

        $e = $this->assertPublishRejected($fixture['showtimeId']);

        $this->assertSame(PublishException::INCONSISTENT_STATE, $e->reason());
        $this->assertSame(
            0,
            count($this->inventory($fixture['showtimeId'])),
            'Inventory phải bị rollback: không được commit khi status không chuyển được sang open'
        );
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
        $this->assertFalse($this->pdo->inTransaction(), 'Transaction phải đã đóng sau rollback');
    }

    // ==============================================================
    // 10. Commit mất xác nhận ⇒ trạng thái cuối KHÔNG xác định
    // ==============================================================
    /**
     * Commit THẬT thành công ở server, rồi client mất xác nhận.
     *
     * ĐÂY LÀ MÔ PHỎNG LỖI XÁC NHẬN Ở TẦNG CLIENT (ví dụ TCP đứt sau khi
     * server đã ghi WAL). KHÔNG phải tuyên bố đã gây mất mạng thật, và KHÔNG
     * phải lỗi commit của server — server đã nhận và commit thành công.
     *
     * Vì sao cần test: nếu publisher báo lỗi thường, caller sẽ hiểu là
     * "chắc chắn chưa publish" và publish lại. Nhưng ở đây dữ liệu ĐÃ được
     * publish ⇒ publish lại phải trả `already_open` chứ không được ghi thêm
     * snapshot. Đó chính là hợp đồng idempotency.
     *
     * Seam: `Database` cho phép inject PDO ⇒ test dùng PDO con ghi đè
     * `commit()`. KHÔNG thêm hook nào vào production code.
     */
    public function testCommitThatLosesAcknowledgementIsReportedAsUnknownAndDataIsActuallyPublished(): void
    {
        $fixture = $this->makeRoom([
            ['A', 1, 1, 1, true],
            ['B', 2, 1, 1, true],
            ['C', 3, 1, 1, true],
        ]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = self::TEST_DB;

        $ackPdo = new CommitSucceedsThenLosesAckPdo(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string) $config['host'],
                (int) $config['port'],
                self::TEST_DB
            ),
            (string) $config['user'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );

        $ackPublisher = new ShowtimePublisher(LaravelConnection::on($ackPdo));

        try {
            $ackPublisher->publish($fixture['showtimeId']);
            $this->fail('Commit mất xác nhận phải làm publish nổ lỗi.');
        } catch (PublishException $e) {
            $this->assertSame(
                PublishException::COMMIT_OUTCOME_UNKNOWN,
                $e->reason(),
                'Commit chưa rõ kết quả phải báo COMMIT_OUTCOME_UNKNOWN, KHÔNG phải lỗi "chắc chắn chưa publish"'
            );
        }

        // Bằng chứng lỗi nằm ở tầng xác nhận, không phải server từ chối commit.
        $this->assertTrue($ackPdo->realCommitSucceeded, 'Commit thật phải đã thành công ở server');
        $this->assertSame(1, $ackPdo->commitAttempts, 'Publisher KHÔNG được retry commit');

        // Connection ĐỘC LẬP thấy dữ liệu ĐÃ publish.
        $this->assertSame('open', $this->statusOf($fixture['showtimeId']));
        $this->assertCount(3, $this->inventory($fixture['showtimeId']));

        // Publish lại bằng connection DÙNG ĐƯỢC ⇒ `already_open`, KHÔNG ghi lại snapshot.
        $before = $this->inventory($fixture['showtimeId']);

        $result = $this->publisher->publish($fixture['showtimeId']);

        $this->assertSame(ShowtimePublisher::ALREADY_OPEN, $result['outcome']);
        $this->assertSame(3, $result['totalSeats']);
        $this->assertEquals($before, $this->inventory($fixture['showtimeId']), 'Replay KHÔNG được ghi lại snapshot');
        $this->assertSame('open', $this->statusOf($fixture['showtimeId']));
    }

    /**
     * Trigger BEFORE UPDATE trên `showtimes` giữ nguyên `status` cũ ⇒ câu
     * `UPDATE ... WHERE status = 'draft'` không khớp dòng nào ⇒ affected rows
     * = 0, mà KHÔNG ném lỗi.
     *
     * Dùng để chứng minh publisher kiểm tra affected-row của `markOpen()`.
     *
     * Phải trả lại CẢ `status` LẪN `updated_at` về giá trị cũ: `markOpen()`
     * luôn ghi `updated_at = UTC_TIMESTAMP(6)`, nên nếu chỉ giữ `status` thì
     * dòng vẫn BỊ THAY ĐỔI và MySQL vẫn tính là 1 dòng bị ảnh hưởng.
     */
    private function installNeutralizeStatusUpdateTrigger(int $showtimeId): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS trg_pubtest_neutralize_status');

        $this->pdo->exec(
            "CREATE TRIGGER trg_pubtest_neutralize_status BEFORE UPDATE ON showtimes FOR EACH ROW
             BEGIN
                 IF NEW.id = {$showtimeId} AND NEW.status = 'open' THEN
                     SET NEW.status = OLD.status;
                     SET NEW.updated_at = OLD.updated_at;
                 END IF;
             END"
        );
    }

    // ==============================================================
    // Worker harness (concurrency)
    // ==============================================================

    /**
     * Chạy N worker độc lập, mỗi worker một connection riêng, cùng chờ một
     * barrier có điều kiện mở rõ ràng.
     *
     * @param int ...$showtimeIds Mỗi worker nhận một suất.
     * @return list<array<string,mixed>> Kết quả từng worker.
     */
    private function runWorkers(int ...$showtimeIds): array
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            (string) $config['host'],
            (int) $config['port'],
            self::TEST_DB
        );

        $script = dirname(__DIR__, 2) . '/Support/showtime_publish_worker.php';
        $tmpDir = sys_get_temp_dir() . '/pubtest-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);

        $barrierFile = $tmpDir . '/barrier';
        $password = (string) $config['password'];
        $procs = [];
        $resultFiles = [];

        try {
            foreach ($showtimeIds as $i => $showtimeId) {
                $readyFile = $tmpDir . '/ready_' . $i;
                $resultFile = $tmpDir . '/result_' . $i . '.json';
                $resultFiles[] = $resultFile;

                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, $script, $dsn, (string) $config['user'], (string) $showtimeId, $barrierFile, $readyFile, $resultFile],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    null,
                    [
                        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                        'HOME' => getenv('HOME') ?: '/tmp',
                        'CINEMA_DB_PASSWORD' => $password,
                    ]
                );
                $this->assertIsResource($proc, 'Không fork được worker #' . $i);
                $procs[] = ['proc' => $proc, 'pipes' => $pipes, 'ready' => $readyFile];
            }

            // Điều kiện mở barrier: MỌI worker phải báo sẵn sàng. Không dùng
            // sleep để suy đoán thứ tự.
            $deadline = microtime(true) + 30.0;
            while (true) {
                $allReady = true;
                foreach ($procs as $entry) {
                    if (!file_exists($entry['ready'])) {
                        $allReady = false;
                        break;
                    }
                }
                if ($allReady) {
                    break;
                }
                if (microtime(true) > $deadline) {
                    $this->fail('Barrier timeout: không phải worker nào báo sẵn sàng.');
                }
                usleep(2000);
            }

            file_put_contents($barrierFile, 'go');

            $exitCodes = [];
            $deadline = microtime(true) + 60.0;
            foreach ($procs as $index => $entry) {
                while (true) {
                    $status = proc_get_status($entry['proc']);
                    if (!$status['running']) {
                        $exitCodes[$index] = $status['exitcode'];
                        break;
                    }
                    if (microtime(true) > $deadline) {
                        proc_terminate($entry['proc']);
                        $this->fail('Worker timeout');
                    }
                    usleep(2000);
                }

                foreach ($entry['pipes'] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_close($entry['proc']);
            }

            $outcomes = [];
            foreach ($resultFiles as $index => $resultFile) {
                $raw = is_file($resultFile) ? file_get_contents($resultFile) : '';
                $decoded = json_decode((string) $raw, true);

                $this->assertIsArray(
                    $decoded,
                    "Worker #{$index} không ghi kết quả JSON. exit=" . var_export($exitCodes[$index] ?? null, true)
                    . ' raw=' . var_export($raw, true)
                );

                $decoded['exit_code'] = $exitCodes[$index] ?? null;
                $outcomes[] = $decoded;
            }

            return $outcomes;
        } finally {
            foreach ($tmpDir !== '' ? glob($tmpDir . '/*') ?: [] : [] as $file) {
                @unlink($file);
            }
            @rmdir($tmpDir);
        }
    }

    // ==============================================================
    // Fixture
    // ==============================================================

    /**
     * Dựng rạp + phòng + 2 loại ghế + ghế + suất draft.
     *
     * Mọi dòng đều COMMIT (không transaction bao ngoài) — bắt buộc vì
     * publisher từ chối chạy trong transaction của caller, và vì vậy fixture
     * không thể rollback bằng transaction.
     *
     * @param list<array{0:string,1:int,2:int,3:int,4:bool}> $seats
     *        `[row_label, row_index, col_index, typeOffset, is_active]`.
     *        `typeOffset`: 1 = loại thường, 2 = loại VIP, số khác = loại riêng
     *        đã tắt (dùng cho ghế inactive).
     * @return array<string,int>
     */
    private function makeRoom(
        array $seats,
        bool $createShowtime = true,
        int $startOffsetHours = 24
    ): array {
        $tag = bin2hex(random_bytes(4));

        $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute([self::PREFIX . 'c-' . $tag, 'Publisher Test', 'addr', self::TZ]);
        $cinemaId = (int) $this->pdo->lastInsertId();
        $this->ids['cinemas'][] = $cinemaId;

        $this->pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 1, 1)'
        )->execute([$cinemaId, self::PREFIX . 'r-' . $tag, 'Room ' . $tag]);
        $roomId = (int) $this->pdo->lastInsertId();
        $this->ids['rooms'][] = $roomId;

        $seatTypeStandard = $this->makeSeatType('st-' . $tag, 'Ghế pubtest X');
        $seatTypeVip = $this->makeSeatType('vip-' . $tag, 'Ghế pubtest VIP');

        $maxRow = 1;
        $maxCol = 1;
        // `code` phải vừa `varchar(16)`, nên dùng `P<row_index>-<col_index>`:
        // đúng 1:1 với tọa độ ghế và khớp các assertion đọc theo code.
        // `col_index` KHÔNG được để cố định 1: `(room_id, row_index, col_index)`
        // là UNIQUE ⇒ cùng hàng, cùng cột sẽ đụng key.
        foreach ($seats as [$label, $rowIndex, $colIndex, $typeOffset, $isActive]) {
            $maxRow = max($maxRow, $rowIndex);
            $maxCol = max($maxCol, $colIndex);

            $this->pdo->prepare(
                'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $roomId,
                $this->seatTypeIdFor($typeOffset, $seatTypeStandard, $seatTypeVip),
                "P{$rowIndex}-{$colIndex}",
                $label,
                $rowIndex,
                $colIndex,
                $isActive ? 1 : 0,
            ]);
            $this->ids['seats'][] = (int) $this->pdo->lastInsertId();
        }

        // Phòng trống: giữ 1x1 để `row_count`/`col_count` hợp lệ (schema CHECK > 0).
        $this->executeWith(
            'UPDATE rooms SET row_count = ?, col_count = ? WHERE id = ?',
            [$maxRow, $maxCol, $roomId]
        );

        $movieId = $this->makeMovie('m-' . $tag);

        $out = [
            'cinemaId' => $cinemaId,
            'roomId' => $roomId,
            'movieId' => $movieId,
            'seatTypeStandard' => $seatTypeStandard,
            'seatTypeVip' => $seatTypeVip,
            'showtimeId' => 0,
        ];

        if ($createShowtime) {
            $out['showtimeId'] = $this->makeDraftShowtime($movieId, $roomId, $startOffsetHours, $tag);
        }

        return $out;
    }

    /** Phòng trống (không ghế) để test NO_SEATS. */
    private function makeRoomNoShowtime(): int
    {
        $tag = bin2hex(random_bytes(4));

        $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute([self::PREFIX . 'c-' . $tag, 'Publisher Test', 'addr', self::TZ]);
        $cinemaId = (int) $this->pdo->lastInsertId();
        $this->ids['cinemas'][] = $cinemaId;

        $this->pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 1, 1)'
        )->execute([$cinemaId, self::PREFIX . 'r-' . $tag, 'Room ' . $tag]);
        $roomId = (int) $this->pdo->lastInsertId();
        $this->ids['rooms'][] = $roomId;

        return $roomId;
    }

    /**
     * `typeOffset` trong fixture:
     *   - `1`       → loại ghế thường.
     *   - `2`       → loại ghế VIP.
     *   - số khác   → loại ghế RIÊNG của test, `is_active = 0`.
     *
     * Loại inactive dùng cho ghế inactive: publisher chỉ đòi giá cho loại của
     * ghế ACTIVE, nên case này chứng minh "ghế inactive không cần price rule".
     *
     * @param int<1, max> $typeOffset
     */
    private function seatTypeIdFor(int $typeOffset, int $seatTypeStandard, int $seatTypeVip): int
    {
        if ($typeOffset === 1) {
            return $seatTypeStandard;
        }

        if ($typeOffset === 2) {
            return $seatTypeVip;
        }

        // Loại riêng, tắt. `is_active = 0` để không vô tình tạo tình huống
        // "thiếu giá" cho ghế active.
        return $this->makeSeatType('x' . $typeOffset . '-' . bin2hex(random_bytes(3)), 'Loại đã tắt', 0);
    }

    private function makeSeatType(string $code, string $name, int $isActive = 1): int
    {
        $this->pdo->prepare(
            'INSERT INTO seat_types (code, name, is_active) VALUES (?, ?, ?)'
        )->execute([self::PREFIX . $code, $name, $isActive]);
        $this->ids['seat_types'][] = (int) $this->pdo->lastInsertId();

        return (int) $this->pdo->lastInsertId();
    }

    private function makeMovie(string $slug, string $status = 'published'): int
    {
        $this->pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, ?)'
        )->execute([self::PREFIX . $slug, 'Phim ' . $slug, $status]);
        $this->ids['movies'][] = (int) $this->pdo->lastInsertId();

        return (int) $this->pdo->lastInsertId();
    }

    private function makeDraftShowtime(int $movieId, int $roomId, int $startOffsetHours, string $tag): int
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $startsAt = $now->modify("+{$startOffsetHours} hours");
        $endsAt = $startsAt->modify('+2 hours');
        $occupiedUntil = $endsAt->modify('+30 minutes');

        $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, cleanup_minutes, format, language, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 120, 30, ?, ?, ?)'
        )->execute([
            $movieId,
            $roomId,
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($occupiedUntil),
            $this->at($now->modify('-1 hour')),
            $this->at($startsAt->modify('-30 minutes')),
            self::PREFIX . 'show-' . $tag,
            '2D',
            'vi',
            'draft',
        ]);
        $this->ids['showtimes'][] = (int) $this->pdo->lastInsertId();

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string,mixed> $overrides */
    private function rule(int $cinemaId, int $seatTypeId, string $format, int $price, int $priority = 0, array $overrides = []): void
    {
        $row = array_merge([
            'cinema_id' => $cinemaId,
            'seat_type_id' => $seatTypeId,
            'format' => $format,
            'valid_from' => null,
            'valid_until' => null,
            'weekday_mask' => null,
            'local_start_time' => null,
            'local_end_time' => null,
            'price_vnd' => $price,
            'priority' => $priority,
            'is_active' => 1,
        ], $overrides);

        $cols = array_keys($row);
        $sql = 'INSERT INTO price_rules (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')';
        $this->pdo->prepare($sql)->execute(array_values($row));
        $this->ids['price_rules'][] = (int) $this->pdo->lastInsertId();
    }

    private function makeSeatHold(int $showtimeId): int
    {
        $this->pdo->prepare(
            "INSERT INTO seat_holds (public_code, showtime_id, status, expires_at, hard_expires_at)
             VALUES (?, ?, 'active', '2099-01-01 00:00:00.000000', '2099-01-02 00:00:00.000000')"
        )->execute([self::PREFIX . 'hold-' . bin2hex(random_bytes(6)), $showtimeId]);
        $this->ids['seat_holds'][] = (int) $this->pdo->lastInsertId();

        return (int) $this->pdo->lastInsertId();
    }

    private function makeBooking(int $showtimeId): int
    {
        $this->pdo->prepare(
            "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email,
                                   subtotal_vnd, total_vnd, status, expires_at)
             VALUES (?, ?, ?, ?, 75000, 75000, 'pending_payment', '2099-01-01 00:00:00.000000')"
        )->execute([
            self::PREFIX . 'bk-' . bin2hex(random_bytes(6)),
            $showtimeId,
            'Khách Test',
            'pub' . bin2hex(random_bytes(4)) . '@example.com',
        ]);
        $this->ids['bookings'][] = (int) $this->pdo->lastInsertId();

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Suất lân cận trong cùng phòng, dùng để kiểm tra overlap/biên.
     *
     * Mốc thời gian ĐỌC TỪ SUẤT CHÍNH trong DB, KHÔNG tính lại từ `now`:
     * suất chính được tạo trước, nên `now` lúc gọi helper đã trôi vài chục
     * mili-giây ⇒ tính lại sẽ dịch cả ranh giới tiếp giáp/lấn.
     *
     * @param int $offsetMinutes Lệch phút so với `occupied_until` của suất chính.
     * @param int $overlapMicros  Lấn VÀO khoảng chiếm của suất chính bao nhiêu
     *                            micro. `0` ⇒ tiếp giáp (không trùng),
     *                            `1` ⇒ lấn đúng 1 micro (trùng).
     */
    private function makeNeighbourShowtime(
        array $fixture,
        string $status,
        int $offsetMinutes,
        int $durationMinutes,
        ?int $roomId = null,
        int $overlapMicros = 0
    ): int {
        $main = $this->pdo->query(
            'SELECT starts_at, occupied_until FROM showtimes WHERE id = ' . (int) $fixture['showtimeId']
        )->fetch();

        $mainOccupiedUntil = new DateTimeImmutable((string) $main['occupied_until'], new DateTimeZone('UTC'));

        // Lấn vào ⇒ bắt đầu TRƯỚC `occupied_until` của suất chính. Lấn về sau
        // sẽ không trùng, vì khoảng chiếm là nửa mở.
        $startsAt = $mainOccupiedUntil->modify("+{$offsetMinutes} minutes")
            ->modify("-{$overlapMicros} microseconds");
        $endsAt = $startsAt->modify("+{$durationMinutes} minutes");

        $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $fixture['movieId'],
            $roomId ?? $fixture['roomId'],
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($endsAt->modify('+30 minutes')),
            $this->at($startsAt->modify('-2 hours')),
            $this->at($startsAt->modify('-30 minutes')),
            self::PREFIX . 'nb-' . bin2hex(random_bytes(4)),
            $durationMinutes,
            $status,
        ]);
        $this->ids['showtimes'][] = (int) $this->pdo->lastInsertId();

        return (int) $this->pdo->lastInsertId();
    }

    /** Dòng inventory tay cho suất draft (mô phỏng publish chết giữa chừng). */
    private function seedOneInventoryRow(array $fixture): void
    {
        $seatId = (int) $this->pdo->query(
            'SELECT id FROM seats WHERE room_id = ' . $fixture['roomId'] . ' ORDER BY id ASC LIMIT 1'
        )->fetchColumn();

        $this->pdo->prepare(
            "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id,
                    seat_code_snapshot, row_label_snapshot, col_index_snapshot, row_index_snapshot,
                    seat_type_snapshot, price_vnd, status)
             VALUES (?, ?, ?, ?, 'X', 'X', 1, 1, 'x', 0, 'available')"
        )->execute([$fixture['showtimeId'], $seatId, $fixture['roomId'], $fixture['seatTypeStandard']]);
    }

    // ==============================================================
    // Đọc trạng thái
    // ==============================================================

    /** @return list<array<string,mixed>> */
    private function inventory(int $showtimeId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT seat_id, seat_code_snapshot AS code, row_label_snapshot AS label,
                    col_index_snapshot, row_index_snapshot AS row_index,
                    seat_type_snapshot AS seat_type,
                    price_vnd, status, hold_id, booking_id, expires_at
             FROM showtime_seats
             WHERE showtime_id = ?
             ORDER BY seat_id ASC'
        );
        $stmt->execute([$showtimeId]);

        return $stmt->fetchAll();
    }

    private function statusOf(int $showtimeId): string
    {
        return (string) $this->pdo->query(
            'SELECT status FROM showtimes WHERE id = ' . $showtimeId
        )->fetchColumn();
    }

    /** Ghế thứ N theo `id` tăng dần trong phòng (thứ tự insert của publisher). */
    private function seatIdAt(int $roomId, int $n): int
    {
        $seatId = $this->pdo->query(
            'SELECT id FROM seats WHERE room_id = ' . $roomId . ' ORDER BY id ASC LIMIT 1 OFFSET ' . ($n - 1)
        )->fetchColumn();

        $this->assertNotFalse($seatId, "Phòng {$roomId} phải có ít nhất {$n} ghế");

        return (int) $seatId;
    }

    /** @param array<int,mixed> $params */
    private function executeWith(string $sql, array $params): void
    {
        $this->pdo->prepare($sql)->execute($params);
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.u');
    }

    /**
     * Gọi `publish()` và trả về exception, để test kiểm tra `reason()`.
     *
     * KHÔNG nuốt `PDOException` một cách âm thầm: lỗi storage là dấu hiệu
     * fixture sai (constraint, độ dài cột), không phải lý do nghiệp vụ. Nuốt
     * nó khiến test chết ở `->reason()` với thông báo vô dụng. Vì vậy chỉ
     * `PublishException`/`IndeterminatePriceException` được trả về.
     *
     * @return PublishException|IndeterminatePriceException
     */
    private function assertPublishRejected(int $showtimeId)
    {
        try {
            $this->publisher->publish($showtimeId);
        } catch (PublishException|IndeterminatePriceException $e) {
            return $e;
        }

        $this->fail("publish({$showtimeId}) phải bị từ chối.");
    }

    // ==============================================================
    // Dọn dẹp theo ID
    // ==============================================================

    /**
     * Xoá đúng các id test đã tạo, theo thứ tự phụ thuộc FK.
     *
     * Xoá THEO ID, không xoá theo điều kiện mơ hồ — để không bao giờ chạm dữ
     * liệu của lần chạy khác.
     */
    private function dropIdsInOrder(): void
    {
        // `showtime_seats` có PK (showtime_id, seat_id), không có cột `id`.
        $showtimeIds = $this->ids['showtimes'] ?? [];
        if ($showtimeIds !== []) {
            $in = implode(', ', array_map('intval', $showtimeIds));
            $this->pdo->exec("DELETE FROM showtime_seats WHERE showtime_id IN ({$in})");
        }

        $order = [
            'seat_holds', 'bookings',
            'price_rules', 'showtimes', 'seats', 'seat_types',
            'rooms', 'movies', 'cinemas',
        ];

        foreach ($order as $table) {
            $ids = $this->ids[$table] ?? [];
            if ($ids === []) {
                continue;
            }

            $in = implode(', ', array_map('intval', $ids));
            $this->pdo->exec("DELETE FROM {$table} WHERE id IN ({$in})");
        }
    }
}

/**
 * PDO seam: commit THẬT thành công ở server, rồi client mất xác nhận.
 *
 * Mô phỏng lỗi xác nhận ở TẦNG CLIENT — ví dụ TCP đứt sau khi server đã
 * nhận và ghi WAL. KHÔNG phải lỗi commit của server.
 *
 * `PDO::commit()` trả `bool`; subclass được phép đổi hành vi. Ghi đè bằng
 * cách gọi `parent::commit()` thật rồi ném `PDOException` ⇒ server đã commit
 * xong, client không biết.
 *
 * KHÔNG thêm interface hay nhánh nghiệp vụ nào vào production code chỉ để
 * test: `Database` đã cho phép inject PDO nên seam nằm hoàn toàn ở test.
 */
final class CommitSucceedsThenLosesAckPdo extends PDO
{
    /** Commit thật đã thành công ở server. */
    public bool $realCommitSucceeded = false;

    /** Số lần publisher gọi `commit()`. */
    public int $commitAttempts = 0;

    #[\ReturnTypeWillChange]
    public function commit(): bool
    {
        $this->commitAttempts++;

        // Commit thật: server ghi xong, transaction kết thúc.
        parent::commit();
        $this->realCommitSucceeded = true;

        // Client mất xác nhận — ném lỗi như mạng đứt sau khi server đã nhận.
        throw new PDOException('simulated lost commit acknowledgement');
    }
}