<?php

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use App\Tests\Support\TestDatabase as Database;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Test tích hợp đợt 3 (Holds + Bookings + Concessions) trên cinema_booking_test.
 *
 * Phạm vi (theo docs/plans/2026-10-18-wave3-holds-bookings-concessions.md):
 * - 5 bảng nghiệp vụ: concessions, seat_holds, bookings, booking_items,
 *   booking_concessions.
 * - 2 composite FK trên showtime_seats (bổ sung đợt 3, hoãn từ đợt 2):
 *   fk_showtime_seats_hold(hold_id,showtime_id) → seat_holds(id,showtime_id)
 *   fk_showtime_seats_booking(booking_id,showtime_id) → bookings(id,showtime_id)
 * - 2 composite FK trên booking_items:
 *   fk_booking_items_booking_showtime(booking_id,showtime_id) → bookings(id,showtime_id)
 *   fk_booking_items_showtime_seat(showtime_id,seat_id) → showtime_seats(showtime_id,seat_id)
 * - 4 FK scalar: seat_holds→user_sessions/showtimes, bookings→users/sessions/showtimes/seat_holds,
 *   booking_concessions→bookings/concessions.
 * - 11 CHECK: status allowlist (3 bảng), expires_at <= hard_expires_at,
 *   currency VND, total_vnd = subtotal_vnd - discount_vnd, total_vnd >= 0,
 *   final_price_vnd = unit_price_vnd - discount_vnd, final >= 0,
 *   line_total_vnd = quantity * unit_price_vnd, line >= 0,
 *   quantity BETWEEN 1 AND 20, confirmed_payment_id ↔ status.
 * - UQ: concessions.sku, seat_holds.public_code, bookings.public_code,
 *   bookings.hold_id (nullable), booking_items(booking_id,seat_id),
 *   booking_items composite, booking_concessions(booking_id,concession_id).
 * - Sau đợt 1+2+3 = 20 bảng vật lý (19 nghiệp vụ + 1 metadata).
 *
 * Cô lập:
 * - Verify SELECT DATABASE() = cinema_booking_test trong setUp.
 * - Mọi DML chạy trong transaction, ROLLBACK trong finally.
 * - Dùng prefix 'w3test-' cho identifier tránh xung đột fixture.
 * - Tận dụng fixture đợt 1+2 (1 cinema, 2 rooms, 126 seats, 3 movies,
 *   2 seat_types, 4 showtime_seats ở open1+2+3).
 */
final class Wave3Test extends TestCase
{
    private const WAVE3_TABLES = [
        'concessions', 'seat_holds', 'bookings',
        'booking_items', 'booking_concessions',
    ];
    /**
     * Tổng bảng vật lý tối thiểu SAU đợt 3. Đợt 4 (payments/tickets/operations)
     * thêm 9 bảng nữa → 29; dùng assertGreaterThanOrEqual thay vì assertCount
     * để Wave 3 test vẫn xanh khi schema mở rộng. Vẫn giữ assertContains
     * cho 5 bảng đợt 3 + schema_migrations ở testWave3TablesAreSubsetAndTotalIs20.
     */
    private const EXPECTED_MIN_TOTAL_TABLES = 20; // 19 nghiệp vụ + 1 metadata

    private PDO $pdo;

    private int $cinemaId;
    private int $room1Id;
    private int $movieId;
    private int $seatTypeStandardId;
    private int $open1ShowtimeId;
    /** @var int[] 4 seat_id trong R1 thuộc showtime_seats của w2show-open-1/open-2/open-3. */
    private array $showtimeSeatIds = [];
    /** @var array<int,int> seat_id -> room_id */
    private array $showtimeSeatRoomIds = [];
    /** @var int[] 2 showtime id của open1+open2 (cho test FK). */
    private array $openShowtimeIds = [];

    protected function setUp(): void
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = 'cinema_booking_test';
        $this->pdo = (new Database($config))->pdo();

        $actual = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame(
            'cinema_booking_test',
            $actual,
            "Phải chạy trên cinema_booking_test, đang chạy trên '{$actual}'"
        );

        $this->requireWave3Schema();

        // Đảm bảo fixture đợt 1+2 đã sẵn sàng (cần w2show-open-1). Cùng
        // lý do như Wave3SeedTest: nếu test trước đó xóa + re-seed
        // fixture, showtime cũ mất theo FK cascade.
        $open1Count = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM showtimes WHERE movie_title_snapshot = 'w2show-open-1'"
        )->fetchColumn();
        if ($open1Count === 0) {
            require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
            $rc1 = \CinemaBooking\Seed\run(
                $this->pdo, 'cinema_booking_test', 'dev'
            );
            $this->assertSame(0, $rc1, 'run() phải chạy thành công');
            $rc2 = \CinemaBooking\Seed\runWave2(
                $this->pdo, 'cinema_booking_test', 'dev'
            );
            $this->assertSame(0, $rc2, 'runWave2() phải chạy thành công');
        }

        $this->cinemaId = $this->lookupId('cinemas', 'code', 'FIXTURE-CINEMA');
        $this->room1Id = $this->lookupId(
            'rooms', 'code', 'R1', 'cinema_id = ' . (int) $this->cinemaId
        );
        $this->movieId = $this->lookupId(
            'movies', 'slug', 'fixture-loc-phuong-2026'
        );
        $this->seatTypeStandardId = $this->lookupId(
            'seat_types', 'code', 'standard'
        );
        $this->open1ShowtimeId = (int) $this->pdo->query(
            "SELECT id FROM showtimes WHERE movie_title_snapshot = 'w2show-open-1'"
        )->fetchColumn();
        $this->assertGreaterThan(0, $this->open1ShowtimeId,
            'Cần có showtime w2show-open-1 từ seed đợt 2');

        // Lấy 2 showtime_seats từ w2show-open-1 để test composite FK.
        $rows = $this->pdo->query(
            "SELECT seat_id, room_id FROM showtime_seats "
            . "WHERE showtime_id = {$this->open1ShowtimeId} ORDER BY seat_id ASC LIMIT 2"
        )->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows, 'Cần ≥2 showtime_seats ở w2show-open-1');
        foreach ($rows as $r) {
            $this->showtimeSeatIds[] = (int) $r['seat_id'];
            $this->showtimeSeatRoomIds[(int) $r['seat_id']] = (int) $r['room_id'];
        }
    }

    private function lookupId(string $table, string $keyCol, string $keyVal, ?string $extraWhere = null): int
    {
        $where = "{$keyCol} = " . $this->pdo->quote($keyVal);
        if ($extraWhere !== null) {
            $where .= ' AND ' . $extraWhere;
        }
        $row = $this->pdo->query(
            "SELECT id FROM {$table} WHERE {$where} LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, "Không tìm thấy {$table} WHERE {$where}");
        return (int) $row['id'];
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function requireWave3Schema(): void
    {
        $rows = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $existing = array_map(static fn($r) => $r[0], $rows);
        foreach (self::WAVE3_TABLES as $t) {
            $this->assertContains(
                $t, $existing,
                "Bảng đợt 3 '{$t}' chưa có. Chạy 'php bin/migrate.php up' trước."
            );
        }
    }

    private function beginTransaction(): void
    {
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
        }
    }

    // ==============================================================
    // 1. Show tables — đợt 3 tập con + tổng 20
    // ==============================================================
    public function testWave3TablesAreSubsetAndTotalIsAtLeast20(): void
    {
        $rows = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $actual = array_map(static fn($r) => $r[0], $rows);
        sort($actual);

        // Đợt 3 tự chứa 5 bảng + schema_migrations; tổng 20. Đợt 4 thêm 9
        // bảng → 29. Test chỉ assert tối thiểu để không gãy khi schema mở
        // rộng; verify Wave 3 tables + schema_migrations phải có ở bên dưới.
        $this->assertGreaterThanOrEqual(
            self::EXPECTED_MIN_TOTAL_TABLES,
            count($actual),
            'Phải có ≥ ' . self::EXPECTED_MIN_TOTAL_TABLES . ' bảng vật lý '
            . '(đợt 1+2+3 = 20; đợt 4+ = 29). '
            . 'Actual: ' . implode(', ', $actual)
        );
        foreach (self::WAVE3_TABLES as $t) {
            $this->assertContains($t, $actual, "Bảng đợt 3 '{$t}' phải có");
        }
        $this->assertContains('schema_migrations', $actual);
    }

    // ==============================================================
    // 2. Composite FK mới trên showtime_seats (2 case)
    // ==============================================================
    public function testFailsWhenShowtimeSeatsHoldIdMissingInSeatHolds(): void
    {
        // showtime_seats.hold_id = 999999 với showtime_id hợp lệ → FK
        // composite (hold_id, showtime_id) → seat_holds(id, showtime_id) fail.
        $this->pdo->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "UPDATE showtime_seats SET hold_id = 999999 "
                . "WHERE showtime_id = {$this->open1ShowtimeId} AND seat_id = {$this->showtimeSeatIds[0]}"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenShowtimeSeatsBookingIdMissingInBookings(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "UPDATE showtime_seats SET booking_id = 999999 "
                . "WHERE showtime_id = {$this->open1ShowtimeId} AND seat_id = {$this->showtimeSeatIds[1]}"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 3. FK violations (8 case) — scalar FK + composite FK trên booking_items
    // ==============================================================
    public function testFailsWhenConcessionsHasDuplicateSku(): void
    {
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO concessions (sku, name, price_vnd) "
                . "VALUES ('w3test-conc-1', 'Concession 1', 10000)"
            );
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO concessions (sku, name, price_vnd) "
                . "VALUES ('w3test-conc-1', 'Dup', 20000)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenSeatHoldsSessionMissing(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO seat_holds (public_code, showtime_id, expires_at, hard_expires_at) "
                . "VALUES ('w3test-hold-sess', {$this->open1ShowtimeId}, "
                . "UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE, "
                . "UTC_TIMESTAMP(6) + INTERVAL 20 MINUTE)"
            );
            // Gắn session_id không tồn tại — UPDATE để test FK.
            $this->pdo->exec(
                "UPDATE seat_holds SET session_id = 999999 "
                . "WHERE public_code = 'w3test-hold-sess'"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingsUserMissing(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-user', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $this->pdo->exec(
                "UPDATE bookings SET user_id = 999999 WHERE public_code = 'w3test-bk-user'"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingItemsBookingMissing(): void
    {
        // FK composite (booking_id, showtime_id) → bookings(id, showtime_id).
        $this->pdo->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO booking_items (booking_id, showtime_id, seat_id, "
                . "seat_code_snapshot, seat_type_snapshot, ticket_type_snapshot, "
                . "unit_price_vnd, final_price_vnd) "
                . "VALUES (999999, {$this->open1ShowtimeId}, {$this->showtimeSeatIds[0]}, "
                . "'A1', 'standard', 'standard', 50000, 50000)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingItemsShowtimeSeatMissing(): void
    {
        // FK composite (showtime_id, seat_id) → showtime_seats(showtime_id, seat_id).
        $this->pdo->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO booking_items (booking_id, showtime_id, seat_id, "
                . "seat_code_snapshot, seat_type_snapshot, ticket_type_snapshot, "
                . "unit_price_vnd, final_price_vnd) "
                . "VALUES (1, 999999, 1, 'A1', 'standard', 'standard', 50000, 50000)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingConcessionsBookingMissing(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO booking_concessions (booking_id, concession_id, "
                . "sku_snapshot, name_snapshot, quantity, unit_price_vnd, line_total_vnd) "
                . "VALUES (999999, 1, 'w3test-snap', 'W3 Snap', 1, 10000, 10000)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 4. CHECK violations (8 case)
    // ==============================================================
    public function testFailsWhenSeatHoldsExpiresAfterHard(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO seat_holds (public_code, showtime_id, expires_at, hard_expires_at) "
                . "VALUES ('w3test-hold-bad-time', {$this->open1ShowtimeId}, "
                . "UTC_TIMESTAMP(6) + INTERVAL 20 MINUTE, "
                . "UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingsStatusBad(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-bad-status', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'refunded', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingsCurrencyNotVnd(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-usd', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'USD', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingsTotalNegative(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-neg', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, -1, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingsTotalNotEqSubtotalMinusDiscount(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, discount_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-arith', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 10000, 99999, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingConcessionsQuantityOutOfRange(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-bcq', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO concessions (sku, name, price_vnd) VALUES "
                . "('w3test-conc-bcq', 'Bcq', 10000)"
            );
            $concId = (int) $this->pdo->lastInsertId();
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO booking_concessions (booking_id, concession_id, "
                . "sku_snapshot, name_snapshot, quantity, unit_price_vnd, line_total_vnd) "
                . "VALUES ({$bkId}, {$concId}, 'w3test-conc-bcq', 'Bcq', 0, 10000, 0)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingConcessionsLineTotalWrongArith(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-bc-line', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO concessions (sku, name, price_vnd) VALUES "
                . "('w3test-conc-line', 'Line', 10000)"
            );
            $concId = (int) $this->pdo->lastInsertId();
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO booking_concessions (booking_id, concession_id, "
                . "sku_snapshot, name_snapshot, quantity, unit_price_vnd, line_total_vnd) "
                . "VALUES ({$bkId}, {$concId}, 'w3test-conc-line', 'Line', 2, 10000, 99999)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingItemsFinalNotEqUnitMinusDiscount(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-bi', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO booking_items (booking_id, showtime_id, seat_id, "
                . "seat_code_snapshot, seat_type_snapshot, ticket_type_snapshot, "
                . "unit_price_vnd, discount_vnd, final_price_vnd) "
                . "VALUES ({$bkId}, {$this->open1ShowtimeId}, {$this->showtimeSeatIds[0]}, "
                . "'A1', 'standard', 'standard', 50000, 0, 49999)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 5. UNIQUE — composite & scalar (4 case)
    // ==============================================================
    public function testFailsWhenBookingItemsDuplicateBookingSeat(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-dup', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO booking_items (booking_id, showtime_id, seat_id, "
                . "seat_code_snapshot, seat_type_snapshot, ticket_type_snapshot, "
                . "unit_price_vnd, final_price_vnd) "
                . "VALUES ({$bkId}, {$this->open1ShowtimeId}, {$this->showtimeSeatIds[0]}, "
                . "'A1', 'standard', 'standard', 50000, 50000)"
            );
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO booking_items (booking_id, showtime_id, seat_id, "
                . "seat_code_snapshot, seat_type_snapshot, ticket_type_snapshot, "
                . "unit_price_vnd, final_price_vnd) "
                . "VALUES ({$bkId}, {$this->open1ShowtimeId}, {$this->showtimeSeatIds[0]}, "
                . "'A1', 'standard', 'standard', 50000, 50000)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenSeatHoldsDuplicatePublicCode(): void
    {
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO seat_holds (public_code, showtime_id, expires_at, hard_expires_at) "
                . "VALUES ('w3test-hold-uq', {$this->open1ShowtimeId}, "
                . "UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE, "
                . "UTC_TIMESTAMP(6) + INTERVAL 20 MINUTE)"
            );
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO seat_holds (public_code, showtime_id, expires_at, hard_expires_at) "
                . "VALUES ('w3test-hold-uq', {$this->open1ShowtimeId}, "
                . "UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE, "
                . "UTC_TIMESTAMP(6) + INTERVAL 20 MINUTE)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingsDuplicateHoldId(): void
    {
        // bookings có UQ hold_id (1 booking ↔ 1 hold, hold có thể NULL).
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO seat_holds (public_code, showtime_id, expires_at, hard_expires_at) "
                . "VALUES ('w3test-hold-bk-uq', {$this->open1ShowtimeId}, "
                . "UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE, "
                . "UTC_TIMESTAMP(6) + INTERVAL 20 MINUTE)"
            );
            $holdId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, hold_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-h1', {$this->open1ShowtimeId}, {$holdId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, hold_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-bk-h2', {$this->open1ShowtimeId}, {$holdId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 6. Positive — 1 case insert hợp lệ đủ 5 bảng
    // ==============================================================
    public function testPositiveInsertFullWave3Flow(): void
    {
        $this->pdo->beginTransaction();
        try {
            // concession
            $this->pdo->exec(
                "INSERT INTO concessions (sku, name, price_vnd) VALUES "
                . "('w3test-pos-conc', 'Pos Conc', 10000)"
            );
            $concId = (int) $this->pdo->lastInsertId();

            // seat_hold
            $this->pdo->exec(
                "INSERT INTO seat_holds (public_code, showtime_id, expires_at, hard_expires_at) "
                . "VALUES ('w3test-pos-hold', {$this->open1ShowtimeId}, "
                . "UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE, "
                . "UTC_TIMESTAMP(6) + INTERVAL 20 MINUTE)"
            );
            $holdId = (int) $this->pdo->lastInsertId();

            // booking
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, hold_id, customer_name, "
                . "customer_email, subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-pos-bk', {$this->open1ShowtimeId}, {$holdId}, 'Pos', "
                . "'pos@x.com', 80000, 80000, 'VND', 'pending_payment', "
                . "UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();

            // booking_item
            $this->pdo->exec(
                "INSERT INTO booking_items (booking_id, showtime_id, seat_id, "
                . "seat_code_snapshot, seat_type_snapshot, ticket_type_snapshot, "
                . "unit_price_vnd, final_price_vnd) "
                . "VALUES ({$bkId}, {$this->open1ShowtimeId}, {$this->showtimeSeatIds[0]}, "
                . "'A1', 'standard', 'standard', 50000, 50000)"
            );

            // booking_concession
            $this->pdo->exec(
                "INSERT INTO booking_concessions (booking_id, concession_id, "
                . "sku_snapshot, name_snapshot, quantity, unit_price_vnd, line_total_vnd) "
                . "VALUES ({$bkId}, {$concId}, 'w3test-pos-conc', 'Pos Conc', 3, 10000, 30000)"
            );

            // Verify counts.
            $this->assertSame(1, (int) $this->pdo->query(
                "SELECT COUNT(*) FROM booking_items WHERE booking_id = {$bkId}"
            )->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query(
                "SELECT COUNT(*) FROM booking_concessions WHERE booking_id = {$bkId}"
            )->fetchColumn());
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 7. Composite FK mới — happy path
    // ==============================================================
    public function testCompositeFkOnShowtimeSeatsAcceptsValidHoldAndBooking(): void
    {
        // Tạo hold + booking hợp lệ, rồi gắn hold_id/booking_id vào
        // showtime_seats — composite FK phải pass khi (hold_id, showtime_id)
        // và (booking_id, showtime_id) tồn tại trong bảng đích.
        // CHECK ck_showtime_seats_held_nulls yêu cầu status='held' ↔ hold_id
        // NOT NULL; status='sold' ↔ booking_id NOT NULL.
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO seat_holds (public_code, showtime_id, expires_at, hard_expires_at) "
                . "VALUES ('w3test-pos-h2', {$this->open1ShowtimeId}, "
                . "UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE, "
                . "UTC_TIMESTAMP(6) + INTERVAL 20 MINUTE)"
            );
            $holdId = (int) $this->pdo->lastInsertId();

            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, hold_id, customer_name, "
                . "customer_email, subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w3test-pos-bk2', {$this->open1ShowtimeId}, {$holdId}, 'Pos2', "
                . "'pos2@x.com', 75000, 75000, 'VND', 'pending_payment', "
                . "UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();

            $seat0 = $this->showtimeSeatIds[0];
            // Step 1: gắn hold, status='held'. CHECK yêu cầu expires_at NOT NULL.
            $this->pdo->exec(
                "UPDATE showtime_seats SET hold_id = {$holdId}, booking_id = NULL, "
                . "status = 'held', expires_at = UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE "
                . "WHERE showtime_id = {$this->open1ShowtimeId} AND seat_id = {$seat0}"
            );
            // Step 2: chuyển sang booking: gắn booking_id, clear hold_id + expires_at, sold.
            $this->pdo->exec(
                "UPDATE showtime_seats SET booking_id = {$bkId}, hold_id = NULL, "
                . "status = 'sold', expires_at = NULL "
                . "WHERE showtime_id = {$this->open1ShowtimeId} AND seat_id = {$seat0}"
            );

            $row = $this->pdo->query(
                "SELECT booking_id, hold_id, status FROM showtime_seats "
                . "WHERE showtime_id = {$this->open1ShowtimeId} AND seat_id = {$seat0}"
            )->fetch(PDO::FETCH_ASSOC);
            $this->assertSame((string) $bkId, (string) $row['booking_id']);
            $this->assertNull($row['hold_id']);
            $this->assertSame('sold', $row['status']);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }
}
