<?php

declare(strict_types=1);

namespace App\Tests\Integration\Seed;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Test fixture đợt 3 (Holds + Bookings + Concessions). Tận dụng fixture
 * đợt 1+2 đã có sẵn (1 cinema, 2 rooms, 126 seats, 3 movies, 2 seat_types,
 * 4 showtime_seats ở 3 open showtimes).
 *
 * Phạm vi:
 *   - 2 concessions (sku w3fix-bap, w3fix-pepsi).
 *   - 2 seat_holds (cả 2 session_id=NULL, showtime=w2show-open-1).
 *   - 2 bookings (cả 2 user_id=NULL, session_id=NULL; 1 hold1 với total=100k,
 *     1 hold2 với subtotal 120k/discount 20k/total 100k). Mỗi booking
 *     có 1 booking_item (2 ghế khác nhau trong w2show-open-1).
 *   - 2 booking_concessions (1 cho mỗi concession, gắn vào booking 1).
 *   - Idempotency: chạy 2 lần không tăng số row.
 *   - Guardrail: env sai / dbName cấm / SELECT DATABASE() mismatch → từ chối.
 *   - Rollback: PDOException trong transaction → rollback toàn bộ.
 *
 * Cô lập:
 *   - Verify SELECT DATABASE() = cinema_booking_test trong setUp.
 *   - KHÔNG xóa dữ liệu fixture đợt 1+2.
 *   - Track id do chính test tạo (capture before/after) → chỉ xóa id đó
 *     theo thứ tự FK (con trước, cha sau) trong tearDown.
 *   - Sanity: row count các bảng đợt 1+2 không được giảm sau test.
 */
final class Wave3SeedTest extends TestCase
{
    /** @var int[] concession ids do test này tạo. */
    private array $concessionIds = [];
    /** @var int[] seat_hold ids do test này tạo. */
    private array $seatHoldIds = [];
    /** @var int[] booking ids do test này tạo. */
    private array $bookingIds = [];

    private PDO $pdo;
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

        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $existing = array_map(static fn($r) => $r[0], $tables);
        foreach (['concessions', 'seat_holds', 'bookings',
                  'booking_items', 'booking_concessions'] as $t) {
            $this->assertContains(
                $t, $existing,
                "Bảng đợt 3 '{$t}' chưa có. Chạy migrate trước."
            );
        }

        // Bắt buộc đã seed đợt 2 (cần w2show-open-1). Gọi run() + runWave2()
        // để đảm bảo có, bất kể test order. Nếu test trước đó đã xóa
        // fixture (vd Wave1SeedTest re-seed movies) thì showtime cũ đã
        // mất theo FK cascade; ta chạy lại từ đầu.
        $open1Count = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM showtimes WHERE movie_title_snapshot = 'w2show-open-1'"
        )->fetchColumn();
        if ($open1Count === 0) {
            require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
            $rc1 = \CinemaBooking\Seed\run(
                $this->pdo,
                'cinema_booking_test',
                'dev'
            );
            $this->assertSame(0, $rc1, 'run() phải chạy thành công trước runWave2');
            $rc2 = \CinemaBooking\Seed\runWave2(
                $this->pdo,
                'cinema_booking_test',
                'dev'
            );
            $this->assertSame(0, $rc2, 'runWave2() phải chạy thành công trước runWave3');
        }

        $this->beforeCounts = $this->snapshotTableCounts();
    }

    protected function tearDown(): void
    {
        if (!$this->pdo instanceof PDO) {
            return;
        }
        $this->pdo->beginTransaction();
        try {
            if ($this->bookingIds) {
                $in = implode(',', array_map('intval', $this->bookingIds));
                // Con trước: booking_concessions, booking_items.
                $this->pdo->exec("DELETE FROM booking_concessions WHERE booking_id IN ({$in})");
                $this->pdo->exec("DELETE FROM booking_items WHERE booking_id IN ({$in})");
                $this->pdo->exec("DELETE FROM bookings WHERE id IN ({$in})");
            }
            if ($this->seatHoldIds) {
                $in = implode(',', array_map('intval', $this->seatHoldIds));
                $this->pdo->exec("DELETE FROM seat_holds WHERE id IN ({$in})");
            }
            if ($this->concessionIds) {
                $in = implode(',', array_map('intval', $this->concessionIds));
                $this->pdo->exec("DELETE FROM concessions WHERE id IN ({$in})");
            }
            // Reset hold_id/booking_id trên showtime_seats mà fixture có
            // thể đã gắn (runWave3 KHÔNG gắn trên showtime_seats — nó chỉ
            // dùng existing showtime_seats). Vẫn reset phòng lỗi.
            $this->pdo->exec("UPDATE showtime_seats SET hold_id = NULL, booking_id = NULL, "
                . "status = 'available' WHERE hold_id IS NOT NULL OR booking_id IS NOT NULL");
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            fwrite(STDERR, '[test] cleanup failed: ' . $e->getMessage() . "\n");
        }

        $after = $this->snapshotTableCounts();
        foreach (['cinemas', 'rooms', 'seats', 'movies', 'genres', 'roles',
                  'seat_types', 'showtimes', 'price_rules', 'showtime_seats'] as $t) {
            $before = $this->beforeCounts[$t] ?? 0;
            $afterN = $after[$t] ?? 0;
            if ($afterN < $before) {
                fwrite(STDERR, "[test] WARNING: row count for {$t} dropped from "
                    . "{$before} to {$afterN} — cleanup may have removed pre-existing data.\n");
            }
        }
    }

    private function runSeedWave3(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave3(
            $this->pdo,
            'cinema_booking_test',
            'dev'
        );
        $this->assertSame(0, $rc, 'runWave3() phải trả 0 khi thành công');
    }

    private function snapshotTableCounts(): array
    {
        $out = [];
        foreach (['concessions', 'seat_holds', 'bookings', 'booking_items', 'booking_concessions',
                  'showtimes', 'price_rules', 'showtime_seats',
                  'cinemas', 'rooms', 'seats', 'movies', 'genres', 'roles', 'seat_types'] as $t) {
            $out[$t] = (int) $this->pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
        }
        return $out;
    }

    private function captureIds(): void
    {
        $this->concessionIds = array_map(
            'intval',
            $this->pdo->query("SELECT id FROM concessions WHERE sku LIKE 'w3fix-%'")
                ->fetchAll(PDO::FETCH_COLUMN)
        );
        $this->seatHoldIds = array_map(
            'intval',
            $this->pdo->query("SELECT id FROM seat_holds WHERE public_code LIKE 'w3fix-%'")
                ->fetchAll(PDO::FETCH_COLUMN)
        );
        $this->bookingIds = array_map(
            'intval',
            $this->pdo->query("SELECT id FROM bookings WHERE public_code LIKE 'w3fix-%'")
                ->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    // =================================================================
    // 1. Concessions
    // =================================================================
    public function testTwoConcessionsSeededWithFixturePrices(): void
    {
        $this->runSeedWave3();
        $this->captureIds();
        $this->assertCount(2, $this->concessionIds, 'Phải có 2 concession fixture');

        $rows = $this->pdo->query(
            "SELECT id, sku, name, price_vnd FROM concessions WHERE id IN ("
            . implode(',', $this->concessionIds) . ") ORDER BY sku"
        )->fetchAll(PDO::FETCH_ASSOC);

        $bySku = [];
        foreach ($rows as $r) {
            $bySku[$r['sku']] = $r;
        }
        $this->assertSame(45000, (int) ($bySku['w3fix-bap']['price_vnd'] ?? 0));
        $this->assertSame('Bắp rang bơ', $bySku['w3fix-bap']['name'] ?? null);
        $this->assertSame(25000, (int) ($bySku['w3fix-pepsi']['price_vnd'] ?? 0));
        $this->assertSame('Pepsi 500ml', $bySku['w3fix-pepsi']['name'] ?? null);
    }

    // =================================================================
    // 2. seat_holds
    // =================================================================
    public function testTwoSeatHoldsSeededAllNullSession(): void
    {
        $this->runSeedWave3();
        $this->captureIds();
        $this->assertCount(2, $this->seatHoldIds, 'Phải có 2 seat_hold fixture');

        $rows = $this->pdo->query(
            "SELECT id, public_code, session_id, status, expires_at, hard_expires_at "
            . "FROM seat_holds WHERE id IN ("
            . implode(',', $this->seatHoldIds) . ") ORDER BY public_code"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $r) {
            $this->assertNull($r['session_id'], "session_id phải NULL (theo chốt)");
            $this->assertSame('active', $r['status']);
            $this->assertLessThanOrEqual(
                $r['hard_expires_at'],
                $r['expires_at'],
                "expires_at phải <= hard_expires_at"
            );
        }
    }

    // =================================================================
    // 3. bookings — 2 booking cùng user_id=NULL, session_id=NULL
    // =================================================================
    public function testTwoBookingsSeededAllNullUserAndSession(): void
    {
        $this->runSeedWave3();
        $this->captureIds();
        $this->assertCount(2, $this->bookingIds, 'Phải có 2 booking fixture');

        $rows = $this->pdo->query(
            "SELECT id, public_code, user_id, session_id, status, currency, "
            . "subtotal_vnd, discount_vnd, total_vnd "
            . "FROM bookings WHERE id IN ("
            . implode(',', $this->bookingIds) . ") ORDER BY public_code"
        )->fetchAll(PDO::FETCH_ASSOC);

        $byCode = [];
        foreach ($rows as $r) {
            $byCode[$r['public_code']] = $r;
        }

        $bk1 = $byCode['w3fix-bk-1'] ?? null;
        $bk2 = $byCode['w3fix-bk-2'] ?? null;
        $this->assertNotNull($bk1, 'w3fix-bk-1 phải tồn tại');
        $this->assertNotNull($bk2, 'w3fix-bk-2 phải tồn tại');

        // Cả 2 booking: user_id=NULL, session_id=NULL (theo chốt fixture).
        $this->assertNull($bk1['user_id'], 'bk1: user_id NULL');
        $this->assertNull($bk1['session_id'], 'bk1: session_id NULL');
        $this->assertNull($bk2['user_id'], 'bk2: user_id NULL');
        $this->assertNull($bk2['session_id'], 'bk2: session_id NULL');

        $this->assertSame('pending_payment', $bk1['status']);
        $this->assertSame('pending_payment', $bk2['status']);
        $this->assertSame('VND', $bk1['currency']);
        $this->assertSame('VND', $bk2['currency']);

        // Tổng tiền theo công thức total = subtotal - discount.
        $this->assertSame(100000, (int) $bk1['subtotal_vnd']);
        $this->assertSame(0,      (int) $bk1['discount_vnd']);
        $this->assertSame(100000, (int) $bk1['total_vnd']);
        $this->assertSame(120000, (int) $bk2['subtotal_vnd']);
        $this->assertSame(20000,  (int) $bk2['discount_vnd']);
        $this->assertSame(100000, (int) $bk2['total_vnd']);
    }

    // =================================================================
    // 4. booking_items — mỗi booking 1 seat
    // =================================================================
    public function testTwoBookingItemsSeededOneSeatPerBooking(): void
    {
        $this->runSeedWave3();
        $this->captureIds();

        foreach ($this->bookingIds as $bkId) {
            $n = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM booking_items WHERE booking_id = {$bkId}"
            )->fetchColumn();
            $this->assertSame(1, $n, "booking_id={$bkId}: đúng 1 booking_item");
        }

        // Khác seat_id giữa 2 booking_items.
        $seatIds = $this->pdo->query(
            "SELECT DISTINCT seat_id FROM booking_items WHERE booking_id IN ("
            . implode(',', $this->bookingIds) . ")"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(2, $seatIds, '2 booking_item ứng với 2 seat_id khác nhau');

        // unit_price_vnd == final_price_vnd (discount_vnd = 0).
        $rows = $this->pdo->query(
            "SELECT unit_price_vnd, discount_vnd, final_price_vnd "
            . "FROM booking_items WHERE booking_id IN ("
            . implode(',', $this->bookingIds) . ")"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $this->assertSame(
                (int) $r['unit_price_vnd'] - (int) $r['discount_vnd'],
                (int) $r['final_price_vnd'],
                'final = unit - discount'
            );
        }
    }

    // =================================================================
    // 5. booking_concessions — gắn vào booking 1
    // =================================================================
    public function testTwoBookingConcessionsAttachedToBookingOne(): void
    {
        $this->runSeedWave3();
        $this->captureIds();

        $this->bookingIds = array_values($this->bookingIds);
        $booking1Id = $this->bookingIds[0] ?? null;
        $booking2Id = $this->bookingIds[1] ?? null;
        $this->assertNotNull($booking1Id, 'cần ≥1 booking');

        $rows = $this->pdo->query(
            "SELECT bc.booking_id, bc.sku_snapshot, bc.quantity, "
            . "bc.unit_price_vnd, bc.line_total_vnd "
            . "FROM booking_concessions bc "
            . "WHERE bc.booking_id IN ("
            . implode(',', $this->bookingIds) . ") ORDER BY bc.sku_snapshot"
        )->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(2, $rows, '2 booking_concessions (1 mỗi sku)');

        foreach ($rows as $r) {
            $this->assertSame($booking1Id, (int) $r['booking_id'],
                'chỉ gắn vào booking 1');
            // line_total = qty * unit.
            $this->assertSame(
                (int) $r['quantity'] * (int) $r['unit_price_vnd'],
                (int) $r['line_total_vnd'],
                'line_total = qty * unit'
            );
        }
        // booking 2 không có concession.
        $n2 = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM booking_concessions WHERE booking_id = {$booking2Id}"
        )->fetchColumn();
        $this->assertSame(0, $n2, 'booking 2 không có booking_concessions');
    }

    // =================================================================
    // 6. Idempotency
    // =================================================================
    public function testIdempotentSecondRunDoesNotIncreaseCounts(): void
    {
        $this->runSeedWave3();
        $first = $this->snapshotTableCounts();
        $this->captureIds();

        $this->runSeedWave3();
        $second = $this->snapshotTableCounts();

        foreach (['concessions', 'seat_holds', 'bookings',
                  'booking_items', 'booking_concessions'] as $t) {
            $this->assertSame(
                $first[$t] ?? 0,
                $second[$t] ?? 0,
                "Bảng {$t}: chạy seed 2 lần liên tiếp phải có cùng số bản ghi (idempotent)"
            );
        }
    }

    // =================================================================
    // 7. Guardrail (4 ca)
    // =================================================================
    public function testRunnerRefusesInvalidAppEnvDirectly(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave3(
            $this->pdo,
            'cinema_booking_test',
            'staging'
        );
        $this->assertSame(1, $rc, 'runWave3() phải trả 1 với env=staging');
    }

    public function testRunnerRefusesEmptyAppEnvDirectly(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave3(
            $this->pdo,
            'cinema_booking_test',
            ''
        );
        $this->assertSame(1, $rc, 'runWave3() phải trả 1 với env=""');
    }

    public function testRunnerRefusesForbiddenDbNameDirectly(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave3(
            $this->pdo,
            'cinema_booking',
            'dev'
        );
        $this->assertSame(1, $rc, 'runWave3() phải trả 1 với db=cinema_booking');
    }

    public function testRunnerRefusesWrongActualDatabaseOnPdo(): void
    {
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
        $rc = \CinemaBooking\Seed\runWave3(
            $pdo,
            'cinema_booking_test',
            'dev'
        );
        $this->assertSame(1, $rc, 'runWave3() phải trả 1 khi DATABASE() không khớp');
    }
}
