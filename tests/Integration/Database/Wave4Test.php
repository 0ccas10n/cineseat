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
 * Test tích hợp đợt 4 (Payments + Tickets + Operations) trên cinema_booking_test.
 *
 * Phạm vi (theo docs/plans/2026-10-19-wave4-payments-tickets-operations.md
 * mục "Phạm vi & tiêu chí nghiệm thu", sau khi sửa sai sót cặp cột FK ngược):
 * - 9 bảng nghiệp vụ: payment_transactions, payment_notifications,
 *   payment_reviews, refunds, tickets, booking_access_tokens,
 *   outbox_messages, idempotency_keys, audit_logs.
 * - 1 composite reverse FK:
 *   fk_bookings_confirmed_payment(confirmed_payment_id,id) →
 *   payment_transactions(id,booking_id). Đã sửa từ bản r2 (trước viết
 *   sai thành (confirmed_payment_id,showtime_id) → (id,booking_id)).
 * - Composite FK trên tickets:
 *   fk_tickets_booking_item_composite(booking_item_id,booking_id,
 *   showtime_id,seat_id) → booking_items tương ứng.
 * - Sau đợt 1+2+3+4 = 30 bảng vật lý (28 nghiệp vụ + 1 metadata + 1 auth_rate_limits).
 * - ~15 UQ + ~15 CHECK + 14 FK nghiệp vụ (1 reverse composite + 1 tickets
 *   composite + 12 scalar SET NULL/RESTRICT/CASCADE theo dictionary).
 *
 * Cô lập:
 * - Verify SELECT DATABASE() = cinema_booking_test trong setUp.
 * - Mọi DML chạy trong transaction, ROLLBACK trong finally.
 * - Dùng prefix 'w4test-' cho identifier tránh xung đột fixture.
 * - Tận dụng fixture đợt 1+2+3 (1 cinema, 2 rooms, 126 seats, 3 movies,
 *   2 seat_types, 4 showtime_seats, bookings mẫu từ positive path).
 * - KHÔNG seed/runWave4: fixture tối thiểu tự tạo trong test.
 *
 * Lưu ý quan trọng về fixture FK ngược:
 * - Khi test "booking tham chiếu payment của booking khác bị từ chối",
 *   PHẢI chủ động dùng bookings(B).id khác bookings(B).showtime_id để
 *   phát hiện lỗi ghép nhầm cột. Nếu bookings(B).id tình cờ == showtime_id
 *   thì test pass sai vì (id,showtime_id) cũng khớp được (bản r2 sai đã
 *   viết showtime_id thay vì id ở cột thứ 2).
 * - bookings(A) và bookings(B) phải có id khác nhau; payment_transactions
 *   của A tham chiếu booking_id = A.id.
 */
final class Wave4Test extends TestCase
{
    private const WAVE4_TABLES = [
        'payment_transactions', 'payment_notifications', 'payment_reviews',
        'refunds', 'tickets', 'booking_access_tokens', 'outbox_messages',
        'idempotency_keys', 'audit_logs',
    ];
    private const EXPECTED_TOTAL_TABLES = 30; // 28 nghiệp vụ + 1 metadata + 1 auth_rate_limits (batch rate limit nền)
    private const FRAMEWORK_TABLES = ['cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'sessions'];

    private PDO $pdo;

    private int $cinemaId;
    private int $room1Id;
    private int $movieId;
    private int $seatTypeStandardId;
    private int $open1ShowtimeId;
    /** @var int[] 2 seat_id trong R1 thuộc showtime_seats của w2show-open-1. */
    private array $showtimeSeatIds = [];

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

        $this->requireWave4Schema();

        // Đảm bảo fixture đợt 1+2 có sẵn (cần showtime w2show-open-1, 1 cinema,
        // 1 room, 1 movie, 1 seat_type, ít nhất 2 showtime_seats). Cùng lý
        // do như Wave3Test: nếu test trước đó xóa + re-seed, fixture cũ mất.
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

        $rows = $this->pdo->query(
            "SELECT seat_id FROM showtime_seats "
            . "WHERE showtime_id = {$this->open1ShowtimeId} ORDER BY seat_id ASC LIMIT 2"
        )->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows, 'Cần ≥2 showtime_seats ở w2show-open-1');
        foreach ($rows as $r) {
            $this->showtimeSeatIds[] = (int) $r['seat_id'];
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

    private function requireWave4Schema(): void
    {
        $rows = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $existing = array_map(static fn($r) => $r[0], $rows);
        foreach (self::WAVE4_TABLES as $t) {
            $this->assertContains(
                $t, $existing,
                "Bảng đợt 4 '{$t}' chưa có. Chạy 'php bin/migrate.php up' trước."
            );
        }
    }

    // ==============================================================
    // 1. Tập bảng đợt 4 + tổng 29
    // ==============================================================
    public function testWave4TablesAreSubsetAndTotalIs29(): void
    {
        $rows = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $actual = array_map(static fn($r) => $r[0], $rows);
        sort($actual);

        $this->assertCount(
            self::EXPECTED_TOTAL_TABLES,
            array_diff($actual, self::FRAMEWORK_TABLES),
            'Sau đợt 1+2+3+4 phải có đúng 30 bảng vật lý (28 nghiệp vụ + 1 metadata + 1 auth_rate_limits). '
            . 'Actual: ' . implode(', ', $actual)
        );
        $frameworkTables = array_values(array_intersect(self::FRAMEWORK_TABLES, $actual));
        $this->assertTrue(
            $frameworkTables === [] || $frameworkTables === self::FRAMEWORK_TABLES,
            'Phải có đủ 7 bảng framework hoặc chưa có bảng framework nào. Actual: ' . implode(', ', $actual)
        );
        foreach (self::WAVE4_TABLES as $t) {
            $this->assertContains($t, $actual, "Bảng đợt 4 '{$t}' phải có");
        }
    }

    // ==============================================================
    // 2. FK ngược — composite column pair đúng (information_schema)
    // ==============================================================
    public function testReverseFkHasCorrectColumnOrder(): void
    {
        $rows = $this->pdo->query(
            "SELECT COLUMN_NAME, ORDINAL_POSITION, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME "
            . "FROM information_schema.key_column_usage "
            . "WHERE CONSTRAINT_SCHEMA = 'cinema_booking_test' "
            . "  AND CONSTRAINT_NAME = 'fk_bookings_confirmed_payment' "
            . "ORDER BY ORDINAL_POSITION"
        )->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows,
            'FK ngược fk_bookings_confirmed_payment phải có 2 cột theo dictionary dòng 66');
        $this->assertSame('confirmed_payment_id', $rows[0]['COLUMN_NAME']);
        $this->assertSame('id', $rows[0]['REFERENCED_COLUMN_NAME']);
        $this->assertSame('payment_transactions', $rows[0]['REFERENCED_TABLE_NAME']);
        $this->assertSame('id', $rows[1]['COLUMN_NAME'],
            'Cột nguồn thứ 2 phải là bookings.id (KHÔNG PHẢI showtime_id — '
            . 'đã sửa lỗi báo cáo r2 trước viết sai)');
        $this->assertSame('booking_id', $rows[1]['REFERENCED_COLUMN_NAME']);
    }

    // ==============================================================
    // 3. FK ngược — booking chưa xác nhận có confirmed_payment_id NULL
    // ==============================================================
    public function testReverseFkAllowsUnconfirmedBookingWithNullPayment(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-unconf', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $row = $this->pdo->query(
                "SELECT id, confirmed_payment_id, status FROM bookings WHERE id = {$bkId}"
            )->fetch(PDO::FETCH_ASSOC);
            $this->assertNull($row['confirmed_payment_id'],
                'Booking pending_payment phải có confirmed_payment_id NULL');
            $this->assertSame('pending_payment', $row['status']);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 4. FK ngược — booking tham chiếu payment của cùng booking OK
    // ==============================================================
    public function testReverseFkAllowsPaymentBelongingToSameBooking(): void
    {
        $this->pdo->beginTransaction();
        try {
            // Tạo booking A với id != showtime_id (chủ động để phát hiện lỗi
            // ghép nhầm cột).
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-a', {$this->open1ShowtimeId}, 'A', 'a@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->assertNotSame(
                $this->open1ShowtimeId, $bkId,
                'bookings.id phải khác showtime_id để phát hiện lỗi ghép nhầm cột'
            );

            // Tạo payment_transactions thuộc booking A — set captured_amount_vnd
            // NGAY khi INSERT vì CK succeeded_requires_captured bắt buộc
            // captured_amount_vnd NOT NULL khi status='succeeded'.
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, "
                . "captured_amount_vnd, currency, status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-a', {$bkId}, 'momo', 'MOMO-A1', 'v1', "
                . "'w4test-mr-a', 100000, 100000, 'VND', 'succeeded', 'w4test-req-a', 'k1')"
            );
            $ptId = (int) $this->pdo->query(
                "SELECT id FROM payment_transactions WHERE public_code = 'w4test-pt-a'"
            )->fetchColumn();

            // Set booking.confirmed_payment_id trỏ tới payment của cùng
            // booking + status='confirmed' → composite FK phải pass.
            $this->pdo->exec(
                "UPDATE bookings SET confirmed_payment_id = {$ptId}, "
                . "status = 'confirmed', confirmed_at = UTC_TIMESTAMP(6) "
                . "WHERE id = {$bkId}"
            );

            $row = $this->pdo->query(
                "SELECT id, showtime_id, confirmed_payment_id, status FROM bookings "
                . "WHERE id = {$bkId}"
            )->fetch(PDO::FETCH_ASSOC);
            $this->assertSame((string) $ptId, (string) $row['confirmed_payment_id']);
            $this->assertSame('confirmed', $row['status']);
            $this->assertNotSame(
                $this->open1ShowtimeId, (int) $row['id'],
                'Bảo vệ assertion: id vẫn khác showtime_id (phát hiện lỗi cột)'
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 5. FK ngược — booking tham chiếu payment của booking khác BỊ TỪ CHỐI
    // ==============================================================
    public function testReverseFkRejectsPaymentBelongingToAnotherBooking(): void
    {
        // Tạo 2 booking A, B. Tạo payment cho A. Thử set
        // bookings(B).confirmed_payment_id = payment(A).id → composite FK
        // phải fail vì (payment_transactions.id, payment_transactions.booking_id)
        // = (A.id, A.id) ≠ (B.confirmed_payment_id, B.id) = (A.id, B.id).
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-a2', {$this->open1ShowtimeId}, 'A2', 'a2@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkAId = (int) $this->pdo->lastInsertId();

            // Tạo booking B (cùng showtime_id để so sánh trực tiếp; vẫn có
            // id khác A.id, khác showtime_id).
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-b2', {$this->open1ShowtimeId}, 'B2', 'b2@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkBId = (int) $this->pdo->lastInsertId();
            $this->assertNotSame($bkAId, $bkBId);
            $this->assertNotSame(
                $this->open1ShowtimeId, $bkBId,
                'bookings(B).id phải khác showtime_id để phát hiện lỗi ghép cột'
            );

            // Tạo payment thuộc A.
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                . "status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-a2', {$bkAId}, 'momo', 'MOMO-A2', 'v1', "
                . "'w4test-mr-a2', 100000, 'VND', 'pending', 'w4test-req-a2', 'k1')"
            );
            $ptAId = (int) $this->pdo->lastInsertId();

            // Thử set bookings(B).confirmed_payment_id = payment(A).id + status
            // 'confirmed' → composite FK fail vì payment(A).booking_id = A.id
            // ≠ B.id (cột thứ 2 của composite FK).
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "UPDATE bookings SET confirmed_payment_id = {$ptAId}, "
                . "status = 'confirmed', confirmed_at = UTC_TIMESTAMP(6) "
                . "WHERE id = {$bkBId}"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 6. FK ngược — booking tham chiếu payment không tồn tại BỊ TỪ CHỐI
    // ==============================================================
    public function testReverseFkRejectsNonexistentPayment(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-orphan', {$this->open1ShowtimeId}, 'O', 'o@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();

            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "UPDATE bookings SET confirmed_payment_id = 999999, "
                . "status = 'confirmed', confirmed_at = UTC_TIMESTAMP(6) "
                . "WHERE id = {$bkId}"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 7. CHECK violations — status allowlist (5 bảng)
    // ==============================================================
    public function testFailsWhenPaymentTransactionsStatusBad(): void
    {
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-ck1', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                . "status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-bad', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-bad', "
                . "100000, 'VND', 'completed', 'w4test-req-bad', 'k1')"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenPaymentTransactionsAmountZero(): void
    {
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-ck2', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                . "status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-zero', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-zero', "
                . "0, 'VND', 'pending', 'w4test-req-zero', 'k1')"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenPaymentTransactionsSucceededMissingCaptured(): void
    {
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-ck3', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                . "status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-nocap', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-nocap', "
                . "100000, 'VND', 'succeeded', 'w4test-req-nocap', 'k1')"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenRefundsExecutionModeNotManual(): void
    {
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-ck4', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, "
                . "captured_amount_vnd, currency, status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-rfn', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-rfn', "
                . "100000, 100000, 'VND', 'succeeded', 'w4test-req-rfn', 'k1')"
            );
            $ptId = (int) $this->pdo->lastInsertId();
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO refunds (public_code, transaction_id, amount_vnd, currency, "
                . "refund_ref, provider, merchant_account_code, execution_mode, reason, status) "
                . "VALUES ('w4test-rf-bad', {$ptId}, 50000, 'VND', 'w4test-rfn-ref-1', "
                . "'momo', 'M1', 'auto', 'test', 'requested')"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenTicketsStateBad(): void
    {
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-ck5', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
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
            $biId = (int) $this->pdo->lastInsertId();
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO tickets (public_code, booking_item_id, booking_id, showtime_id, "
                . "seat_id, qr_token_hash, qr_token_ciphertext, state, qr_key_id, issued_at) "
                . "VALUES ('w4test-tk-bad', {$biId}, {$bkId}, {$this->open1ShowtimeId}, "
                . "{$this->showtimeSeatIds[0]}, UNHEX(SHA2('w4test-qr-bad',256)), 'AAEC', "
                . "'expired', 'k1', UTC_TIMESTAMP(6))"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenIdempotencyKeysHttpStatusOutOfRange(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO idempotency_keys (actor_scope_hash, route, key_hash, "
                . "request_hash, status, expires_at, http_status) "
                . "VALUES (UNHEX(SHA2('w4test-act-1',256)), 'w4test.route', "
                . "UNHEX(SHA2('w4test-key-1',256)), UNHEX(SHA2('w4test-req-1',256)), "
                . "'completed', UTC_TIMESTAMP(6) + INTERVAL 1 HOUR, 99)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenAuditLogsActorKindBad(): void
    {
        $this->beginTransaction();
        try {
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO audit_logs (actor_kind, action, entity_type, entity_id, created_at) "
                . "VALUES ('admin', 'w4test.act', 'w4test.entity', 1, UTC_TIMESTAMP(6))"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 8. UQ violations — composite reverse FK, tickets, idempotency, etc.
    // ==============================================================
    public function testFailsWhenPaymentTransactionsDuplicatePublicCode(): void
    {
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-uq1', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                . "status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-uq1', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-uq1', "
                . "100000, 'VND', 'failed', 'w4test-req-uq1', 'k1')"
            );
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                . "status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-uq1', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-uq1b', "
                . "100000, 'VND', 'pending', 'w4test-req-uq1b', 'k1')"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenTicketsCompositeFkBookingItemMissing(): void
    {
        // Composite FK (booking_item_id, booking_id, showtime_id, seat_id)
        // → booking_items tương ứng. Dùng booking_item_id không tồn tại.
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-uq2', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO tickets (public_code, booking_item_id, booking_id, showtime_id, "
                . "seat_id, qr_token_hash, qr_token_ciphertext, state, qr_key_id, issued_at) "
                . "VALUES ('w4test-tk-cfk', 999999, {$bkId}, {$this->open1ShowtimeId}, "
                . "{$this->showtimeSeatIds[0]}, UNHEX(SHA2('w4test-qr-cfk',256)), 'AAEC', "
                . "'issued', 'k1', UTC_TIMESTAMP(6))"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenBookingAccessTokensDuplicateTokenHash(): void
    {
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-tk1', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO booking_access_tokens (booking_id, token_hash, purpose, expires_at) "
                . "VALUES ({$bkId}, UNHEX(SHA2('w4test-tok-1',256)), 'view_booking', "
                . "UTC_TIMESTAMP(6) + INTERVAL 1 HOUR)"
            );
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO booking_access_tokens (booking_id, token_hash, purpose, expires_at) "
                . "VALUES ({$bkId}, UNHEX(SHA2('w4test-tok-1',256)), 'view_booking', "
                . "UTC_TIMESTAMP(6) + INTERVAL 1 HOUR)"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenOutboxMessagesDuplicateDedupeKey(): void
    {
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO outbox_messages (event_type, aggregate_type, aggregate_id, "
                . "dedupe_key, payload_ciphertext, key_id, status, attempts, available_at, created_at) "
                . "VALUES ('w4test.evt', 'w4test.agg', 1, 'w4test-dk-1', 'AAEC', 'k1', "
                . "'pending', 0, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            );
            $this->expectException(PDOException::class);
            $this->pdo->exec(
                "INSERT INTO outbox_messages (event_type, aggregate_type, aggregate_id, "
                . "dedupe_key, payload_ciphertext, key_id, status, attempts, available_at, created_at) "
                . "VALUES ('w4test.evt', 'w4test.agg', 1, 'w4test-dk-1', 'AAEC', 'k1', "
                . "'pending', 0, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenPaymentTransactionsDuplicateProviderMerchantRef(): void
    {
        // UQ (provider, merchant_account_code, merchant_ref) — 3 cột NOT NULL.
        // Phạm vi: cùng (provider, merchant_account_code, merchant_ref) bị
        // từ chối; khác phạm vi (đổi 1 trong 3 cột) vẫn hợp lệ. Cùng
        // pattern với testFailsWhenPaymentTransactionsDuplicatePublicCode.
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-uq3', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            // Row 1: (momo, M1, w4test-mr-pm1) — public_code, request_id khác.
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                . "status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-pm-a', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-pm1', "
                . "100000, 'VND', 'failed', 'w4test-req-pm-a', 'k1')"
            );
            // Trùng (provider, merchant_account_code, merchant_ref) với row 1
            // nhưng khác public_code và request_id → bị từ chối vì UQ đang
            // kiểm tra, không phải FK/CHECK/UQ khác.
            // Bắt lỗi ở đúng statement vi phạm: SQLSTATE 23000 + driver 1062
            // (duplicate entry) + tên UQ uq_payment_transactions_provider_merchant_ref.
            $thrown = null;
            try {
                $this->pdo->exec(
                    "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                    . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                    . "status, request_id, encryption_key_id) "
                    . "VALUES ('w4test-pt-pm-b', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-pm1', "
                    . "100000, 'VND', 'pending', 'w4test-req-pm-b', 'k1')"
                );
                $this->fail('Insert trùng (provider, merchant_account_code, merchant_ref) phải ném PDOException');
            } catch (PDOException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown);
            $this->assertSame('23000', $thrown->errorInfo[0] ?? null,
                'SQLSTATE phải 23000 (integrity constraint violation)');
            $this->assertSame(1062, (int) ($thrown->errorInfo[1] ?? 0),
                'MySQL driver code phải 1062 (Duplicate entry)');
            $this->assertStringContainsString(
                'uq_payment_transactions_provider_merchant_ref',
                $thrown->getMessage(),
                'Message phải chứa tên UQ uq_payment_transactions_provider_merchant_ref'
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testAcceptsPaymentTransactionsWithDifferentProviderMerchantRef(): void
    {
        // Đối xứng testFailsWhenPaymentTransactionsDuplicateProviderMerchantRef:
        // cùng (provider, merchant_account_code, merchant_ref) bị từ chối;
        // khác merchant_ref hợp lệ. Dùng 2 row khác merchant_ref để chứng
        // minh phạm vi UQ là cả bộ 3 cột, không phải từng cột.
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-uq4', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            // 2 row: cùng (momo, M1) nhưng merchant_ref khác → cả 2 hợp lệ.
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                . "status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-pm-c', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-pm2', "
                . "100000, 'VND', 'failed', 'w4test-req-pm-c', 'k1')"
            );
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                . "status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-pm-d', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-pm3', "
                . "100000, 'VND', 'pending', 'w4test-req-pm-d', 'k1')"
            );
            $count = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM payment_transactions WHERE merchant_ref IN ("
                . "'w4test-mr-pm2', 'w4test-mr-pm3') AND merchant_account_code = 'M1'"
            )->fetchColumn();
            $this->assertSame(
                2, $count,
                'Cùng (provider, merchant_account_code) nhưng khác merchant_ref → cả 2 hợp lệ'
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenPaymentTransactionsDuplicateProviderGatewayTx(): void
    {
        // UQ (provider, merchant_account_code, gateway_transaction_id) — cột
        // thứ 3 nullable. Phại dùng giá trị non-NULL để test UQ (NULL phân
        // biệt giá trị định danh thực trong MySQL). Cùng row 1 có
        // gateway_transaction_id, row 2 trùng (provider,
        // merchant_account_code, gateway_transaction_id) → bị từ chối vì
        // UQ đang kiểm tra.
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-uq5', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            // Row 1: gateway_transaction_id = 'gw-1'.
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, gateway_transaction_id, "
                . "amount_vnd, currency, status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-gw-a', {$bkId}, 'vnpay', 'V1', 'v1', 'w4test-mr-gw1', "
                . "'gw-1', 100000, 'VND', 'failed', 'w4test-req-gw-a', 'k1')"
            );
            // Trùng (provider, merchant_account_code, gateway_transaction_id)
            // với row 1; khác public_code, request_id, merchant_ref.
            // Bắt lỗi ở đúng statement vi phạm: SQLSTATE 23000 + driver 1062
            // + tên UQ uq_payment_transactions_provider_gateway_tx.
            $thrown = null;
            try {
                $this->pdo->exec(
                    "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                    . "merchant_account_code, protocol_version, merchant_ref, gateway_transaction_id, "
                    . "amount_vnd, currency, status, request_id, encryption_key_id) "
                    . "VALUES ('w4test-pt-gw-b', {$bkId}, 'vnpay', 'V1', 'v1', 'w4test-mr-gw2', "
                    . "'gw-1', 100000, 'VND', 'pending', 'w4test-req-gw-b', 'k1')"
                );
                $this->fail('Insert trùng (provider, merchant_account_code, gateway_transaction_id) phải ném PDOException');
            } catch (PDOException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown);
            $this->assertSame('23000', $thrown->errorInfo[0] ?? null,
                'SQLSTATE phải 23000 (integrity constraint violation)');
            $this->assertSame(1062, (int) ($thrown->errorInfo[1] ?? 0),
                'MySQL driver code phải 1062 (Duplicate entry)');
            $this->assertStringContainsString(
                'uq_payment_transactions_provider_gateway_tx',
                $thrown->getMessage(),
                'Message phải chứa tên UQ uq_payment_transactions_provider_gateway_tx'
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testAcceptsMultiplePaymentTransactionsWithNullGatewayTx(): void
    {
        // UQ (provider, merchant_account_code, gateway_transaction_id): cột
        // gateway_transaction_id nullable. MySQL coi NULL là distinct, nên
        // nhiều row có cùng (provider, merchant_account_code) với
        // gateway_transaction_id = NULL đều hợp lệ (phân biệt với giá trị
        // định danh thực). Đây là hành vi chuẩn của UQ nullable trong MySQL.
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-uq6', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            // 2 row cùng (momo, M1, NULL) → cả 2 hợp lệ.
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, gateway_transaction_id, "
                . "amount_vnd, currency, status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-null-gw-a', {$bkId}, 'momo', 'M2', 'v1', 'w4test-mr-n1', "
                . "NULL, 100000, 'VND', 'failed', 'w4test-req-n-a', 'k1')"
            );
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, gateway_transaction_id, "
                . "amount_vnd, currency, status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-null-gw-b', {$bkId}, 'momo', 'M2', 'v1', 'w4test-mr-n2', "
                . "NULL, 100000, 'VND', 'pending', 'w4test-req-n-b', 'k1')"
            );
            $count = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM payment_transactions WHERE provider = 'momo' "
                . "AND merchant_account_code = 'M2' AND gateway_transaction_id IS NULL"
            )->fetchColumn();
            $this->assertGreaterThanOrEqual(
                2, $count,
                'Nhiều row cùng (provider, merchant_account_code) với gateway_transaction_id NULL '
                . 'phải hợp lệ (MySQL coi NULL là distinct trong UQ)'
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testFailsWhenPaymentTransactionsDuplicateRequestId(): void
    {
        // UQ request_id (đơn) — NOT NULL. Phạm vi: cùng request_id bị từ
        // chối; khác request_id hợp lệ. request_id dùng để tra idempotency
        // request provider; nếu trùng phải fail.
        $this->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-uq7', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            // Row 1.
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                . "status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-rq-a', {$bkId}, 'momo', 'M3', 'v1', 'w4test-mr-rq1', "
                . "100000, 'VND', 'failed', 'w4test-req-rq-shared', 'k1')"
            );
            // Trùng request_id với row 1, khác mọi thứ khác → fail vì UQ
            // request_id, không phải UQ public_code.
            // Bắt lỗi ở đúng statement vi phạm: SQLSTATE 23000 + driver 1062
            // + tên UQ uq_payment_transactions_request_id.
            $thrown = null;
            try {
                $this->pdo->exec(
                    "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                    . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, currency, "
                    . "status, request_id, encryption_key_id) "
                    . "VALUES ('w4test-pt-rq-b', {$bkId}, 'vnpay', 'V3', 'v1', 'w4test-mr-rq2', "
                    . "100000, 'VND', 'pending', 'w4test-req-rq-shared', 'k1')"
                );
                $this->fail('Insert trùng request_id phải ném PDOException');
            } catch (PDOException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown);
            $this->assertSame('23000', $thrown->errorInfo[0] ?? null,
                'SQLSTATE phải 23000 (integrity constraint violation)');
            $this->assertSame(1062, (int) ($thrown->errorInfo[1] ?? 0),
                'MySQL driver code phải 1062 (Duplicate entry)');
            $this->assertStringContainsString(
                'uq_payment_transactions_request_id',
                $thrown->getMessage(),
                'Message phải chứa tên UQ uq_payment_transactions_request_id'
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 9. SET NULL — payment_reviews.resolved_by SET NULL khi xóa user
    // ==============================================================
    public function testPaymentReviewsResolvedBySetNullOnUserDelete(): void
    {
        $this->pdo->beginTransaction();
        try {
            // Tạo user tạm trong transaction (sẽ ROLLBACK — user biến mất).
            $this->pdo->exec(
                "INSERT INTO users (email, password_hash, full_name, status) "
                . "VALUES ('w4test-resolver@x.com', 'x', 'Resolver', 'active')"
            );
            $userId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-rv1', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, "
                . "captured_amount_vnd, currency, status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-rv1', {$bkId}, 'momo', 'M1', 'v1', 'w4test-mr-rv1', "
                . "100000, 100000, 'VND', 'succeeded', 'w4test-req-rv1', 'k1')"
            );
            $ptId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO payment_reviews (transaction_id, reason, status, resolved_by) "
                . "VALUES ({$ptId}, 'late_capture', 'open', {$userId})"
            );
            $rvId = (int) $this->pdo->lastInsertId();
            // Xóa user → SET NULL.
            $this->pdo->exec("DELETE FROM users WHERE id = {$userId}");
            $row = $this->pdo->query(
                "SELECT resolved_by FROM payment_reviews WHERE id = {$rvId}"
            )->fetch(PDO::FETCH_ASSOC);
            $this->assertNull(
                $row['resolved_by'],
                'payment_reviews.resolved_by phải SET NULL khi user bị xóa'
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 10. CASCADE — booking_access_tokens xóa theo booking
    // ==============================================================
    public function testBookingAccessTokensCascadeOnBookingDelete(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-cas', {$this->open1ShowtimeId}, 'X', 'x@x.com', "
                . "100000, 100000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO booking_access_tokens (booking_id, token_hash, purpose, expires_at) "
                . "VALUES ({$bkId}, UNHEX(SHA2('w4test-tok-cas',256)), 'view_booking', "
                . "UTC_TIMESTAMP(6) + INTERVAL 1 HOUR)"
            );
            $this->pdo->exec("DELETE FROM bookings WHERE id = {$bkId}");
            $count = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM booking_access_tokens WHERE booking_id = {$bkId}"
            )->fetchColumn();
            $this->assertSame(
                0, $count,
                'booking_access_tokens phải CASCADE theo bookings khi booking bị xóa'
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ==============================================================
    // 11. Positive — 1 happy path insert cho mỗi bảng đợt 4 + reverse FK
    // ==============================================================
    public function testPositiveInsertFullWave4Flow(): void
    {
        $this->pdo->beginTransaction();
        try {
            // Tạo booking + booking_item.
            $this->pdo->exec(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, "
                . "subtotal_vnd, total_vnd, currency, status, expires_at) "
                . "VALUES ('w4test-bk-pos', {$this->open1ShowtimeId}, 'Pos', 'pos@x.com', "
                . "50000, 50000, 'VND', 'pending_payment', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
            );
            $bkId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO booking_items (booking_id, showtime_id, seat_id, "
                . "seat_code_snapshot, seat_type_snapshot, ticket_type_snapshot, "
                . "unit_price_vnd, final_price_vnd) "
                . "VALUES ({$bkId}, {$this->open1ShowtimeId}, {$this->showtimeSeatIds[0]}, "
                . "'A1', 'standard', 'standard', 50000, 50000)"
            );
            $biId = (int) $this->pdo->lastInsertId();

            // 1) payment_transactions succeeded + captured_amount_vnd.
            $this->pdo->exec(
                "INSERT INTO payment_transactions (public_code, booking_id, provider, "
                . "merchant_account_code, protocol_version, merchant_ref, amount_vnd, "
                . "captured_amount_vnd, currency, status, request_id, encryption_key_id) "
                . "VALUES ('w4test-pt-pos', {$bkId}, 'vnpay', 'VNPAY-P1', 'v1', "
                . "'w4test-mr-pos', 50000, 50000, 'VND', 'succeeded', 'w4test-req-pos', 'k1')"
            );
            $ptId = (int) $this->pdo->lastInsertId();

            // 2) payment_notifications.
            $this->pdo->exec(
                "INSERT INTO payment_notifications (provider, event_key, merchant_ref, "
                . "transaction_id, source, signature_valid, payload_hash, safe_payload, received_at) "
                . "VALUES ('vnpay', UNHEX(SHA2('w4test-evt-1',256)), 'w4test-mr-pos', "
                . "{$ptId}, 'ipn', 1, UNHEX(SHA2('w4test-ph-1',256)), "
                . "JSON_OBJECT('ok', true), UTC_TIMESTAMP(6))"
            );

            // 3) payment_reviews (resolved_by NULL = chưa gán).
            $this->pdo->exec(
                "INSERT INTO payment_reviews (transaction_id, reason, status) "
                . "VALUES ({$ptId}, 'amount_mismatch', 'open')"
            );

            // 4) refunds manual mode.
            $this->pdo->exec(
                "INSERT INTO refunds (public_code, transaction_id, amount_vnd, currency, "
                . "refund_ref, provider, merchant_account_code, execution_mode, reason, status) "
                . "VALUES ('w4test-rf-pos', {$ptId}, 50000, 'VND', 'w4test-rfn-pos', "
                . "'vnpay', 'VNPAY-P1', 'manual', 'test', 'requested')"
            );

            // 5) tickets — composite FK cùng booking_item.
            $this->pdo->exec(
                "INSERT INTO tickets (public_code, booking_item_id, booking_id, showtime_id, "
                . "seat_id, qr_token_hash, qr_token_ciphertext, state, qr_key_id, issued_at) "
                . "VALUES ('w4test-tk-pos', {$biId}, {$bkId}, {$this->open1ShowtimeId}, "
                . "{$this->showtimeSeatIds[0]}, UNHEX(SHA2('w4test-qr-pos',256)), 'AAEC', "
                . "'issued', 'k1', UTC_TIMESTAMP(6))"
            );

            // 6) booking_access_tokens.
            $this->pdo->exec(
                "INSERT INTO booking_access_tokens (booking_id, token_hash, purpose, expires_at) "
                . "VALUES ({$bkId}, UNHEX(SHA2('w4test-tok-pos',256)), 'view_booking', "
                . "UTC_TIMESTAMP(6) + INTERVAL 1 HOUR)"
            );

            // 7) outbox_messages.
            $this->pdo->exec(
                "INSERT INTO outbox_messages (event_type, aggregate_type, aggregate_id, "
                . "dedupe_key, payload_ciphertext, key_id, status, attempts, available_at, created_at) "
                . "VALUES ('w4test.evt', 'w4test.agg', {$bkId}, 'w4test-dk-pos', 'AAEC', 'k1', "
                . "'pending', 0, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            );

            // 8) idempotency_keys.
            $this->pdo->exec(
                "INSERT INTO idempotency_keys (actor_scope_hash, route, key_hash, request_hash, "
                . "status, expires_at) "
                . "VALUES (UNHEX(SHA2('w4test-act-pos',256)), 'w4test.route', "
                . "UNHEX(SHA2('w4test-key-pos',256)), UNHEX(SHA2('w4test-req-pos',256)), "
                . "'completed', UTC_TIMESTAMP(6) + INTERVAL 1 HOUR)"
            );

            // 9) audit_logs (actor_user_id NULL = system actor).
            $this->pdo->exec(
                "INSERT INTO audit_logs (actor_user_id, actor_kind, action, entity_type, "
                . "entity_id, created_at) "
                . "VALUES (NULL, 'system', 'w4test.act', 'w4test.entity', {$bkId}, "
                . "UTC_TIMESTAMP(6))"
            );

            // 10) Reverse FK happy path — set bookings.confirmed_payment_id
            // trỏ tới payment_transactions của cùng booking, status confirmed.
            $this->pdo->exec(
                "UPDATE bookings SET confirmed_payment_id = {$ptId}, "
                . "status = 'confirmed', confirmed_at = UTC_TIMESTAMP(6) "
                . "WHERE id = {$bkId}"
            );

            // Verify counts.
            $this->assertSame(1, (int) $this->pdo->query(
                "SELECT COUNT(*) FROM payment_notifications WHERE transaction_id = {$ptId}"
            )->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query(
                "SELECT COUNT(*) FROM payment_reviews WHERE transaction_id = {$ptId}"
            )->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query(
                "SELECT COUNT(*) FROM refunds WHERE transaction_id = {$ptId}"
            )->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query(
                "SELECT COUNT(*) FROM tickets WHERE booking_item_id = {$biId}"
            )->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query(
                "SELECT COUNT(*) FROM booking_access_tokens WHERE booking_id = {$bkId}"
            )->fetchColumn());
            $row = $this->pdo->query(
                "SELECT confirmed_payment_id, status FROM bookings WHERE id = {$bkId}"
            )->fetch(PDO::FETCH_ASSOC);
            $this->assertSame((string) $ptId, (string) $row['confirmed_payment_id']);
            $this->assertSame('confirmed', $row['status']);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    private function beginTransaction(): void
    {
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
        }
    }
}
