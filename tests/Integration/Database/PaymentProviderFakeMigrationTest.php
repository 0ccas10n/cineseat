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
 * Migration 009 (M2a, Q7): provider `fake` ở payment_transactions/refunds, CHECK mới
 * `ck_refunds_provider`, cột generated `active_booking_id` + UQ (một attempt
 * creating/pending/unknown mỗi booking).
 *
 * Kiểm trạng thái schema SAU khi up (khuôn HoldActiveSessionMigrationTest): chỉ chạy trên
 * cinema_booking_test, mọi DML trong một transaction và ROLLBACK ở tearDown. Preflight up,
 * từ chối down và round-trip up→down→up đổi schema dùng chung nên không nằm trong suite
 * mặc định — kiểm bằng runtime riêng có ghi chép (HANDOFF Phiên 61).
 */
final class PaymentProviderFakeMigrationTest extends TestCase
{
    private PDO $pdo;
    private int $showtimeId;
    private int $sequence = 0;

    protected function setUp(): void
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = 'cinema_booking_test';
        $this->pdo = (new Database($config))->pdo();
        $this->assertSame('cinema_booking_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());

        $statement = $this->pdo->prepare('SELECT id FROM showtimes WHERE movie_title_snapshot = ? LIMIT 1');
        $statement->execute(['w2show-open-1']);
        $this->showtimeId = (int) $statement->fetchColumn();
        $this->assertGreaterThan(0, $this->showtimeId, 'Cần suất fixture w2show-open-1 từ seed đợt 2.');
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /** Migration payOS (M4, Q17) nới hai CHECK thêm một giá trị; thứ tự giữ nguyên. */
    public function testProviderChecksAllowFakeAndPayos(): void
    {
        $expected = ['momo', 'vnpay', 'fake', 'payos'];
        $this->assertSame($expected, $this->providersInCheck('ck_payment_transactions_provider'));
        $this->assertSame($expected, $this->providersInCheck('ck_refunds_provider'));
    }

    public function testPayosAcceptedForPaymentAndRefund(): void
    {
        $paymentId = $this->insertPayment($this->insertBooking(), 'payos', 'succeeded', 100000);
        $this->insertRefund($paymentId, 'payos');

        $count = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM refunds r JOIN payment_transactions p ON p.id = r.transaction_id
             WHERE p.id = {$paymentId} AND p.provider = 'payos' AND r.provider = 'payos'"
        )->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testFakeProviderAcceptedForPaymentAndRefund(): void
    {
        $bookingId = $this->insertBooking();
        $paymentId = $this->insertPayment($bookingId, 'fake', 'succeeded', 100000);
        $this->insertRefund($paymentId, 'fake');

        $count = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM refunds r JOIN payment_transactions p ON p.id = r.transaction_id
             WHERE p.id = {$paymentId} AND p.provider = 'fake' AND r.provider = 'fake'"
        )->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testUnknownProviderRejectedInRefunds(): void
    {
        $paymentId = $this->insertPayment($this->insertBooking(), 'momo', 'succeeded', 100000);

        $error = $this->catchPdo(fn () => $this->insertRefund($paymentId, 'stripe'));
        $this->assertStringContainsString('ck_refunds_provider', $error->getMessage());
    }

    public function testUnknownProviderStillRejectedInPayments(): void
    {
        $bookingId = $this->insertBooking();

        $error = $this->catchPdo(fn () => $this->insertPayment($bookingId, 'stripe', 'pending', null));
        $this->assertStringContainsString('ck_payment_transactions_provider', $error->getMessage());
    }

    public function testActiveBookingIdColumnIsGeneratedAndUnique(): void
    {
        $column = $this->pdo->query(
            "SELECT COLUMN_TYPE, IS_NULLABLE, EXTRA, GENERATION_EXPRESSION
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_transactions'
               AND COLUMN_NAME = 'active_booking_id'"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($column, 'Thiếu cột payment_transactions.active_booking_id.');
        $this->assertSame('bigint unsigned', $column['COLUMN_TYPE']);
        $this->assertSame('YES', $column['IS_NULLABLE']);
        $this->assertSame('STORED GENERATED', $column['EXTRA']);
        foreach (['creating', 'pending', 'unknown', 'booking_id'] as $needle) {
            $this->assertStringContainsString($needle, (string) $column['GENERATION_EXPRESSION']);
        }

        $index = $this->pdo->query(
            "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols, MIN(NON_UNIQUE) AS non_unique
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_transactions'
               AND INDEX_NAME = 'uq_payment_transactions_active_booking'"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('active_booking_id', $index['cols']);
        $this->assertSame('0', (string) $index['non_unique']);
    }

    public function testGeneratedValueFollowsStatus(): void
    {
        $bookingId = $this->insertBooking();
        $paymentId = $this->insertPayment($bookingId, 'fake', 'creating', null);
        $this->assertSame((string) $bookingId, $this->activeBookingOf($paymentId));

        foreach (['pending', 'unknown'] as $status) {
            $this->pdo->exec("UPDATE payment_transactions SET status = '{$status}' WHERE id = {$paymentId}");
            $this->assertSame((string) $bookingId, $this->activeBookingOf($paymentId), $status);
        }
        $this->pdo->exec("UPDATE payment_transactions SET status = 'failed' WHERE id = {$paymentId}");
        $this->assertNull($this->activeBookingOf($paymentId));
    }

    public function testSecondActiveAttemptForSameBookingRejected(): void
    {
        $bookingId = $this->insertBooking();
        $this->insertPayment($bookingId, 'fake', 'creating', null);

        $error = $this->catchPdo(fn () => $this->insertPayment($bookingId, 'fake', 'pending', null));
        $this->assertSame('23000', $error->errorInfo[0] ?? null);
        $this->assertSame(1062, (int) ($error->errorInfo[1] ?? 0));
        $this->assertStringContainsString('uq_payment_transactions_active_booking', $error->getMessage());
    }

    public function testClosedAttemptsDoNotBlockNewActiveAttempt(): void
    {
        $bookingId = $this->insertBooking();
        $this->insertPayment($bookingId, 'fake', 'failed', null);
        $this->insertPayment($bookingId, 'fake', 'expired', null);
        $first = $this->insertPayment($bookingId, 'fake', 'creating', null);

        // Attempt thắng chuyển succeeded rời tập active ⇒ attempt mới cùng booking vẫn ghi được.
        $this->pdo->exec(
            "UPDATE payment_transactions SET status = 'succeeded', captured_amount_vnd = amount_vnd WHERE id = {$first}"
        );
        $this->insertPayment($bookingId, 'fake', 'pending', null);

        $active = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM payment_transactions WHERE booking_id = {$bookingId} AND active_booking_id IS NOT NULL"
        )->fetchColumn();
        $this->assertSame(1, $active);
    }

    public function testOtherBookingsKeepTheirOwnActiveAttempt(): void
    {
        $this->insertPayment($this->insertBooking(), 'fake', 'pending', null);
        $this->insertPayment($this->insertBooking(), 'fake', 'pending', null);
        $this->addToAssertionCount(1);
    }

    /** @return list<string> */
    private function providersInCheck(string $name): array
    {
        $statement = $this->pdo->prepare(
            'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?'
        );
        $statement->execute([$name]);
        $clause = $statement->fetchColumn();
        $this->assertIsString($clause, "Thiếu CHECK {$name}.");
        // MySQL lưu CHECK_CLAUSE dạng `_utf8mb4\'momo\'` (có backslash trước nháy).
        preg_match_all("/'([a-z]+)\\\\?'/", $clause, $matches);
        return $matches[1];
    }

    private function activeBookingOf(int $paymentId): ?string
    {
        $value = $this->pdo->query("SELECT active_booking_id FROM payment_transactions WHERE id = {$paymentId}")
            ->fetchColumn();
        return $value === null ? null : (string) $value;
    }

    private function insertBooking(): int
    {
        $code = $this->tag('bk');
        $this->pdo->prepare(
            "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email,
                                   subtotal_vnd, total_vnd, currency, status, expires_at)
             VALUES (?, ?, 'W9', 'w9@example.com', 100000, 100000, 'VND', 'pending_payment',
                     UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE)"
        )->execute([$code, $this->showtimeId]);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertPayment(int $bookingId, string $provider, string $status, ?int $captured): int
    {
        $tag = $this->tag('pt');
        $this->pdo->prepare(
            "INSERT INTO payment_transactions (public_code, booking_id, provider, merchant_account_code,
                                               protocol_version, merchant_ref, amount_vnd, captured_amount_vnd,
                                               currency, status, request_id, encryption_key_id)
             VALUES (?, ?, ?, 'W9', 'v1', ?, 100000, ?, 'VND', ?, ?, 'k1')"
        )->execute([$tag, $bookingId, $provider, $tag . '-mr', $captured, $status, $tag . '-rq']);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertRefund(int $paymentId, string $provider): void
    {
        $tag = $this->tag('rf');
        $this->pdo->prepare(
            "INSERT INTO refunds (public_code, transaction_id, amount_vnd, currency, refund_ref, provider,
                                  merchant_account_code, reason, status)
             VALUES (?, ?, 50000, 'VND', ?, ?, 'W9', 'w9test', 'requested')"
        )->execute([$tag, $paymentId, $tag . '-ref', $provider]);
    }

    private function tag(string $kind): string
    {
        $this->sequence++;
        return 'w9test-' . $kind . '-' . bin2hex(random_bytes(4)) . '-' . $this->sequence;
    }

    /** @param callable():mixed $work */
    private function catchPdo(callable $work): PDOException
    {
        try {
            $work();
        } catch (PDOException $e) {
            return $e;
        }
        $this->fail('Phải ném PDOException.');
    }
}
