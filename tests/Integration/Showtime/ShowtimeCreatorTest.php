<?php

declare(strict_types=1);

namespace App\Tests\Integration\Showtime;

use App\Services\Catalog\PublicCatalogService;
use App\Services\CreateShowtimeException;
use App\Services\ShowtimeCreator;
use App\Services\ShowtimePublisher;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\LegacyHttpDispatch;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Integration test ShowtimeCreator — MySQL THẬT. KHÔNG có nhánh SQLite: creator
 * dùng `SET TRANSACTION ISOLATION LEVEL`, `FOR UPDATE`, `UTC_TIMESTAMP(6)`,
 * những thứ SQLite không có.
 *
 * @group integration
 *
 * Quy tắc cô lập (giữ nguyên từ `ShowtimePublisherTest`):
 * - Chỉ chạy trên `cinema_booking_test`; guard tên DB TRƯỚC mọi DML.
 * - Fixture PHẢI COMMIT trên server trước lời gọi (creator từ chối chạy trong
 *   transaction của caller, publisher cũng vậy), nên không thể dùng
 *   transaction bao ngoài + rollback ở tearDown. Mỗi test ghi lại id đã tạo
 *   vào `storage/logs/verify2/creator_fixtures.json`, xoá theo đúng id đó ở
 *   `tearDown()`. Không bao giờ xoá theo điều kiện mơ hồ.
 */
final class ShowtimeCreatorTest extends TestCase
{
    use LegacyHttpDispatch;

    private const TEST_DB = 'cinema_booking_test';
    private const TZ = 'Asia/Ho_Chi_Minh';

    /** Tiền tố fixture — đủ để nhận ra và đủ để lọc khi dọn dẹp. */
    private const PREFIX = 'creatortest-';

    private PDO $pdo;
    private ShowtimeCreator $creator;
    private ShowtimePublisher $publisher;

    /**
     * @var array<string,list<int>> id đã tạo, để xoá đúng phạm vi ở tearDown.
     *   `showtime_seats` dùng KHÓA CHÍNH (showtime_id, seat_id) chứ không có
     *   `id` ⇒ xoá riêng theo showtime_id.
     */
    private array $ids = [];

    /** Mốc UTC đã biết, dùng chung cho cả file để so sánh chắc chắn tuyệt đối. */
    private const ANCHOR = '2099-06-15 20:00:00.123456';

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

        $this->creator = new ShowtimeCreator(LaravelConnection::on($this->pdo));
        $this->publisher = new ShowtimePublisher(LaravelConnection::on($this->pdo));
        $this->ids = [];
    }

    protected function tearDown(): void
    {
        $this->dropIdsInOrder();
        $this->ids = [];
    }

    // ==============================================================
    // 1. Snapshot, mốc UTC/microsecond, status
    // ==============================================================

public function testCreateDraftSnapshotsMovieAndWritesMicrosecondUtcMoments(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['A', 1, 2, 1, true]]);
        $this->setMovieTitleAndDuration($fixture['movieId'], 'Phim Gốc', 95);

        // Mốc nhập vào CỐ Ý mang timezone khác UTC (+07) để chứng minh service
        // chuẩn hoá sang UTC chứ không dùng timezone mặc định của PHP.
        $anchor = new DateTimeImmutable(self::ANCHOR, new DateTimeZone(self::TZ));
        $startsAt = $anchor;
        $salesOpen = $anchor->modify('-2 hours');
        $salesClose = $anchor->modify('-30 minutes');

        $showtimeId = $this->creator->createDraft(
            $fixture['movieId'],
            $fixture['roomId'],
            $startsAt,
            $salesOpen,
            $salesClose,
            '3D',
            'vi',
            20
        );

        $this->assertGreaterThan(0, $showtimeId, 'createDraft phải trả về showtime id');
        $this->ids['showtimes'][] = $showtimeId;

        $row = $this->rowOf($showtimeId);

        // Snapshot phim.
        $this->assertSame('Phim Gốc', $row['movie_title_snapshot']);
        $this->assertSame(95, (int) $row['duration_minutes_snapshot']);

        // Mốc UTC, microsecond giữ nguyên. ANCHOR là 20:00:00.123456 giờ VN
        // ⇒ 13:00:00.123456 UTC.
        $this->assertSame('2099-06-15 13:00:00.123456', $row['starts_at'], 'starts_at phải là UTC, giữ microsecond');
        $this->assertSame('2099-06-15 11:00:00.123456', $row['sales_open_at']);
        $this->assertSame('2099-06-15 12:30:00.123456', $row['sales_close_at']);

        // ends_at = starts_at + duration snapshot; occupied_until = ends_at + cleanup.
        $this->assertSame('2099-06-15 14:35:00.123456', $row['ends_at']);
        $this->assertSame('2099-06-15 14:55:00.123456', $row['occupied_until']);

        $this->assertSame('draft', $row['status'], 'Creator phải ghi status = draft');
        $this->assertSame(20, (int) $row['cleanup_minutes']);
        $this->assertSame('3D', $row['format']);
        $this->assertSame('vi', $row['language']);
        $this->assertSame(1, (int) $row['layout_version'], 'layout_version chụp từ phòng');
    }

    public function testCreatingDraftDoesNotTouchShowtimeSeats(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['A', 1, 2, 1, true], ['B', 2, 1, 2, true]]);

        $showtimeId = $this->createValidDraft($fixture);

        $this->assertSame(
            0,
            $this->countInventory($showtimeId),
            'Creator KHÔNG được tạo inventory — đó là việc của publisher.'
        );
    }

    public function testChangingMovieAfterCreateDoesNotChangeDraftSnapshot(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->setMovieTitleAndDuration($fixture['movieId'], 'Tên Lúc Tạo', 100);

        $showtimeId = $this->createValidDraft($fixture, ['cleanup' => 15]);

        $before = $this->rowOf($showtimeId);

        // Sửa nguồn SAU khi draft đã tồn tại.
        $this->setMovieTitleAndDuration($fixture['movieId'], 'Tên Đã Sửa', 250);

        $after = $this->rowOf($showtimeId);

        $this->assertSame($before['movie_title_snapshot'], $after['movie_title_snapshot'], 'Tên phim đổi KHÔNG được chạm vào snapshot');
        $this->assertSame('Tên Lúc Tạo', $after['movie_title_snapshot']);
        $this->assertSame(100, (int) $after['duration_minutes_snapshot'], 'Duration đổi KHÔNG được chạm vào snapshot');
        $this->assertSame($before['ends_at'], $after['ends_at'], 'ends_at đã chốt phải giữ nguyên');
        $this->assertSame($before['occupied_until'], $after['occupied_until']);
    }

    // ==============================================================
    // 2. createDraft -> publish -> consumer đọc inventory + giá
    // ==============================================================

    public function testCreateDraftThenPublishProducesReadableInventoryAndPrices(): void
    {
        $fixture = $this->makeRoom([
            ['A', 1, 1, 1, true],
            ['A', 1, 2, 1, true],
            ['B', 2, 1, 2, true],
            ['C', 3, 1, 3, false],
        ]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeVip'], '2D', 120000);
        $this->setMovieTitleAndDuration($fixture['movieId'], 'draft-via-creator', 120);

        // Bước 1: tạo draft (service-to-service, KHÔNG phải luồng HTTP).
        $showtimeId = $this->createValidDraft($fixture);
        $this->ids['showtimes'][] = $showtimeId;
        $this->assertSame('draft', $this->statusOf($showtimeId));

        // Bước 2: publish bằng publisher CÓ SẴN, ở lời gọi riêng.
        $result = $this->publisher->publish($showtimeId);

        $this->assertSame(ShowtimePublisher::CREATED, $result['outcome']);
        $this->assertSame(4, $result['totalSeats']);

        // Bước 3: consumer đọc inventory + giá đã chốt.
        $inventory = $this->inventory($showtimeId);
        $this->assertCount(4, $inventory);

        $byCode = array_column($inventory, null, 'code');
        $this->assertSame('available', $byCode['P1-1']['status']);
        $this->assertSame(75000, (int) $byCode['P1-1']['price_vnd']);
        $this->assertSame(120000, (int) $byCode['P2-1']['price_vnd'], 'VIP lấy giá riêng');
        $this->assertSame('blocked', $byCode['P3-1']['status'], 'Ghế inactive thành blocked');
        $this->assertSame(0, (int) $byCode['P3-1']['price_vnd']);

        $row = $this->rowOf($showtimeId);

        // Consumer đọc suất đã mở bán. `bookableShowtime()` yêu cầu
        // `sales_open_at <= asOf < sales_close_at` VÀ `starts_at > asOf`, nên
        // `asOf` phải nằm trong cửa sổ bán mà vẫn trước giờ bắt đầu — không
        // dùng chính ANCHOR (bằng `starts_at`) vì `>` là so sánh nghiêm.
        $asOf = new DateTimeImmutable($row['sales_open_at'], new DateTimeZone('UTC'))
            ->modify('+30 minutes');
        $bookable = $this->consumerShowtime($showtimeId, $asOf);

        $this->assertNotNull($bookable, 'Suất vừa publish phải đọc được qua consumer.');
        $this->assertSame('draft-via-creator', $bookable['movie_title_snapshot'], 'Consumer đọc snapshot của draft.');
        $this->assertSame('2D', $bookable['format']);
        $this->assertSame('vi', $bookable['language']);
    }

    public function testPublishReplayAfterCreateDraftDoesNotRewriteInventory(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['A', 1, 2, 1, true]]);
        $this->rule($fixture['cinemaId'], $fixture['seatTypeStandard'], '2D', 75000);

        $showtimeId = $this->createValidDraft($fixture);

        $first = $this->publisher->publish($showtimeId);
        $this->assertSame(ShowtimePublisher::CREATED, $first['outcome']);
        $before = $this->inventory($showtimeId);

        $second = $this->publisher->publish($showtimeId);
        $this->assertSame(ShowtimePublisher::ALREADY_OPEN, $second['outcome']);
        $this->assertEquals($before, $this->inventory($showtimeId), 'Replay KHÔNG được ghi lại snapshot');
    }

    // ==============================================================
    // 3. Từ chối ⇒ không có draft nào được ghi
    // ==============================================================

    /**
     * @return list<array{string,array<string,mixed>}>
     */
    public static function rejectionCases(): array
    {
        return [
            'phim không tồn tại' => [CreateShowtimeException::MOVIE_NOT_FOUND, ['movie' => 999999999]],
            'phim chưa published' => [CreateShowtimeException::MOVIE_NOT_PUBLISHED, ['movieStatus' => 'draft']],
            'phim archived' => [CreateShowtimeException::MOVIE_NOT_PUBLISHED, ['movieStatus' => 'archived']],
            'phòng không tồn tại' => [CreateShowtimeException::ROOM_NOT_FOUND, ['room' => 999999999]],
            'phòng inactive' => [CreateShowtimeException::ROOM_INACTIVE, ['roomActive' => false]],
            'rạp inactive' => [CreateShowtimeException::CINEMA_INACTIVE, ['cinemaActive' => false]],
            'startsAt đã qua' => [CreateShowtimeException::STARTS_IN_PAST, ['startOffsetHours' => -2]],
            'startsAt = DB now' => [CreateShowtimeException::STARTS_IN_PAST, ['startOffsetHours' => 0]],
            'salesOpen >= salesClose' => [CreateShowtimeException::INVALID_TIME_WINDOW, ['salesOpenOffset' => -30, 'salesCloseOffset' => -30]],
            'salesClose > startsAt' => [CreateShowtimeException::INVALID_TIME_WINDOW, ['salesCloseOffset' => 90]],
            'cleanup âm' => [CreateShowtimeException::INVALID_INPUT, ['cleanup' => -1]],
            'cleanup vượt SMALLINT UNSIGNED' => [CreateShowtimeException::INVALID_INPUT, ['cleanup' => 70000]],
            'format rỗng' => [CreateShowtimeException::INVALID_INPUT, ['format' => '']],
            'format vượt VARCHAR(20)' => [CreateShowtimeException::INVALID_INPUT, ['format' => str_repeat('x', 21)]],
            'language vượt VARCHAR(20)' => [CreateShowtimeException::INVALID_INPUT, ['language' => str_repeat('y', 21)]],
            'movieId âm' => [CreateShowtimeException::INVALID_INPUT, ['movie' => -1]],
            'roomId âm' => [CreateShowtimeException::INVALID_INPUT, ['room' => -1]],
        ];
    }

    /**
     * @dataProvider rejectionCases
     *
     * @param array<string,mixed> $opts
     */
    public function testInvalidInputRejectsAndWritesNoDraft(string $expectedReason, array $opts): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);

        // Áp override trạng thái nguồn TRƯỚC khi gọi service, đúng như tên ca
        // test mô tả (vd "phòng inactive" ⇒ phải thật sự tắt phòng trong DB).
        if (array_key_exists('movieStatus', $opts)) {
            $this->pdo->prepare('UPDATE movies SET status = ? WHERE id = ?')
                ->execute([(string) $opts['movieStatus'], $fixture['movieId']]);
        }

        if (($opts['roomActive'] ?? true) === false) {
            $this->pdo->prepare('UPDATE rooms SET is_active = 0 WHERE id = ?')
                ->execute([$fixture['roomId']]);
        }

        if (($opts['cinemaActive'] ?? true) === false) {
            $this->pdo->prepare('UPDATE cinemas SET is_active = 0 WHERE id = ?')
                ->execute([$fixture['cinemaId']]);
        }

        $before = $this->countDraftsInRoom($fixture['roomId']);

        $args = $this->draftArgs($fixture, $opts);

        try {
            $this->creator->createDraft(...$args);
            $this->fail("Phải từ chối với reason {$expectedReason}.");
        } catch (CreateShowtimeException $e) {
            $this->assertSame($expectedReason, $e->reason(), $e->getMessage());
        }

        $this->assertSame(
            $before,
            $this->countDraftsInRoom($fixture['roomId']),
            'Lỗi trước commit + rollback xác nhận ⇒ KHÔNG được để lại draft.'
        );
    }

    /**
     * Lỗi input bị chặn TRƯỚC mọi SQL, nên lời gọi bị từ chối không để lại
     * transaction nào dang dở và connection vẫn dùng được ngay sau đó.
     */
    public function testCleanupNegativeIsRejectedBeforeAnySql(): void
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = self::TEST_DB;

        $realPdo = new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string) $config['host'],
                (int) $config['port'],
                self::TEST_DB
            ),
            (string) $config['user'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $creator = new ShowtimeCreator(LaravelConnection::on($realPdo));
        $at = new DateTimeImmutable(self::ANCHOR, new DateTimeZone('UTC'));

        try {
            $creator->createDraft(1, 1, $at, $at->modify('-2 hours'), $at->modify('-1 hour'), '2D', 'vi', -5);
            $this->fail('cleanup âm phải bị từ chối.');
        } catch (CreateShowtimeException $e) {
            $this->assertSame(CreateShowtimeException::INVALID_INPUT, $e->reason());
        }

        $this->assertFalse(
            $realPdo->inTransaction(),
            'Từ chối ở tầng input KHÔNG được mở transaction.'
        );

        $this->assertSame(
            1,
            (int) $realPdo->query('SELECT 1')->fetchColumn(),
            'Connection phải còn dùng được sau khi bị từ chối ở tầng input.'
        );
    }

    /**
     * Caller đang giữ transaction thì creator từ chối TRƯỚC SQL — và transaction
     * của caller phải còn nguyên sau đó (không bị commit, không bị rollback).
     */
    public function testCallerTransactionIsRejectedAndLeftIntact(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $args = $this->draftArgs($fixture, []);

        $this->pdo->beginTransaction();
        $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute([self::PREFIX . 'caller-tx', 'Caller Tx', 'addr', self::TZ]);
        $callerId = (int) $this->pdo->lastInsertId();

        try {
            $this->creator->createDraft(...$args);
            $this->fail('Phải từ chối khi caller đang giữ transaction.');
        } catch (CreateShowtimeException $e) {
            $this->assertSame(CreateShowtimeException::CALLER_TRANSACTION, $e->reason(), $e->getMessage());
        }

        $this->assertTrue(
            $this->pdo->inTransaction(),
            'Creator KHÔNG được rollback/commit transaction của caller.'
        );

        // Dữ liệu của caller vẫn nhìn thấy trong transaction của họ.
        $seen = (int) $this->pdo->query('SELECT COUNT(*) FROM cinemas WHERE id = ' . $callerId)->fetchColumn();
        $this->assertSame(1, $seen, 'Dữ liệu caller ghi trước đó phải còn nguyên.');

        $this->pdo->rollBack();
        $this->ids['cinemas'][] = $callerId;

        $this->assertSame(
            0,
            $this->countDraftsInRoom($fixture['roomId']),
            'Creator không được ghi draft khi bị từ chối.'
        );
    }

    // ==============================================================
    // 4. Overlap: trùng bị từ chối, tiếp giáp được phép
    // ==============================================================

    public function testOverlappingExistingShowtimeIsRejected(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);

        $first = $this->createValidDraft($fixture, ['startOffsetHours' => 26, 'cleanup' => 30]);

        $occupied = new DateTimeImmutable($this->rowOf($first)['occupied_until'], new DateTimeZone('UTC'));

        // Lấn đúng 1 micro vào cuối khoảng chiếm của suất đầu ⇒ trùng.
        $overlapStart = $occupied->modify('-1 microsecond');

        try {
            $this->creator->createDraft(
                $fixture['movieId'],
                $fixture['roomId'],
                $overlapStart,
                // Cửa sổ bán phải HỢP LỆ, nếu không service từ chối ở
                // `INVALID_TIME_WINDOW` trước khi kịp kiểm tra overlap.
                $this->shiftMinutes($overlapStart, -120),
                $this->shiftMinutes($overlapStart, -30),
                '2D',
                'vi',
                10
            );
            $this->fail('Suất lấn 1 micro phải bị từ chối ROOM_BUSY.');
        } catch (CreateShowtimeException $e) {
            $this->assertSame(CreateShowtimeException::ROOM_BUSY, $e->reason(), $e->getMessage());
            $this->assertContains($first, $e->context()['conflicting_showtime_ids']);
        }

        $this->assertSame(1, $this->countDraftsInRoom($fixture['roomId']), 'Không được ghi draft khi trùng lịch.');
    }

    public function testCancelledShowtimeDoesNotBlockNewDraft(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);

        $cancelled = $this->createValidDraft($fixture, ['startOffsetHours' => 26, 'cleanup' => 30]);
        $this->pdo->exec('UPDATE showtimes SET status = \'cancelled\' WHERE id = ' . $cancelled);

        // Cùng phòng, cùng khung giờ với suất đã huỷ ⇒ phải tạo được.
        $second = $this->createValidDraft($fixture, ['startOffsetHours' => 26, 'cleanup' => 30]);

        $this->assertNotSame($cancelled, $second);
        $this->assertSame('draft', $this->statusOf($second));
    }

    public function testAdjacentOccupiedIntervalsAreAllowed(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);

        $first = $this->createValidDraft($fixture, ['startOffsetHours' => 26, 'cleanup' => 30]);
        $occupied = new DateTimeImmutable($this->rowOf($first)['occupied_until'], new DateTimeZone('UTC'));

        // Bắt đầu ĐÚNG `occupied_until` của suất trước ⇒ tiếp giáp, không trùng.
        $second = $this->creator->createDraft(
            $fixture['movieId'],
            $fixture['roomId'],
            $occupied,
            $occupied->modify('-2 hours'),
            $occupied->modify('-30 minutes'),
            '2D',
            'vi',
            30
        );

        $this->ids['showtimes'][] = $second;
        $this->assertSame('draft', $this->statusOf($second));
        $this->assertSame(2, $this->countDraftsInRoom($fixture['roomId']));
    }

/**
     * Suất qua nửa đêm, nhập vào bằng timezone KHÁC UTC.
     *
     * `06:45:00.654321` giờ VN ngày 2099-06-16 = `23:45:00.654321` UTC ngày
     * 2099-06-15. Cộng 150 phút sẽ vượt hẳn ranh giới ngày. Ba thứ phải đúng
     * cùng lúc: chuẩn hoá UTC, cuộn sang ngày sau, giữ microsecond — chỗ dễ
     * hỏng nhất nếu ai đó cộng tay trên chuỗi.
     */
    public function testCrossMidnightShowtimeKeepsMicroseconds(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->setMovieTitleAndDuration($fixture['movieId'], 'Qua Nửa Đêm', 150);

        $startsAt = new DateTimeImmutable('2099-06-16 06:45:00.654321', new DateTimeZone(self::TZ));
        $utcStart = $startsAt->setTimezone(new DateTimeZone('UTC'));
        $this->assertSame('2099-06-15 23:45:00.654321', $utcStart->format('Y-m-d H:i:s.u'));

        $showtimeId = $this->creator->createDraft(
            $fixture['movieId'],
  $fixture['roomId'],
 $startsAt,
        $utcStart->modify('-1 hour'),
   $utcStart->modify('-5 minutes'),
  '2D',
            'vi',
            45
  );
        $this->ids['showtimes'][] = $showtimeId;

        $row = $this->rowOf($showtimeId);

        $this->assertSame('2099-06-15 23:45:00.654321', $row['starts_at']);
        $this->assertSame('2099-06-16 02:15:00.654321', $row['ends_at'], 'Qua nửa đêm phải cuộn sang ngày sau.');
        $this->assertSame('2099-06-16 03:00:00.654321', $row['occupied_until'], 'Giữ microsecond sau khi vượt nửa đêm.');
    }

    /**
     * Suất bắt đầu 23:30 UTC, duration 90 phút ⇒ `ends_at` = 01:00 hôm sau.
     * Khoảng chiếm phải là một mốc DATETIME duy nhất, không phải hai dòng.
     */
    public function testShowtimeStartingLateUtcRollsOverToNextDay(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);
        $this->setMovieTitleAndDuration($fixture['movieId'], 'Khuya', 90);

$startsAt = new DateTimeImmutable('2099-06-15 23:30:00.000001', new DateTimeZone('UTC'));

        $showtimeId = $this->creator->createDraft(
            $fixture['movieId'],
            $fixture['roomId'],
            $startsAt,
            $startsAt->modify('-2 hours'),
            $startsAt->modify('-30 minutes'),
            '2D',
            'vi',
            30
        );
        $this->ids['showtimes'][] = $showtimeId;

        $row = $this->rowOf($showtimeId);
        $this->assertSame('2099-06-16 01:00:00.000001', $row['ends_at']);
        $this->assertSame('2099-06-16 01:30:00.000001', $row['occupied_until']);
    }

    // ==============================================================
    // 5. Concurrency: 2 process, cùng phòng + cùng khung giờ
    // ==============================================================

    public function testTwoProcessesCreatingSameRoomAndTimeProduceOneDraftAndOneRoomBusy(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);

        $startsAt = new DateTimeImmutable(self::ANCHOR, new DateTimeZone('UTC'));
        $args = [
            (string) $fixture['movieId'],
            (string) $fixture['roomId'],
            $this->at($startsAt),
            $this->at($startsAt->modify('-2 hours')),
            $this->at($startsAt->modify('-30 minutes')),
            '2D',
            'vi',
            '30',
        ];

        $outcomes = $this->runCreateWorkers($args, 2);

        $this->assertCount(2, $outcomes, 'Hai worker phải cùng trả kết quả.');

        $created = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === 'created'));
        $busy = array_values(array_filter($outcomes, static fn (array $o): bool => ($o['outcome'] ?? '') === 'exception'
            && ($o['reason'] ?? '') === CreateShowtimeException::ROOM_BUSY));

        $this->assertCount(1, $created, 'Đúng một process thành công: ' . json_encode($outcomes));
        $this->assertCount(1, $busy, 'Đúng một process nhận ROOM_BUSY: ' . json_encode($outcomes));

        $this->assertSame(
            1,
            $this->countDraftsInRoom((int) $fixture['roomId']),
            'Phải chỉ có MỘT dòng draft trong phòng sau race: ' . json_encode($outcomes)
        );

        // Dọn đúng id mà worker đã tạo.
        $this->ids['showtimes'][] = (int) $created[0]['showtimeId'];
        $this->assertSame('draft', $this->statusOf((int) $created[0]['showtimeId']));
    }

    public function testTwoProcessesInSameRoomWithoutOverlapBothCreate(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true]]);

        $startsAt = new DateTimeImmutable(self::ANCHOR, new DateTimeZone('UTC'));
        $argsA = [
            (string) $fixture['movieId'], (string) $fixture['roomId'],
            $this->at($startsAt), $this->at($startsAt->modify('-2 hours')), $this->at($startsAt->modify('-30 minutes')),
            '2D', 'vi', '30',
        ];
        // Suất B lùi hẳn về sau ⇒ không trùng.
        $argsB = [
            (string) $fixture['movieId'], (string) $fixture['roomId'],
            $this->at($startsAt->modify('+10 hours')), $this->at($startsAt->modify('+8 hours')),
            $this->at($startsAt->modify('+9 hours')),
            '2D', 'vi', '30',
        ];

        $outcomes = array_merge($this->runCreateWorkers($argsA, 1), $this->runCreateWorkers($argsB, 1));

        foreach ($outcomes as $outcome) {
            $this->assertSame('created', $outcome['outcome'], 'Hai suất không trùng phải cùng tạo được: ' . json_encode($outcomes));
            $this->ids['showtimes'][] = (int) $outcome['showtimeId'];
        }

        $this->assertSame(2, $this->countDraftsInRoom((int) $fixture['roomId']));
    }

    // ==============================================================
    // 6. Commit mất xác nhận ⇒ trạng thái cuối KHÔNG xác định
    // ==============================================================
    /**
     * Commit THẬT thành công ở server, rồi client mất xác nhận.
     *
     * ĐÂY LÀ MÔ PHỎNG LỖI XÁC NHẬN Ở TẦNG CLIENT (ví dụ TCP đứt sau khi
     * server đã nhận và ghi WAL). KHÔNG phải tuyên bố đã gây mất mạng thật,
     * và KHÔNG phải lỗi commit của server — server đã nhận và commit thành
     * công. Seam nằm hoàn toàn ở test: `Database` cho phép inject PDO nên
     * KHÔNG thêm hook/interface nào vào production code chỉ để test.
     *
     * Vì sao cần test: nếu creator báo lỗi thường, caller sẽ hiểu là "chắc
     * chắn chưa tạo" rồi gọi `createDraft()` lại — lúc đó có thể sinh hai
     * draft trùng phòng. Phải báo rõ CHƯA BIẾT, và phải kèm id đã biết để
     * caller tra lại bằng connection khác.
     */
    public function testCommitThatLosesAcknowledgementIsReportedAsUnknownAndDraftActuallyExists(): void
    {
        $fixture = $this->makeRoom([['A', 1, 1, 1, true], ['B', 1, 2, 1, true]]);
        $this->setMovieTitleAndDuration($fixture['movieId'], 'Phim Mất Xác Nhận', 95);

        $ackPdo = $this->newAckLosingPdo();
        $ackCreator = new ShowtimeCreator(LaravelConnection::on($ackPdo));

        $startsAt = new DateTimeImmutable(self::ANCHOR, new DateTimeZone('UTC'));

        try {
            $ackCreator->createDraft(
                (int) $fixture['movieId'],
                (int) $fixture['roomId'],
                $startsAt,
                $startsAt->modify('-2 hours'),
                $startsAt->modify('-30 minutes'),
                '2D',
                'vi',
                30
            );
            $this->fail('Commit mất xác nhận phải làm createDraft nổ lỗi.');
        } catch (CreateShowtimeException $e) {
            $this->assertSame(
                CreateShowtimeException::COMMIT_OUTCOME_UNKNOWN,
                $e->reason(),
                'Commit chưa rõ kết quả phải báo COMMIT_OUTCOME_UNKNOWN, KHÔNG phải lỗi "chắc chắn chưa tạo"'
            );

            // Id lấy từ lastInsertId() ĐÃ CÓ trước commit ⇒ caller có chìa khoá
            // để tra lại bằng connection KHÁC, thay vì gọi create lại mù quáng.
            // Đây KHÔNG phải khẳng định draft đã tồn tại — trạng thái vẫn chưa biết.
            $this->assertArrayHasKey('showtime_id', $e->context(), 'Context phải giữ showtime_id để caller đối chiếu.');
            $this->assertGreaterThan(0, (int) $e->context()['showtime_id']);

            // KHÔNG được khuyên retry/kiểm tra lại trên CHÍNH connection này.
            $this->assertStringNotContainsString(
                'chưa có draft',
                $e->getMessage(),
                'KHÔNG được khẳng định draft chưa tồn tại'
            );
        }

        // Bằng chứng lỗi nằm ở tầng xác nhận, không phải server từ chối commit.
        $this->assertTrue($ackPdo->realCommitSucceeded, 'Commit thật phải đã thành công ở server');
        $this->assertSame(1, $ackPdo->commitAttempts, 'Creator KHÔNG được retry commit');

        // Connection ĐỘC LẬP ($this->pdo) thấy draft ĐÃ tồn tại, snapshot hợp lệ.
        $showtimeId = (int) $ackPdo->showtimeIdFromInsert;
        $this->ids['showtimes'][] = $showtimeId;

        $this->assertSame('draft', $this->statusOf($showtimeId));
        $this->assertSame(1, $this->countDraftsInRoom((int) $fixture['roomId']));

        $row = $this->rowOf($showtimeId);
        $this->assertSame('Phim Mất Xác Nhận', $row['movie_title_snapshot'], 'Snapshot phải hợp lệ.');
        $this->assertSame(95, (int) $row['duration_minutes_snapshot']);
        $this->assertSame(self::ANCHOR, $row['starts_at'], 'Giữ microsecond.');
        $this->assertSame('2099-06-15 21:35:00.123456', $row['ends_at'], 'ends_at tính từ snapshot duration.');

        // Creator KHÔNG tạo inventory — đó là việc của publisher ở lời gọi kế tiếp.
        $this->assertSame(0, $this->countInventory($showtimeId), 'Creator KHÔNG được tạo showtime_seats.');
    }

    /**
     * @return array<string,mixed>
     */
    private function databaseConfig(): array
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = self::TEST_DB;

        return $config;
    }

    /**
     * Connection riêng cho test commit mất xác nhận — KHÔNG dùng `$this->pdo`
     * vì cần chính cái connection đó bị mất xác nhận.
     */
    private function newAckLosingPdo(): CreatorCommitSucceedsThenLosesAckPdo
    {
        $config = $this->databaseConfig();

        return new CreatorCommitSucceedsThenLosesAckPdo(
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
    }

    // ==============================================================
    // Worker harness (concurrency)
    // ==============================================================

    /**
     * Chạy N worker độc lập, mỗi worker một connection riêng, cùng chờ MỘT
     * barrier có điều kiện mở rõ ràng.
     *
     * @param list<string> $args Đối số cố định cho worker (không gồm barrier).
     * @return list<array<string,mixed>>
     */
    private function runCreateWorkers(array $args, int $workers): array
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            (string) $config['host'],
            (int) $config['port'],
            self::TEST_DB
        );

        $script = dirname(__DIR__, 2) . '/Support/showtime_create_worker.php';
        $this->assertFileExists($script, 'Thiếu worker CLI cho test concurrency.');

        $tmpDir = sys_get_temp_dir() . '/creatortest-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);

        $barrierFile = $tmpDir . '/barrier';
        $password = (string) $config['password'];
        $procs = [];
        $resultFiles = [];

        try {
            for ($i = 0; $i < $workers; $i++) {
                $readyFile = $tmpDir . '/ready_' . $i;
                $resultFile = $tmpDir . '/result_' . $i . '.json';
                $resultFiles[] = $resultFile;

                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, $script, $dsn, (string) $config['user'], ...$args, $barrierFile, $readyFile, $resultFile],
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
            foreach (glob($tmpDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tmpDir);
        }
    }

    // ==============================================================
    // Fixture
    // ==============================================================

    /**
     * Dựng rạp + phòng + ghế + phim published. Mọi dòng COMMIT (không
     * transaction bao ngoài) — bắt buộc vì creator từ chối chạy trong
     * transaction của caller.
     *
     * @param list<array{0:string,1:int,2:int,3:int,4:bool}> $seats
     *        `[row_label, row_index, col_index, typeOffset, is_active]`.
     *        `typeOffset`: 1 = loại thường, 2 = loại VIP, số khác = loại riêng tắt.
     *
     * @return array<string,int>
     */
    private function makeRoom(array $seats): array
    {
        $tag = bin2hex(random_bytes(4));

        $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute([self::PREFIX . 'c-' . $tag, 'Creator Test', 'addr', self::TZ]);
        $cinemaId = (int) $this->pdo->lastInsertId();
        $this->ids['cinemas'][] = $cinemaId;

        $this->pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 1, 1)'
        )->execute([$cinemaId, self::PREFIX . 'r-' . $tag, 'Room ' . $tag]);
        $roomId = (int) $this->pdo->lastInsertId();
        $this->ids['rooms'][] = $roomId;

        $seatTypeStandard = $this->makeSeatType('st-' . $tag, 'Ghế creator X');
        $seatTypeVip = $this->makeSeatType('vip-' . $tag, 'Ghế creator VIP');

        $maxRow = 1;
        $maxCol = 1;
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

        $this->pdo->prepare(
            'UPDATE rooms SET row_count = ?, col_count = ? WHERE id = ?'
        )->execute([$maxRow, $maxCol, $roomId]);

        $movieId = $this->makeMovie('m-' . $tag, 'Phim ' . $tag);

        return [
            'cinemaId' => $cinemaId,
            'roomId' => $roomId,
            'movieId' => $movieId,
            'seatTypeStandard' => $seatTypeStandard,
            'seatTypeVip' => $seatTypeVip,
        ];
    }

    /** @param int<1, max> $typeOffset */
    private function seatTypeIdFor(int $typeOffset, int $seatTypeStandard, int $seatTypeVip): int
    {
        if ($typeOffset === 1) {
            return $seatTypeStandard;
        }

        if ($typeOffset === 2) {
            return $seatTypeVip;
        }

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

    private function makeMovie(string $slug, string $title = '', string $status = 'published'): int
    {
        $this->pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, ?)'
        )->execute([self::PREFIX . $slug, $title !== '' ? $title : 'Phim ' . $slug, $status]);
        $this->ids['movies'][] = (int) $this->pdo->lastInsertId();

        return (int) $this->pdo->lastInsertId();
    }

    private function setMovieTitleAndDuration(int $movieId, string $title, int $duration): void
    {
        $this->pdo->prepare(
            'UPDATE movies SET title = ?, duration_minutes = ? WHERE id = ?'
        )->execute([$title, $duration, $movieId]);
    }

    /** @param array<string,mixed> $overrides */
    private function rule(int $cinemaId, int $seatTypeId, string $format, int $price): void
    {
        $this->pdo->prepare(
            'INSERT INTO price_rules (cinema_id, seat_type_id, format, price_vnd, priority, is_active)
             VALUES (?, ?, ?, ?, 0, 1)'
        )->execute([$cinemaId, $seatTypeId, $format, $price]);
        $this->ids['price_rules'][] = (int) $this->pdo->lastInsertId();
    }

    /**
     * Tạo một draft hợp lệ với các override tuỳ chọn, tự ghi id để dọn.
     *
     * @param array<string,mixed> $opts
     */
    private function createValidDraft(array $fixture, array $opts = []): int
    {
        $id = $this->creator->createDraft(...$this->draftArgs($fixture, $opts));
        $this->ids['showtimes'][] = $id;

        return $id;
    }

    /**
     * Dựng bộ tham số cho `createDraft()`, áp override của dataProvider.
     *
     * @param array<string,int>  $fixture
     * @param array<string,mixed> $opts
     *
     * @return list<mixed> Bộ tham số đúng thứ tự của `createDraft()`.
     */
    private function draftArgs(array $fixture, array $opts): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $startOffsetHours = (int) ($opts['startOffsetHours'] ?? 26);

        // `starts_at` mặc định lấy từ ANCHOR năm 2099 ⇒ luôn ở tương lai. Khi
        // dataProvider đổi offset thì bắt đầu từ `now` để kiểm tra "đã qua".
        if (array_key_exists('startOffsetHours', $opts)) {
            $startsAt = $now->modify(($startOffsetHours >= 0 ? '+' : '') . $startOffsetHours . ' hours');
        } else {
            $startsAt = new DateTimeImmutable(self::ANCHOR, new DateTimeZone('UTC'));
        }

        $salesOpen = $this->shiftMinutes($startsAt, (int) ($opts['salesOpenOffset'] ?? -120));
        $salesClose = $this->shiftMinutes($startsAt, (int) ($opts['salesCloseOffset'] ?? -30));

        return [
            (int) ($opts['movie'] ?? $fixture['movieId']),
            (int) ($opts['room'] ?? $fixture['roomId']),
            $startsAt,
            $salesOpen,
            $salesClose,
            (string) ($opts['format'] ?? '2D'),
            (string) ($opts['language'] ?? 'vi'),
            (int) ($opts['cleanup'] ?? 30),
        ];
    }

    /**
     * Lùi/trượt mốc theo SỐ PHÚT — dataProvider dùng phút (-30, 90), nên phải
     * làm việc với phút. Dùng `modify()` với chuỗi số phút nguyên để không dính
     * lỗi làm tròn của phép chia phút/giờ trên số thực.
     */
    private function shiftMinutes(DateTimeImmutable $from, int $minutes): DateTimeImmutable
    {
        $sign = $minutes < 0 ? '-' : '+';
        $abs = abs($minutes);

        return $from->modify($sign . $abs . ' minutes');
    }

    // ==============================================================
    // Đọc trạng thái
    // ==============================================================

    /** @return array<string,mixed> */
    private function rowOf(int $showtimeId): array
    {
        $row = $this->pdo->query(
            'SELECT id, movie_id, room_id, starts_at, ends_at, occupied_until,
                    sales_open_at, sales_close_at, movie_title_snapshot,
                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                    format, language, status, created_at, updated_at
             FROM showtimes WHERE id = ' . $showtimeId
        )->fetch();

        $this->assertIsArray($row, "Suất {$showtimeId} phải tồn tại.");

        return $row;
    }

    private function statusOf(int $showtimeId): string
    {
        return (string) $this->pdo->query(
            'SELECT status FROM showtimes WHERE id = ' . $showtimeId
        )->fetchColumn();
    }

    private function countDraftsInRoom(int $roomId): int
    {
        return (int) $this->pdo->query(
            'SELECT COUNT(*) FROM showtimes WHERE room_id = ' . $roomId . " AND status = 'draft'"
        )->fetchColumn();
    }

    private function countInventory(int $showtimeId): int
    {
        return (int) $this->pdo->query(
            'SELECT COUNT(*) FROM showtime_seats WHERE showtime_id = ' . $showtimeId
        )->fetchColumn();
    }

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

    /**
     * Consumer thật (trang ghế và `/checkout`), không phải SQL viết tay trong test.
     *
     * @return array<string,mixed>|null
     */
    private function consumerShowtime(int $showtimeId, DateTimeImmutable $asOf): ?array
    {
        $app = $this->bootLegacyApp($this->pdo);
        try {
            return $app->make(PublicCatalogService::class)->bookableShowtime($showtimeId, $asOf);
        } finally {
            $this->releaseLegacyApp($app);
        }
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.u');
    }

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
 * Mô phỏng lỗi xác nhận ở TẦNG CLIENT — ví dụ TCP đứt sau khi server đã nhận
 * và ghi WAL. KHÔNG phải lỗi commit của server. `PDO::commit()` trả `bool`,
 * subclass được phép đổi hành vi: gọi `parent::commit()` thật rồi ném
 * `PDOException` ⇒ server đã commit xong, client không biết.
 *
 * KHÔNG thêm interface hay nhánh nghiệp vụ nào vào production code chỉ để test:
 * `Database` đã cho phép inject PDO nên seam nằm hoàn toàn ở test.
 */
final class CreatorCommitSucceedsThenLosesAckPdo extends PDO
{
    /** Commit thật đã thành công ở server. */
    public bool $realCommitSucceeded = false;

    /** Số lần creator gọi `commit()`. */
    public int $commitAttempts = 0;

    /** Id INSERT trả về — giữ lại để test đối chiếu sau khi mất xác nhận. */
    public int $showtimeIdFromInsert = 0;

    #[\ReturnTypeWillChange]
    public function commit(): bool
    {
        $this->commitAttempts++;

        // Đọc id NGAY TRƯỚC commit: sau khi commit() ném lỗi thì connection
        // không còn đáng tin để hỏi thêm.
        $this->showtimeIdFromInsert = (int) $this->lastInsertId();

        // Commit thật: server ghi xong, transaction kết thúc.
        parent::commit();
        $this->realCommitSucceeded = true;

        // Client mất xác nhận — ném lỗi như mạng đứt sau khi server đã nhận.
        throw new PDOException('simulated lost commit acknowledgement');
    }
}