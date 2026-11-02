<?php

declare(strict_types=1);

namespace App\Tests\Integration\Seed;

use App\Tests\Integration\Auth\AuthFixtureTrait;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * @group integration
 *
 * Test fixture đợt 2 (Scheduling + Inventory). Tận dụng fixture đợt 1
 * (1 cinema, 2 rooms, 126 seats, 3 movies, 2 seat_types) đã có sẵn.
 *
 * Phạm vi:
 *   - 5 showtime mẫu (open1, open2 past-midnight, open3 vip, cancelled, closed).
 *   - 2 price_rule (1 per seat_type × format '2D', price_vnd fixture rõ ràng).
 *   - 4 showtime_seats (2 cho open1, 1 cho open2, 1 cho open3; cancelled/closed không seed).
 *   - Idempotency: chạy 2 lần không tăng số row.
 *   - Guardrail: env sai / dbName cấm / SELECT DATABASE() mismatch → từ chối.
 *
 * Cô lập:
 *   - setUp kiểm env verify + identity (gồm @@server_uuid) trước mọi DML; fixture
 *     đợt 1 kiểm theo khóa chính xác, thiếu thì fail, KHÔNG tự seed.
 *   - Fixture đợt 2 có thể đã có sẵn (runWave2 idempotent, không ghi lại row cũ).
 *     Chỉ row mang khóa fixture mà không có trong snapshot trước test mới thuộc
 *     test; inventory xét theo từng PK vì runner có thể thêm ghế vào suất có sẵn.
 *   - Snapshot và ownership đọc qua connection riêng nên chỉ thấy dữ liệu đã commit.
 *   - tearDown chỉ xóa row thuộc test theo PK, sau khi kiểm bảng phụ thuộc; sau đó
 *     3 bảng đợt 2 phải giống snapshot trước test theo từng row.
 *   - Giả định DB verify được dùng độc quyền trong lúc test chạy; không an toàn
 *     khi chạy song song với writer khác.
 */
final class Wave2SeedTest extends TestCase
{
    use AuthFixtureTrait;

    /** Khóa ổn định mà runWave2 dùng cho showtime (movie_title_snapshot). */
    private const FIXTURE_SHOWTIMES = [
        'open1' => 'w2show-open-1',
        'open2-past-midnight' => 'w2show-open-2-past-midnight',
        'open3-vip' => 'w2show-open-3-vip',
        'cancelled' => 'w2show-cancelled',
        'closed' => 'w2show-closed',
    ];
    private const FIXTURE_MOVIE_SLUGS = [
        'fixture-loc-phuong-2026',
        'fixture-ve-sau-cuoc-chien',
        'fixture-mat-vuong-hau',
    ];
    private const FIXTURE_SEAT_TYPES = ['standard', 'vip'];

    /** @var array<string, int> showtime id theo key fixture, chỉ dùng cho assertion. */
    private array $showtimeIds = [];
    /** @var array<string, int> price_rule id theo seat type, chỉ dùng cho assertion. */
    private array $priceRuleIds = [];

    private PDO $pdo;
    /** Connection chỉ đọc, autocommit: snapshot/ownership chỉ thấy dữ liệu đã commit. */
    private PDO $observer;
    private int $fixtureCinemaId = 0;

    private array $beforeCounts = [];
    /** @var array<string, array<int|string, array<string, mixed>>> 3 bảng đợt 2 theo PK, trước test. */
    private array $tablesBefore = [];
    /** Chỉ true khi setUp đã chụp xong baseline và xác nhận khóa fixture không trùng. */
    private bool $ownershipVerified = false;
    /** True khi trạng thái DB chưa xác định; tearDown không được chạy DML nữa. */
    private bool $cleanupBlocked = false;

    /** @var array<int, int> showtime do test tạo. */
    private array $ownedShowtimeIds = [];
    /** @var array<int, int> price_rule do test tạo. */
    private array $ownedPriceRuleIds = [];
    /** @var array<string, array{0:int,1:int}> showtime_seats do test tạo, key "showtime_id:seat_id". */
    private array $ownedSeats = [];

    protected function setUp(): void
    {
        // Kiểm env trước khi kết nối, không cho dùng giá trị fallback.
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('db', getenv('CINEMA_DB_HOST'));
        $this->assertSame('3306', getenv('CINEMA_DB_PORT'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();
        $this->pdo = $this->authPdo();

        $this->observer = new PDO(
            sprintf(
                'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
                getenv('CINEMA_DB_HOST'),
                getenv('CINEMA_DB_PORT')
            ),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->assertSame(
            ['cinema_booking_test', 'cinema_app@%', getenv('CINEMA_VERIFY_SERVER_UUID')],
            array_values($this->observer->query(
                'SELECT DATABASE(), CURRENT_USER(), @@server_uuid'
            )->fetch(PDO::FETCH_NUM)),
            'Connection quan sát phải trỏ cùng verify server/database.'
        );

        // Bắt buộc đã có schema đợt 2 và các bảng tham chiếu tới nó (nếu chưa, fail-loud sớm).
        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $existing = array_map(static fn($r) => $r[0], $tables);
        foreach (['showtimes', 'price_rules', 'showtime_seats', 'seat_holds', 'bookings', 'booking_items'] as $t) {
            $this->assertContains(
                $t,
                $existing,
                "Bảng '{$t}' chưa có. Chạy migrate trước."
            );
        }

        $this->assertWave1Fixture();

        $this->tablesBefore = $this->snapshotTables();
        $this->beforeCounts = $this->snapshotTableCounts();
        // Khóa fixture trùng thì không phân biệt được row nào do test tạo.
        foreach ($this->fixtureShowtimeIdsByTitle() as $title => $ids) {
            $this->assertCount(1, $ids, "Có nhiều showtime '{$title}'; xác minh và dọn thủ công rồi chạy lại.");
        }
        foreach ($this->fixturePriceRuleIdsBySeatType() as $code => $ids) {
            $this->assertCount(1, $ids, "Có nhiều price_rule fixture cho '{$code}'; xác minh và dọn thủ công rồi chạy lại.");
        }
        $this->ownershipVerified = true;
    }

    protected function tearDown(): void
    {
        if (!$this->ownershipVerified || $this->cleanupBlocked) {
            return;
        }

        // Gom lỗi để lỗi gốc không bị che; PHPUnit vẫn giữ lỗi của test khi tearDown fail.
        $errors = [];

        $rollbackError = $this->rollbackIfOpen($this->pdo);
        if ($rollbackError !== null) {
            $this->cleanupBlocked = true;
            $this->fail('Không xác nhận được rollback, đã bỏ qua cleanup: ' . $rollbackError . $this->describeOwned() . '.');
        }

        $cleanupError = $this->deleteOwnedFixture();
        if ($cleanupError !== null) {
            $errors[] = 'Cleanup fixture đợt 2 chưa hoàn tất (' . $cleanupError . ')' . $this->describeOwned();
        }

        // Commit/rollback không xác định: không đọc tiếp để kết luận gì.
        if (!$this->cleanupBlocked) {
            try {
                $tablesAfter = $this->snapshotTables();
                foreach ($this->tablesBefore as $table => $rows) {
                    if ($tablesAfter[$table] !== $rows) {
                        $errors[] = "Regression {$table}: " . $this->describeRowDiff($rows, $tablesAfter[$table]);
                    }
                }
                $countsAfter = $this->snapshotTableCounts();
                if ($countsAfter !== $this->beforeCounts) {
                    $errors[] = 'Số row thay đổi: ' . json_encode(array_diff_assoc($countsAfter, $this->beforeCounts))
                        . ' (trước: ' . json_encode(array_intersect_key($this->beforeCounts, array_diff_assoc($countsAfter, $this->beforeCounts))) . ')';
                }
            } catch (Throwable $e) {
                $errors[] = 'Không chụp được snapshot sau test: ' . get_class($e) . ': ' . $e->getMessage();
            }
        }

        if ($errors !== [] || $this->cleanupBlocked) {
            $this->fail(implode(' | ', $errors ?: ['Trạng thái transaction không xác định' . $this->describeOwned()]) . '.');
        }
    }

    // =================================================================
    // Helper
    // =================================================================

    /** Fixture đợt 1 theo đúng khóa runWave2 tra cứu; chỉ đọc. */
    private function assertWave1Fixture(): void
    {
        $cinemaIds = $this->pdo->query(
            "SELECT id FROM cinemas WHERE code = 'FIXTURE-CINEMA'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(1, $cinemaIds, 'Cần đúng một cinema FIXTURE-CINEMA (seed đợt 1 có phê duyệt trước khi chạy test).');
        $this->fixtureCinemaId = (int) $cinemaIds[0];

        $rooms = $this->pdo->query(
            "SELECT code, id FROM rooms WHERE cinema_id = {$this->fixtureCinemaId} AND code IN ('R1', 'R2') ORDER BY code"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame(['R1', 'R2'], array_keys($rooms), 'Cần phòng R1 và R2 của FIXTURE-CINEMA.');

        $slugs = "'" . implode("','", self::FIXTURE_MOVIE_SLUGS) . "'";
        $this->assertSame(
            3,
            (int) $this->pdo->query("SELECT COUNT(*) FROM movies WHERE slug IN ({$slugs})")->fetchColumn(),
            'Cần đủ 3 movie fixture đợt 1.'
        );
        $this->assertSame(
            self::FIXTURE_SEAT_TYPES,
            $this->pdo->query(
                "SELECT code FROM seat_types WHERE code IN ('standard', 'vip') ORDER BY code"
            )->fetchAll(PDO::FETCH_COLUMN),
            'Cần seat_type standard và vip.'
        );

        // runWave2 lấy 3 ghế đầu R1 (open1, open2) và ghế vip đầu tiên của R2 (open3).
        $this->assertGreaterThanOrEqual(
            3,
            (int) $this->pdo->query("SELECT COUNT(*) FROM seats WHERE room_id = " . (int) $rooms['R1'])->fetchColumn(),
            'R1 cần ≥3 ghế cho fixture đợt 2.'
        );
        $this->assertGreaterThanOrEqual(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM seats s JOIN seat_types st ON st.id = s.seat_type_id
                  WHERE s.room_id = " . (int) $rooms['R2'] . " AND st.code = 'vip'"
            )->fetchColumn(),
            'R2 cần ≥1 ghế vip cho fixture đợt 2.'
        );
    }

    private function runSeedWave2(): void
    {
        $rc = $this->callRunner($this->pdo, 'cinema_booking_test', 'dev');
        $this->assertSame(
            0,
            $rc,
            'runWave2() phải trả 0 khi thành công'
        );

        // inTransaction() = false không chứng minh server đã commit; connection riêng
        // phải thấy đủ fixture trước khi assertion nghiệp vụ đọc dữ liệu.
        $titles = $this->fixtureShowtimeIdsByTitle();
        $rules = $this->fixturePriceRuleIdsBySeatType();
        if (count($titles) !== count(self::FIXTURE_SHOWTIMES) || count($rules) !== count(self::FIXTURE_SEAT_TYPES)) {
            $this->cleanupBlocked = true;
            $this->fail(sprintf(
                'runWave2() trả 0 nhưng connection riêng chỉ thấy %d showtime, %d price_rule fixture; '
                . 'kết quả commit không xác định, không cleanup/retry%s.',
                count($titles),
                count($rules),
                $this->describeOwned()
            ));
        }
    }

    /**
     * Mọi lời gọi runWave2 đi qua đây để không để lại transaction mở và ghi nhận
     * ownership ngay sau mỗi lần chạy (kể cả khi assertion sau đó fail).
     */
    private function callRunner(PDO $pdo, string $dbName, string $appEnv): int
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = null;
        $runnerError = null;
        try {
            $rc = \CinemaBooking\Seed\runWave2($pdo, $dbName, $appEnv);
        } catch (Throwable $e) {
            $runnerError = $e;
        }
        $result = $runnerError === null
            ? "trả {$rc}"
            : 'ném ' . get_class($runnerError) . ': ' . $runnerError->getMessage();

        // runWave2 chỉ rollback khi PDOException; RuntimeException để lại transaction mở.
        if ($pdo->inTransaction()) {
            $rollbackError = $this->rollbackIfOpen($pdo);
            if ($rollbackError === null) {
                $captureError = $this->captureOwnershipOrBlock();
                $state = 'đã rollback' . ($captureError === null ? '' : '; ghi nhận ownership: ' . $captureError);
            } else {
                $this->cleanupBlocked = true;
                $state = 'rollback: ' . $rollbackError;
            }
            $this->fail(sprintf(
                'runWave2() %s nhưng transaction vẫn mở (%s)%s.',
                $result,
                $state,
                $this->describeOwned()
            ));
        }
        // Ném khi transaction đã đóng (vd rollBack lỗi sau commit lỗi): không biết commit ra sao.
        if ($runnerError !== null) {
            $this->cleanupBlocked = true;
            $this->fail("runWave2() {$result}; kết quả commit không xác định, không cleanup/retry.");
        }

        $captureError = $this->captureOwnershipOrBlock();
        if ($captureError !== null) {
            $this->fail("runWave2() {$result} nhưng không ghi nhận được ownership: {$captureError}.");
        }
        return $rc;
    }

    private function captureOwnershipOrBlock(): ?string
    {
        try {
            $this->captureOwnership();
            return null;
        } catch (Throwable $e) {
            $this->cleanupBlocked = true;
            return get_class($e) . ': ' . $e->getMessage();
        }
    }

    /**
     * Row thuộc test = mang khóa fixture và không có trong snapshot trước test. Cộng dồn
     * qua các lần chạy runner; inventory xét từng PK, kể cả ghế thêm vào suất có sẵn.
     */
    private function captureOwnership(): void
    {
        $fixtureShowtimeIds = [];
        foreach ($this->fixtureShowtimeIdsByTitle() as $ids) {
            foreach ($ids as $id) {
                $fixtureShowtimeIds[] = $id;
                if (!isset($this->tablesBefore['showtimes'][$id])) {
                    $this->ownedShowtimeIds[$id] = $id;
                }
            }
        }
        foreach ($this->fixturePriceRuleIdsBySeatType() as $ids) {
            foreach ($ids as $id) {
                if (!isset($this->tablesBefore['price_rules'][$id])) {
                    $this->ownedPriceRuleIds[$id] = $id;
                }
            }
        }
        if ($fixtureShowtimeIds === []) {
            return;
        }
        $seats = $this->observer->query(
            'SELECT showtime_id, seat_id FROM showtime_seats WHERE showtime_id IN ('
            . implode(',', $fixtureShowtimeIds) . ')'
        )->fetchAll(PDO::FETCH_NUM);
        foreach ($seats as [$showtimeId, $seatId]) {
            $key = $showtimeId . ':' . $seatId;
            if (!isset($this->tablesBefore['showtime_seats'][$key])) {
                $this->ownedSeats[$key] = [(int) $showtimeId, (int) $seatId];
            }
        }
    }

    /** Trả null khi không có gì để dọn hoặc đã dọn xong; ngược lại mô tả lỗi. */
    private function deleteOwnedFixture(): ?string
    {
        if ($this->ownedSeats === [] && $this->ownedShowtimeIds === [] && $this->ownedPriceRuleIds === []) {
            return null;
        }
        $titles = $this->fixtureTitlesSql();
        $showtimes = implode(',', $this->ownedShowtimeIds ?: [0]);

        $commitAttempted = false;
        try {
            $this->pdo->beginTransaction();

            $seatRow = $this->pdo->prepare(
                'SELECT status, hold_id, booking_id FROM showtime_seats WHERE showtime_id = ? AND seat_id = ? FOR UPDATE'
            );
            $seatItems = $this->pdo->prepare(
                'SELECT COUNT(*) FROM booking_items WHERE showtime_id = ? AND seat_id = ?'
            );
            foreach ($this->ownedSeats as $key => [$showtimeId, $seatId]) {
                $seatRow->execute([$showtimeId, $seatId]);
                $row = $seatRow->fetch(PDO::FETCH_ASSOC);
                if ($row === false || $row['status'] !== 'available' || $row['hold_id'] !== null || $row['booking_id'] !== null) {
                    throw new RuntimeException("ghế {$key} không còn ở trạng thái available do runner tạo: " . json_encode($row));
                }
                $seatItems->execute([$showtimeId, $seatId]);
                if ((int) $seatItems->fetchColumn() !== 0) {
                    throw new RuntimeException("có booking_items tham chiếu ghế {$key}");
                }
            }

            $foreignRefs = [
                'seat_holds' => "SELECT COUNT(*) FROM seat_holds WHERE showtime_id IN ({$showtimes})",
                'bookings' => "SELECT COUNT(*) FROM bookings WHERE showtime_id IN ({$showtimes})",
            ];
            foreach ($foreignRefs as $label => $sql) {
                if ((int) $this->pdo->query($sql)->fetchColumn() !== 0) {
                    throw new RuntimeException("có {$label} tham chiếu tới showtime do test tạo");
                }
            }
            $inventory = $this->pdo->query(
                "SELECT showtime_id, seat_id FROM showtime_seats WHERE showtime_id IN ({$showtimes})"
            )->fetchAll(PDO::FETCH_NUM);
            foreach ($inventory as [$showtimeId, $seatId]) {
                if (!isset($this->ownedSeats[$showtimeId . ':' . $seatId])) {
                    throw new RuntimeException("ghế {$showtimeId}:{$seatId} ngoài fixture thuộc showtime do test tạo");
                }
            }

            // Con trước: showtime_seats → showtimes → price_rules (không bảng nào tham chiếu price_rules).
            $deleteSeat = $this->pdo->prepare(
                "DELETE FROM showtime_seats
                  WHERE showtime_id = ? AND seat_id = ?
                    AND status = 'available' AND hold_id IS NULL AND booking_id IS NULL"
            );
            foreach ($this->ownedSeats as $key => [$showtimeId, $seatId]) {
                $deleteSeat->execute([$showtimeId, $seatId]);
                if ($deleteSeat->rowCount() !== 1) {
                    throw new RuntimeException("DELETE ghế {$key} ảnh hưởng {$deleteSeat->rowCount()} row");
                }
            }
            $deleteShowtime = $this->pdo->prepare(
                "DELETE FROM showtimes WHERE id = ? AND movie_title_snapshot IN ({$titles})"
            );
            foreach ($this->ownedShowtimeIds as $id) {
                $deleteShowtime->execute([$id]);
                if ($deleteShowtime->rowCount() !== 1) {
                    throw new RuntimeException("DELETE showtime {$id} ảnh hưởng {$deleteShowtime->rowCount()} row");
                }
            }
            $deleteRule = $this->pdo->prepare(
                "DELETE pr FROM price_rules pr JOIN seat_types st ON st.id = pr.seat_type_id
                  WHERE pr.id = ? AND pr.cinema_id = ? AND pr.format = '2D' AND pr.valid_from IS NULL
                    AND st.code IN ('standard', 'vip')"
            );
            foreach ($this->ownedPriceRuleIds as $id) {
                $deleteRule->execute([$id, $this->fixtureCinemaId]);
                if ($deleteRule->rowCount() !== 1) {
                    throw new RuntimeException("DELETE price_rule {$id} ảnh hưởng {$deleteRule->rowCount()} row");
                }
            }

            $commitAttempted = true;
            if ($this->pdo->commit() !== true || $this->pdo->inTransaction()) {
                throw new RuntimeException('commit() không xác nhận được.');
            }
        } catch (Throwable $e) {
            return $this->describeCleanupFailure($e, $commitAttempted);
        }
        $this->ownedSeats = [];
        $this->ownedShowtimeIds = [];
        $this->ownedPriceRuleIds = [];
        return null;
    }

    /**
     * Ghi lại lỗi cleanup. Chỉ chặn DML tiếp theo khi trạng thái không xác định: commit đã gửi
     * (không rollback/retry) hoặc rollback không được xác nhận.
     */
    private function describeCleanupFailure(Throwable $e, bool $commitAttempted): string
    {
        $message = get_class($e) . ': ' . $e->getMessage();
        if ($commitAttempted) {
            $this->cleanupBlocked = true;
            return $message . ' | kết quả commit không xác định, không rollback/retry';
        }
        $rollbackError = $this->rollbackIfOpen($this->pdo);
        if ($rollbackError !== null) {
            $this->cleanupBlocked = true;
            return $message . ' | rollback: ' . $rollbackError;
        }
        return $message . ' | đã rollback';
    }

    private function rollbackIfOpen(PDO $pdo): ?string
    {
        try {
            if (!$pdo->inTransaction()) {
                return null;
            }
            if ($pdo->rollBack() !== true) {
                return 'rollBack() trả về false.';
            }
            return $pdo->inTransaction() ? 'Transaction vẫn mở sau rollBack().' : null;
        } catch (Throwable $e) {
            return get_class($e) . ': ' . $e->getMessage();
        }
    }

    private function describeOwned(): string
    {
        if ($this->ownedSeats === [] && $this->ownedShowtimeIds === [] && $this->ownedPriceRuleIds === []) {
            return '';
        }
        return sprintf(
            '; row do test tạo còn theo dõi: showtime_seats=[%s] showtimes=[%s] price_rules=[%s]',
            implode(',', array_keys($this->ownedSeats)),
            implode(',', $this->ownedShowtimeIds),
            implode(',', $this->ownedPriceRuleIds)
        );
    }

    /**
     * @param array<int|string,array<string,mixed>> $before
     * @param array<int|string,array<string,mixed>> $after
     */
    private function describeRowDiff(array $before, array $after): string
    {
        $changes = [];
        foreach ($before as $key => $row) {
            if (!array_key_exists($key, $after)) {
                $changes[] = "{$key} bị xóa";
            } elseif ($after[$key] !== $row) {
                $changes[] = "{$key} " . json_encode($row) . ' → ' . json_encode($after[$key]);
            }
        }
        foreach (array_keys(array_diff_key($after, $before)) as $key) {
            $changes[] = "{$key} mới";
        }
        return implode('; ', array_slice($changes, 0, 10)) . (count($changes) > 10 ? '; …' : '');
    }

    /** @return array<string, array<int|string, array<string, mixed>>> toàn bộ row 3 bảng đợt 2 theo PK. */
    private function snapshotTables(): array
    {
        $out = ['showtimes' => [], 'price_rules' => [], 'showtime_seats' => []];
        foreach ($this->observer->query('SELECT * FROM showtimes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out['showtimes'][$row['id']] = $row;
        }
        foreach ($this->observer->query('SELECT * FROM price_rules ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out['price_rules'][$row['id']] = $row;
        }
        $inventory = $this->observer->query(
            'SELECT * FROM showtime_seats ORDER BY showtime_id, seat_id'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($inventory as $row) {
            $out['showtime_seats'][$row['showtime_id'] . ':' . $row['seat_id']] = $row;
        }
        return $out;
    }

    private function snapshotTableCounts(): array
    {
        $out = [];
        foreach (['showtimes', 'price_rules', 'showtime_seats', 'seat_holds', 'bookings', 'booking_items',
                  'cinemas', 'rooms', 'seats', 'movies', 'genres', 'roles', 'seat_types']
                 as $t) {
            $out[$t] = (int) $this->observer->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
        }
        return $out;
    }

    /** Danh sách title fixture cho mệnh đề IN (hằng số, không có input ngoài). */
    private function fixtureTitlesSql(): string
    {
        return "'" . implode("','", self::FIXTURE_SHOWTIMES) . "'";
    }

    /** @return array<string, list<int>> id showtime theo title fixture (chỉ title đang tồn tại). */
    private function fixtureShowtimeIdsByTitle(): array
    {
        $out = [];
        $rows = $this->observer->query(
            'SELECT id, movie_title_snapshot FROM showtimes WHERE movie_title_snapshot IN ('
            . $this->fixtureTitlesSql() . ') ORDER BY id'
        )->fetchAll(PDO::FETCH_NUM);
        foreach ($rows as [$id, $title]) {
            $out[$title][] = (int) $id;
        }
        return $out;
    }

    /** @return array<string, list<int>> id price_rule theo seat type, đúng khóa NOT EXISTS của runWave2. */
    private function fixturePriceRuleIdsBySeatType(): array
    {
        $stmt = $this->observer->prepare(
            "SELECT pr.id, st.code FROM price_rules pr JOIN seat_types st ON st.id = pr.seat_type_id
              WHERE pr.cinema_id = ? AND st.code IN ('standard', 'vip')
                AND pr.format = '2D' AND pr.valid_from IS NULL
              ORDER BY pr.id"
        );
        $stmt->execute([$this->fixtureCinemaId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $code]) {
            $out[$code][] = (int) $id;
        }
        return $out;
    }

    private function captureShowtimeIds(): void
    {
        $ids = [];
        $byTitle = $this->fixtureShowtimeIdsByTitle();
        foreach (self::FIXTURE_SHOWTIMES as $key => $title) {
            if (isset($byTitle[$title])) {
                $ids[$key] = $byTitle[$title][0];
            }
        }
        $this->showtimeIds = $ids;
    }

    private function capturePriceRuleIds(): void
    {
        $ids = [];
        foreach ($this->fixturePriceRuleIdsBySeatType() as $code => $ruleIds) {
            $ids[$code . '-2d'] = $ruleIds[0];
        }
        $this->priceRuleIds = $ids;
    }

    // =================================================================
    // 1. Showtimes
    // =================================================================
    public function testFourShowtimesSeededWithCorrectStatuses(): void
    {
        $this->runSeedWave2();
        $this->captureShowtimeIds();
        // 5 showtimes fixture: open1, open2, open3 (R2/vip), cancelled, closed.
        $this->assertCount(5, $this->showtimeIds, 'Phải có 5 showtime fixture');

        $rows = $this->pdo->query(
            "SELECT movie_title_snapshot, status FROM showtimes "
            . "WHERE movie_title_snapshot IN (" . $this->fixtureTitlesSql() . ") ORDER BY movie_title_snapshot"
        )->fetchAll(PDO::FETCH_ASSOC);

        $byTitle = [];
        foreach ($rows as $r) {
            $byTitle[$r['movie_title_snapshot']] = $r['status'];
        }
        $this->assertSame('open',      $byTitle['w2show-open-1'] ?? null);
        $this->assertSame('open',      $byTitle['w2show-open-2-past-midnight'] ?? null);
        $this->assertSame('open',      $byTitle['w2show-open-3-vip'] ?? null);
        $this->assertSame('cancelled', $byTitle['w2show-cancelled'] ?? null);
        $this->assertSame('closed',    $byTitle['w2show-closed'] ?? null);
    }

    public function testOpenShowtimeHasSalesWindowInFuture(): void
    {
        $this->runSeedWave2();
        $this->captureShowtimeIds();

        $row = $this->pdo->query(
            "SELECT starts_at, sales_close_at FROM showtimes "
            . "WHERE movie_title_snapshot = 'w2show-open-1'"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertNotNull($row['sales_close_at']);
        $this->assertLessThan(
            $row['starts_at'],
            $row['sales_close_at'],
            'open1: sales_close_at phải < starts_at'
        );
    }

    public function testCancelledShowtimeHasNullSalesFields(): void
    {
        $this->runSeedWave2();
        $this->captureShowtimeIds();

        $row = $this->pdo->query(
            "SELECT sales_open_at, sales_close_at FROM showtimes "
            . "WHERE movie_title_snapshot = 'w2show-cancelled'"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertNull($row['sales_open_at']);
        $this->assertNull($row['sales_close_at']);
    }

    public function testClosedShowtimeIsInPast(): void
    {
        $this->runSeedWave2();
        $this->captureShowtimeIds();

        $row = $this->pdo->query(
            "SELECT starts_at, sales_close_at FROM showtimes "
            . "WHERE movie_title_snapshot = 'w2show-closed'"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertLessThanOrEqual(
            date('Y-m-d H:i:s'),
            (string) $row['starts_at'],
            'closed: starts_at phải ở quá khứ hoặc hiện tại'
        );
        $this->assertLessThan(
            $row['starts_at'],
            $row['sales_close_at'],
            'closed: sales_close_at phải < starts_at'
        );
    }

    // =================================================================
    // 2. Price rules
    // =================================================================
    public function testTwoPriceRulesSeededWithFixturePrices(): void
    {
        $this->runSeedWave2();
        $this->capturePriceRuleIds();
        $this->assertCount(2, $this->priceRuleIds, 'Phải có 2 price_rule fixture');

        $rows = $this->pdo->query(
            "SELECT pr.id, pr.price_vnd, pr.format, st.code AS seat_type_code "
            . "FROM price_rules pr JOIN seat_types st ON st.id = pr.seat_type_id "
            . "WHERE pr.id IN (" . implode(',', $this->priceRuleIds) . ") "
            . "ORDER BY st.code"
        )->fetchAll(PDO::FETCH_ASSOC);

        $byType = [];
        foreach ($rows as $r) {
            $byType[$r['seat_type_code']] = $r;
        }
        $this->assertSame(75000,  (int) ($byType['standard']['price_vnd'] ?? 0));
        $this->assertSame(120000, (int) ($byType['vip']['price_vnd']      ?? 0));
        $this->assertSame('2D', $byType['standard']['format'] ?? null);
        $this->assertSame('2D', $byType['vip']['format']      ?? null);
    }

    // =================================================================
    // 3. showtime_seats
    // =================================================================
    public function testShowtimeSeatsSeededOnlyForOpenShowtimes(): void
    {
        $this->runSeedWave2();
        $this->captureShowtimeIds();

        // open1 phải có 2 ghế; open2 + open3 mỗi suất 1 ghế; cancelled/closed 0 ghế.
        $count = function (string $key): int {
            $id = $this->showtimeIds[$key] ?? null;
            $this->assertNotNull($id, "showtime id for {$key} phải tồn tại");
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM showtime_seats WHERE showtime_id = :id');
            $stmt->execute([':id' => $id]);
            return (int) $stmt->fetchColumn();
        };
        $this->assertSame(2, $count('open1'), 'open1: 2 ghế');
        $this->assertSame(1, $count('open2-past-midnight'), 'open2: 1 ghế');
        $this->assertSame(1, $count('open3-vip'), 'open3: 1 ghế');
        $this->assertSame(0, $count('cancelled'), 'cancelled: 0 ghế');
        $this->assertSame(0, $count('closed'), 'closed: 0 ghế');
    }

    public function testShowtimeSeatsHaveFixturePriceVnd(): void
    {
        $this->runSeedWave2();
        $this->captureShowtimeIds();

        // Tất cả showtime_seats mới phải có price_vnd ∈ {75000, 120000}.
        $rows = $this->pdo->query(
            "SELECT DISTINCT ss.price_vnd FROM showtime_seats ss "
            . "JOIN showtimes s ON s.id = ss.showtime_id "
            . "WHERE s.movie_title_snapshot IN (" . $this->fixtureTitlesSql() . ")"
        )->fetchAll(PDO::FETCH_COLUMN);
        sort($rows);
        $rows = array_map('intval', $rows);
        $this->assertSame([75000, 120000], $rows);
    }

    public function testShowtimeSeatsStatusAllAvailable(): void
    {
        $this->runSeedWave2();
        $this->captureShowtimeIds();

        $rows = $this->pdo->query(
            "SELECT ss.status FROM showtime_seats ss "
            . "JOIN showtimes s ON s.id = ss.showtime_id "
            . "WHERE s.movie_title_snapshot IN (" . $this->fixtureTitlesSql() . ")"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertNotEmpty($rows);
        foreach ($rows as $r) {
            $this->assertSame('available', $r);
        }
    }

    // =================================================================
    // 4. Idempotency
    // =================================================================
    public function testIdempotentSecondRunDoesNotIncreaseCounts(): void
    {
        $this->runSeedWave2();
        $first = $this->snapshotTableCounts();
        $this->captureShowtimeIds();
        $this->capturePriceRuleIds();

        $this->runSeedWave2();
        $second = $this->snapshotTableCounts();

        foreach (['showtimes', 'price_rules', 'showtime_seats'] as $t) {
            $this->assertSame(
                $first[$t] ?? 0,
                $second[$t] ?? 0,
                "Bảng {$t}: chạy seed 2 lần liên tiếp phải có cùng số bản ghi (idempotent)"
            );
        }
    }

    // =================================================================
    // 5. Guardrail (4 ca tương tự Wave1SeedTest)
    // =================================================================
    public function testRunnerRefusesInvalidAppEnvDirectly(): void
    {
        $rc = $this->callRunner(
            $this->pdo,
            'cinema_booking_test',
            'staging'
        );
        $this->assertSame(1, $rc, 'runWave2() phải trả 1 với env=staging');
    }

    public function testRunnerRefusesEmptyAppEnvDirectly(): void
    {
        $rc = $this->callRunner(
            $this->pdo,
            'cinema_booking_test',
            ''
        );
        $this->assertSame(1, $rc, 'runWave2() phải trả 1 với env=""');
    }

    public function testRunnerRefusesForbiddenDbNameDirectly(): void
    {
        $rc = $this->callRunner(
            $this->pdo,
            'cinema_booking',
            'dev'
        );
        $this->assertSame(1, $rc, 'runWave2() phải trả 1 với db=cinema_booking');
    }

    public function testRunnerRefusesWrongActualDatabaseOnPdo(): void
    {
        // Mở PDO trỏ cinema_booking (dev) nhưng nói cinema_booking_test →
        // SELECT DATABASE() mismatch → từ chối.
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        $pdo = new PDO(
            $dsn,
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $rc = $this->callRunner(
            $pdo,
            'cinema_booking_test',
            'dev'
        );
        $this->assertSame(1, $rc, 'runWave2() phải trả 1 khi DATABASE() không khớp dbName');
    }
}
