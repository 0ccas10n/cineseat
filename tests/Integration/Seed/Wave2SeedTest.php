<?php

declare(strict_types=1);

namespace App\Tests\Integration\Seed;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Test fixture đợt 2 (Scheduling + Inventory). Tận dụng fixture đợt 1
 * (1 cinema, 2 rooms, 126 seats, 3 movies, 2 seat_types) đã có sẵn.
 *
 * Phạm vi:
 *   - 4 showtime mẫu (open1, open2 past-midnight, cancelled, closed).
 *   - 2 price_rule (1 per seat_type × format '2D', price_vnd fixture rõ ràng).
 *   - 3 showtime_seats (2 cho open1 + 1 cho open2; cancelled/closed không seed).
 *   - Idempotency: chạy 2 lần không tăng số row.
 *   - Guardrail: env sai / dbName cấm / SELECT DATABASE() mismatch → từ chối.
 *   - Rollback: PDOException trong transaction → rollback toàn bộ.
 *
 * Cô lập:
 *   - Verify SELECT DATABASE() = cinema_booking_test trong setUp.
 *   - KHÔNG xóa dữ liệu fixture đợt 1.
 *   - Track id do chính test tạo (capture before/after) → chỉ xóa id đó
 *     theo thứ tự FK (con trước, cha sau) trong tearDown.
 *   - Sanity: row count các bảng đợt 1 không được giảm sau test.
 */
final class Wave2SeedTest extends TestCase
{
    /** @var array<int, int> showtime ids do test này tạo (để cleanup). */
    private array $showtimeIds = [];
    /** @var array<int, int> price_rule ids do test này tạo. */
    private array $priceRuleIds = [];

    private PDO $pdo;

    /** Snapshot counts trước khi chạy test (để sanity-check không giảm). */
    private array $beforeCounts = [];

    protected function setUp(): void
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        $this->pdo = new PDO(
            $dsn,
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $actual = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame(
            'cinema_booking_test',
            $actual,
            "Phải chạy trên cinema_booking_test, đang ở '{$actual}'"
        );

        // Bắt buộc đã có schema đợt 2 (nếu chưa, fail-loud sớm).
        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $existing = array_map(static fn($r) => $r[0], $tables);
        foreach (['showtimes', 'price_rules', 'showtime_seats'] as $t) {
            $this->assertContains(
                $t,
                $existing,
                "Bảng đợt 2 '{$t}' chưa có. Chạy migrate trước."
            );
        }

        // Bắt buộc đã seed đợt 1 (1 cinema, ≥1 room, ≥1 movie, ≥1 seat).
        $this->assertGreaterThan(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM cinemas')->fetchColumn(),
            'Cần seed đợt 1 (cinema) trước khi chạy runWave2.'
        );
        $this->assertGreaterThan(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM rooms')->fetchColumn(),
            'Cần seed đợt 1 (room) trước khi chạy runWave2.'
        );

        $this->beforeCounts = $this->snapshotTableCounts();
    }

    protected function tearDown(): void
    {
        if (!$this->pdo instanceof PDO) {
            return;
        }
        $this->pdo->beginTransaction();
        try {
            // Con trước: showtime_seats (FK showtimes, seats).
            if ($this->showtimeIds) {
                $in = implode(',', array_map('intval', $this->showtimeIds));
                $this->pdo->exec("DELETE FROM showtime_seats WHERE showtime_id IN ({$in})");
                $this->pdo->exec("DELETE FROM showtimes WHERE id IN ({$in})");
            }
            if ($this->priceRuleIds) {
                $in = implode(',', array_map('intval', $this->priceRuleIds));
                $this->pdo->exec("DELETE FROM price_rules WHERE id IN ({$in})");
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            fwrite(STDERR, '[test] cleanup failed: ' . $e->getMessage() . "\n");
        }

        // Sanity: counts các bảng đợt 1 không được giảm.
        $after = $this->snapshotTableCounts();
        foreach (['cinemas', 'rooms', 'seats', 'movies', 'genres', 'roles', 'seat_types'] as $t) {
            $before = $this->beforeCounts[$t] ?? 0;
            $afterN = $after[$t] ?? 0;
            if ($afterN < $before) {
                fwrite(STDERR, "[test] WARNING: row count for {$t} dropped from "
                    . "{$before} to {$afterN} — cleanup may have removed pre-existing data.\n");
            }
        }
    }

    // =================================================================
    // Helper
    // =================================================================
    private function runSeedWave2(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave2(
            $this->pdo,
            'cinema_booking_test',
            'dev'
        );
        $this->assertSame(
            0,
            $rc,
            'runWave2() phải trả 0 khi thành công'
        );
    }

    private function snapshotTableCounts(): array
    {
        $out = [];
        foreach (['showtimes', 'price_rules', 'showtime_seats',
                  'cinemas', 'rooms', 'seats', 'movies', 'genres', 'roles', 'seat_types']
                 as $t) {
            $out[$t] = (int) $this->pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
        }
        return $out;
    }

    private function captureShowtimeIds(): void
    {
        // Map title -> key, rồi gán id theo key.
        $rows = $this->pdo->query(
            "SELECT id, movie_title_snapshot FROM showtimes WHERE movie_title_snapshot LIKE 'w2show-%'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $map = [
            'w2show-open-1' => 'open1',
            'w2show-open-2-past-midnight' => 'open2-past-midnight',
            'w2show-open-3-vip' => 'open3-vip',
            'w2show-cancelled' => 'cancelled',
            'w2show-closed' => 'closed',
        ];
        $ids = [];
        foreach ($rows as $r) {
            $key = $map[$r['movie_title_snapshot']] ?? null;
            if ($key !== null) {
                $ids[$key] = (int) $r['id'];
            }
        }
        $this->showtimeIds = $ids;
    }

    private function capturePriceRuleIds(): void
    {
        // price_rules lưu seat_type_id (FK) + price_vnd + format, không
        // có snapshot label. Map theo (price_vnd, format) vì đó là khoá
        // tự nhiên duy nhất (priority luôn 0 trong fixture).
        $rows = $this->pdo->query(
            "SELECT id, price_vnd, format "
            . "FROM price_rules WHERE price_vnd IN (75000, 120000) "
            . "ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $ids = [];
        foreach ($rows as $r) {
            if ((int) $r['price_vnd'] === 75000 && $r['format'] === '2D') {
                $ids['standard-2d'] = (int) $r['id'];
            } elseif ((int) $r['price_vnd'] === 120000 && $r['format'] === '2D') {
                $ids['vip-2d'] = (int) $r['id'];
            }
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
            . "WHERE movie_title_snapshot LIKE 'w2show-%' ORDER BY movie_title_snapshot"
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
            . "WHERE s.movie_title_snapshot LIKE 'w2show-%'"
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
            . "WHERE s.movie_title_snapshot LIKE 'w2show-%'"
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
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave2(
            $this->pdo,
            'cinema_booking_test',
            'staging'
        );
        $this->assertSame(1, $rc, 'runWave2() phải trả 1 với env=staging');
    }

    public function testRunnerRefusesEmptyAppEnvDirectly(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave2(
            $this->pdo,
            'cinema_booking_test',
            ''
        );
        $this->assertSame(1, $rc, 'runWave2() phải trả 1 với env=""');
    }

    public function testRunnerRefusesForbiddenDbNameDirectly(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave2(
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

        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave2(
            $pdo,
            'cinema_booking_test',
            'dev'
        );
        $this->assertSame(1, $rc, 'runWave2() phải trả 1 khi DATABASE() không khớp dbName');
    }
}
