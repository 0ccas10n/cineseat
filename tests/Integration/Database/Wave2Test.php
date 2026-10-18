<?php

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use App\Core\Database;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Test tích hợp đợt 2 (Scheduling + Inventory) trên cinema_booking_test.
 *
 * Phạm vi (theo docs/plans/2026-10-18-wave2-scheduling-inventory.md mục
 * "Phạm vi & tiêu chí nghiệm thu"):
 * - 3 bảng nghiệp vụ: showtimes, price_rules, showtime_seats.
 * - 6 FK: showtimes→movies/rooms, price_rules→cinemas/seat_types,
 *   showtime_seats→(showtimes,seats,seat_types) bằng composite FK.
 * - 16 CHECK: status allowlist, giá >= 0, datetime invariants, null
 *   invariants cho 5 status states của showtime_seats.
 * - showtime_seats.hold_id/booking_id KHÔNG có FK (chọn A — hoãn FK đến
 *   đợt 3 khi bảng seat_holds/bookings có). Test KHÔNG assert FK trên
 *   2 cột đó, nhưng vẫn verify chúng nullable.
 * - Sau đợt 1+2, tổng = 15 bảng vật lý (14 nghiệp vụ + 1 metadata).
 * - Tổng cộng 28 bảng nghiệp vụ sau 4 đợt (chỉ ghi nhận, không kiểm
 *   tra ở file này).
 *
 * Cô lập:
 * - Verify SELECT DATABASE() = cinema_booking_test trong setUp.
 * - Mọi DML chạy trong transaction, ROLLBACK trong finally.
 * - Dùng prefix 'w2test-' cho identifier tránh xung đột fixture.
 * - Tận dụng fixture đợt 1 (1 cinema, 2 rooms, 3 movies, 2 seat_types,
 *   126 seats) đã có sẵn từ seed đợt 1. KHÔNG xoá fixture đợt 1.
 */
final class Wave2Test extends TestCase
{
    private const WAVE2_TABLES = ['showtimes', 'price_rules', 'showtime_seats'];
    private const EXPECTED_TOTAL_TABLES = 15; // 14 nghiệp vụ + 1 metadata

    private PDO $pdo;

    // Id thực tế của fixture đợt 1 — lookup từ DB trong setUp. KHÔNG cứng
    // (=1) vì trước đó test khác có thể đã insert làm AUTO_INCREMENT tăng.
    private int $cinemaId;
    private int $room1Id;
    private int $movieId;
    private int $seatTypeStandardId;
    private int $sampleSeatId;
    private int $sampleSeatRoomId;

    protected function setUp(): void
    {
        // Mở PDO trỏ cinema_booking_test (đã có sẵn từ phiên 8).
        $config = require __DIR__ . '/../../../config/database.php';
        $config['name'] = 'cinema_booking_test'; // cứng nhắc — không đọc env
        $database = new Database($config);
        $this->pdo = $database->pdo();

        // Fail-loud nếu chạy nhầm DB.
        $actual = $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame(
            'cinema_booking_test',
            $actual,
            "Phải chạy trên cinema_booking_test, đang chạy trên '{$actual}'"
        );

        // Fail-loud nếu đợt 2 chưa migrate.
        $this->requireWave2Schema();

        // Lookup id fixture đợt 1 thực tế. Cần có dữ liệu seed đợt 1.
        $this->cinemaId = $this->lookupId('cinemas', 'code', 'FIXTURE-CINEMA');
        $this->room1Id = $this->lookupId(
            'rooms',
            'code',
            'R1',
            'cinema_id = ' . (int) $this->cinemaId
        );
        // Lấy 1 fixture movie bất kỳ (slug = fixture-loc-phuong-2026).
        $this->movieId = $this->lookupId(
            'movies',
            'slug',
            'fixture-loc-phuong-2026'
        );
        $this->seatTypeStandardId = $this->lookupId(
            'seat_types',
            'code',
            'standard'
        );
        // Lấy 1 sample seat trong R1 để dùng cho showtime_seats.
        $row = $this->pdo->query(
            'SELECT id, room_id FROM seats WHERE room_id = '
            . (int) $this->room1Id . ' ORDER BY id ASC LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse(
            $row,
            "Cần có seat trong room id={$this->room1Id} để test showtime_seats"
        );
        $this->sampleSeatId = (int) $row['id'];
        $this->sampleSeatRoomId = (int) $row['room_id'];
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
        $this->assertNotFalse(
            $row,
            "Không tìm thấy {$table} WHERE {$where}. Cần seed đợt 1 trước."
        );
        return (int) $row['id'];
    }

    protected function tearDown(): void
    {
        // Đảm bảo không để transaction lủng lẳng.
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function requireWave2Schema(): void
    {
        $rows = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $existing = array_map(static fn($r) => $r[0], $rows);
        foreach (self::WAVE2_TABLES as $t) {
            $this->assertContains(
                $t,
                $existing,
                "Bảng đợt 2 '{$t}' chưa có. Chạy 'php bin/migrate.php up' trước."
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
    // 1. Show tables = 15
    // ==============================================================
    public function testShowTablesCountsFifteenTablesExactly(): void
    {
        $rows = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $actual = array_map(static fn($r) => $r[0], $rows);
        sort($actual);

        $this->assertCount(
            self::EXPECTED_TOTAL_TABLES,
            $actual,
            'Sau đợt 1+2 phải đúng 15 bảng vật lý. Actual: ' . implode(', ', $actual)
        );

        // 3 bảng đợt 2 phải có mặt.
        foreach (self::WAVE2_TABLES as $t) {
            $this->assertContains($t, $actual, "Bảng đợt 2 '{$t}' phải có");
        }
        // schema_migrations metadata phải còn.
        $this->assertContains('schema_migrations', $actual);
    }

    // ==============================================================
    // 2. FK violation (parent missing) — 6 case
    // ==============================================================
    public function testFailsWhenShowtimesMovieMissing(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES (999999, 1, '2030-01-01 10:00:00', '2030-01-01 12:00:00', "
                . "'2030-01-01 12:30:00', 'w2test-movie-missing', 120)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenShowtimesRoomMissing(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES (1, 999999, '2030-01-01 10:00:00', '2030-01-01 12:00:00', "
                . "'2030-01-01 12:30:00', 'w2test-room-missing', 120)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenPriceRulesCinemaMissing(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO price_rules (cinema_id, seat_type_id, price_vnd) "
                . "VALUES (999999, {$this->seatTypeStandardId}, 50000)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenPriceRulesSeatTypeMissing(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO price_rules (cinema_id, seat_type_id, price_vnd) "
                . "VALUES ({$this->cinemaId}, 999999, 50000)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenShowtimeSeatsSeatMissing(): void
    {
        $this->expectException(PDOException::class);
        // Composite FK (seat_id, room_id) — dùng id không tồn tại nhưng dùng
        // room_id hợp lệ để chỉ phạm trù seat_id. Cần 1 showtime hợp lệ
        // đã được tạo trong cùng transaction; tận dụng INSERT 2 bảng.
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-02-01 10:00:00', '2030-02-01 12:00:00', "
                . "'2030-02-01 12:30:00', 'w2test-fk-seat', 120)"
            );
            $showtimeId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, "
                . "seat_type_id, seat_code_snapshot, row_label_snapshot, "
                . "col_index_snapshot, seat_type_snapshot, price_vnd, status) "
                . "VALUES ({$showtimeId}, 999999, 1, 1, 'Z99', 'Z', 99, "
                . "'standard', 50000, 'available')"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenShowtimeSeatsSeatTypeMissing(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-03-01 10:00:00', '2030-03-01 12:00:00', "
                . "'2030-03-01 12:30:00', 'w2test-fk-st', 120)"
            );
            $showtimeId = (int) $this->pdo->lastInsertId();
            // Lấy 1 seat hợp lệ từ fixture đợt 1 (id tối thiểu trong room 1).
            $seat = $this->pdo->query(
                "SELECT id, room_id FROM seats WHERE room_id={$this->room1Id} ORDER BY id ASC LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);
            $this->assertNotFalse($seat, 'Fixture đợt 1 cần ≥1 seat trong room 1');
            $seatId = (int) $seat['id'];
            $roomId = (int) $seat['room_id'];
            $this->pdo->exec(
                "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, "
                . "seat_type_id, seat_code_snapshot, row_label_snapshot, "
                . "col_index_snapshot, seat_type_snapshot, price_vnd, status) "
                . "VALUES ({$showtimeId}, {$seatId}, {$roomId}, 999999, 'Z99', "
                . "'Z', 99, 'standard', 50000, 'available')"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 3. CHECK violation — 8 case (datetime + status + price)
    // ==============================================================
    public function testFailsWhenStartsNotBeforeEnds(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            // starts_at == ends_at → fail CHECK (starts_at < ends_at)
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-04-01 10:00:00', '2030-04-01 10:00:00', "
                . "'2030-04-01 10:30:00', 'w2test-bad-time', 0)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenEndsGreaterThanOccupiedUntil(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            // ends_at > occupied_until → fail CHECK
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-04-01 10:00:00', '2030-04-01 12:00:00', "
                . "'2030-04-01 11:30:00', 'w2test-end-over', 120)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenSalesOpenAfterSalesClose(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, sales_open_at, sales_close_at, "
                . "movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-04-01 10:00:00', '2030-04-01 12:00:00', "
                . "'2030-04-01 12:30:00', '2030-03-30 10:00:00', "
                . "'2030-03-29 10:00:00', 'w2test-bad-sales', 120)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenSalesCloseAfterStarts(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, sales_open_at, sales_close_at, "
                . "movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-04-01 10:00:00', '2030-04-01 12:00:00', "
                . "'2030-04-01 12:30:00', '2030-03-30 10:00:00', "
                . "'2030-04-02 10:00:00', 'w2test-bad-close', 120)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenStatusNotInAllowlist(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot, "
                . "status) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-05-01 10:00:00', '2030-05-01 12:00:00', "
                . "'2030-05-01 12:30:00', 'w2test-bad-status', 120, 'paused')"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenPriceVndNegative(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO price_rules (cinema_id, seat_type_id, price_vnd) "
                . "VALUES ({$this->cinemaId}, {$this->seatTypeStandardId}, -100)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenShowtimeSeatsStatusNotInAllowlist(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-06-01 10:00:00', '2030-06-01 12:00:00', "
                . "'2030-06-01 12:30:00', 'w2test-sts-bad', 120)"
            );
            $showtimeId = (int) $this->pdo->lastInsertId();
            $seat = $this->pdo->query(
                "SELECT id, room_id FROM seats WHERE room_id={$this->room1Id} ORDER BY id ASC LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);
            $this->pdo->exec(
                "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, "
                . "seat_type_id, seat_code_snapshot, row_label_snapshot, "
                . "col_index_snapshot, seat_type_snapshot, price_vnd, status) "
                . "VALUES ({$showtimeId}, {$seat['id']}, {$seat['room_id']}, 1, "
                . "'A1', 'A', 1, 'standard', 50000, 'expired')"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenAvailableHasHoldId(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-07-01 10:00:00', '2030-07-01 12:00:00', "
                . "'2030-07-01 12:30:00', 'w2test-bad-nulls', 120)"
            );
            $showtimeId = (int) $this->pdo->lastInsertId();
            $seat = $this->pdo->query(
                "SELECT id, room_id FROM seats WHERE room_id={$this->room1Id} ORDER BY id ASC LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);
            // status='available' mà hold_id NOT NULL → fail CHECK.
            $this->pdo->exec(
                "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, "
                . "seat_type_id, seat_code_snapshot, row_label_snapshot, "
                . "col_index_snapshot, seat_type_snapshot, price_vnd, status, "
                . "hold_id) "
                . "VALUES ({$showtimeId}, {$seat['id']}, {$seat['room_id']}, 1, "
                . "'A1', 'A', 1, 'standard', 50000, 'available', 1)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 4. UNIQUE violation — 2 case
    // ==============================================================
    public function testFailsWhenShowtimeDuplicateIdRoom(): void
    {
        // Bảng showtimes có UNIQUE (id, room_id) nhưng id là PK auto-increment
        // nên không thể trùng. UNIQUE thực sự test được: chèn 1 showtime
        // với movie_id cố định, room_id, starts_at, ends_at, occupied_until
        // rồi chèn lại với cùng (room_id, starts_at, ends_at) — KHÔNG có
        // UQ trên 3 cột này, nên KHÔNG vi phạm. Bỏ qua subcase này.
        // Thay vào đó: tận dụng UNIQUE (id, room_id) bằng cách chèn 1 hàng
        // rồi UPDATE id về cùng id đã tồn tại → vi phạm UQ.
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-08-01 10:00:00', '2030-08-01 12:00:00', "
                . "'2030-08-01 12:30:00', 'w2test-uq-1', 120)"
            );
            $firstId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-08-01 14:00:00', '2030-08-01 16:00:00', "
                . "'2030-08-01 16:30:00', 'w2test-uq-2', 120)"
            );
            $secondId = (int) $this->pdo->lastInsertId();

            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "UPDATE showtimes SET id={$firstId} WHERE id={$secondId}"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenShowtimeSeatsDuplicatePk(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-09-01 10:00:00', '2030-09-01 12:00:00', "
                . "'2030-09-01 12:30:00', 'w2test-pk-dup', 120)"
            );
            $showtimeId = (int) $this->pdo->lastInsertId();
            $seat = $this->pdo->query(
                "SELECT id, room_id FROM seats WHERE room_id={$this->room1Id} ORDER BY id ASC LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);
            $this->pdo->exec(
                "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, "
                . "seat_type_id, seat_code_snapshot, row_label_snapshot, "
                . "col_index_snapshot, seat_type_snapshot, price_vnd, status) "
                . "VALUES ({$showtimeId}, {$seat['id']}, {$seat['room_id']}, 1, "
                . "'A1', 'A', 1, 'standard', 50000, 'available')"
            );

            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, "
                . "seat_type_id, seat_code_snapshot, row_label_snapshot, "
                . "col_index_snapshot, seat_type_snapshot, price_vnd, status) "
                . "VALUES ({$showtimeId}, {$seat['id']}, {$seat['room_id']}, 1, "
                . "'A1', 'A', 1, 'standard', 50000, 'available')"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 5. hold_id/booking_id NULL OK (Option A — không FK ở đợt 2)
    // ==============================================================
    public function testHoldIdAndBookingIdAcceptAnyValueWithoutFk(): void
    {
        // Chọn A: KHÔNG FK trên hold_id/booking_id (hoãn đến đợt 3). Test
        // này verify insert với hold_id/booking_id là số bất kỳ KHÔNG bị
        // FK chặn. Dùng status='sold' (chỉ yêu cầu booking_id NOT NULL,
        // expires_at NULL) để pass CHECK nulls invariant. Nếu có FK trên
        // booking_id, MySQL sẽ reject 999999. Không có FK → OK.
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, movie_title_snapshot, duration_minutes_snapshot) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-10-01 10:00:00', '2030-10-01 12:00:00', "
                . "'2030-10-01 12:30:00', 'w2test-nulls-ok', 120)"
            );
            $showtimeId = (int) $this->pdo->lastInsertId();
            $seat = $this->pdo->query(
                "SELECT id, room_id FROM seats WHERE room_id={$this->room1Id} ORDER BY id ASC LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);
            $this->pdo->exec(
                "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, "
                . "seat_type_id, seat_code_snapshot, row_label_snapshot, "
                . "col_index_snapshot, seat_type_snapshot, price_vnd, status, "
                . "hold_id, booking_id) "
                . "VALUES ({$showtimeId}, {$seat['id']}, {$seat['room_id']}, {$this->seatTypeStandardId}, "
                . "'A1', 'A', 1, 'standard', 50000, 'sold', 999999, 999999)"
            );
            $this->assertTrue(true); // Không expect exception.
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 6. Positive — 1 case insert hợp lệ qua đủ 3 bảng
    // ==============================================================
    public function testPositiveInsertValidShowtimePriceRuleSeat(): void
    {
        $this->pdo->beginTransaction();
        try {
            // showtime
            $this->pdo->exec(
                "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                . "occupied_until, sales_open_at, sales_close_at, "
                . "movie_title_snapshot, duration_minutes_snapshot, status) "
                . "VALUES ({$this->movieId}, {$this->room1Id}, '2030-11-01 10:00:00', '2030-11-01 12:00:00', "
                . "'2030-11-01 12:30:00', '2030-10-30 10:00:00', "
                . "'2030-10-31 23:59:59', 'w2test-positive', 120, 'draft')"
            );
            $showtimeId = (int) $this->pdo->lastInsertId();
            $this->assertGreaterThan(0, $showtimeId);

            // price_rule
            $this->pdo->exec(
                "INSERT INTO price_rules (cinema_id, seat_type_id, price_vnd, "
                . "priority, is_active) "
                . "VALUES ({$this->cinemaId}, {$this->seatTypeStandardId}, 75000, 0, 1)"
            );
            $ruleId = (int) $this->pdo->lastInsertId();
            $this->assertGreaterThan(0, $ruleId);

            // showtime_seat
            $seat = $this->pdo->query(
                "SELECT id, room_id FROM seats WHERE room_id={$this->room1Id} ORDER BY id ASC LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);
            $this->pdo->exec(
                "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, "
                . "seat_type_id, seat_code_snapshot, row_label_snapshot, "
                . "col_index_snapshot, seat_type_snapshot, price_vnd, status) "
                . "VALUES ({$showtimeId}, {$seat['id']}, {$seat['room_id']}, 1, "
                . "'A1', 'A', 1, 'standard', 75000, 'available')"
            );

            // Verify counts trong transaction.
            $row = $this->pdo->query(
                "SELECT COUNT(*) FROM showtime_seats "
                . "WHERE showtime_id={$showtimeId}"
            )->fetchColumn();
            $this->assertSame(1, (int) $row);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 7. CHECK allowlist — status 'cancelled' được phép
    // ==============================================================
    public function testAllStatusValuesInShowtimesAllowlist(): void
    {
        // Insert 5 showtime với 5 status khác nhau để verify allowlist.
        $allowed = ['draft', 'open', 'closed', 'cancelled', 'completed'];
        $this->pdo->beginTransaction();
        try {
            $i = 0;
            foreach ($allowed as $status) {
                $startsAt = sprintf('2031-01-01 %02d:00:00', $i * 3);
                $endsAt = sprintf('2031-01-01 %02d:00:00', $i * 3 + 2);
                $occupied = sprintf('2031-01-01 %02d:30:00', $i * 3 + 2);
                $this->pdo->exec(sprintf(
                    "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
                    . "occupied_until, movie_title_snapshot, duration_minutes_snapshot, "
                    . "status) "
                    . "VALUES ({$this->movieId}, {$this->room1Id}, '%s', '%s', "
                    . "'%s', 'w2test-allow-%s', 120, '%s')",
                    $startsAt,
                    $endsAt,
                    $occupied,
                    $status,
                    $status
                ));
                $i++;
            }
            $this->assertTrue(true);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }
}
