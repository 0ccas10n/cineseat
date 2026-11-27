<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * Câu đọc, khóa và ghi attempt thanh toán trên connection được tiêm; trả giá trị thô của driver.
 * Locking read và câu ghi chỉ dùng trong transaction đã khóa suất → đơn (database-design.md dòng 128).
 */
final class PaymentQueries
{
    private const COLUMNS = [
        'id', 'public_code', 'booking_id', 'provider', 'merchant_account_code', 'protocol_version',
        'merchant_ref', 'gateway_transaction_id', 'amount_vnd', 'captured_amount_vnd', 'currency', 'status',
        'gateway_expires_at', 'local_closed_at', 'request_id', 'provider_created_at', 'provider_created_at_raw',
        'payment_url_ciphertext', 'encryption_key_id', 'provider_paid_at', 'captured_observed_at',
        'last_queried_at', 'next_reconcile_at', 'reconciliation_state', 'reconcile_locked_until',
        'reconcile_locked_by', 'failure_code', 'version', 'active_booking_id', 'created_at', 'updated_at',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /** Một consistent read cho owner, đồng hồ DB và attempt được ưu tiên. @return array<string,mixed>|null */
    public function statusSnapshot(string $bookingCode): ?array
    {
        return self::row($this->connection->selectOne(
            "SELECT b.public_code AS booking_code,b.user_id,b.session_id,b.status AS booking_status,
                    b.expires_at,UTC_TIMESTAMP(6) AS server_now,p.public_code AS payment_code,
                    p.status AS payment_status,p.provider,p.reconciliation_state,
                    EXISTS(SELECT 1 FROM payment_reviews r JOIN payment_transactions rp ON rp.id=r.transaction_id
                           WHERE rp.booking_id=b.id AND r.status='open') AS open_review
             FROM bookings b LEFT JOIN payment_transactions p ON p.id=COALESCE(b.confirmed_payment_id,
                (SELECT a.id FROM payment_transactions a WHERE a.booking_id=b.id
                 ORDER BY (a.active_booking_id IS NOT NULL) DESC,a.id DESC LIMIT 1))
             WHERE b.public_code=? LIMIT 1",
            [$bookingCode]
        ));
    }

    /** Replay đọc ciphertext cùng owner/thời hạn trong một snapshot, không khóa. @return array<string,mixed>|null */
    public function replaySnapshot(int $attemptId): ?array
    {
        return self::row($this->connection->selectOne(
            'SELECT p.*,b.user_id,b.session_id,b.status AS booking_status,b.expires_at AS booking_expires_at,
                    s.sales_close_at,UTC_TIMESTAMP(6) AS server_now
             FROM payment_transactions p JOIN bookings b ON b.id=p.booking_id
             JOIN showtimes s ON s.id=b.showtime_id WHERE p.id=? LIMIT 1',
            [$attemptId]
        ));
    }

    /** @return array<string,mixed>|null */
    public function find(int $attemptId): ?array
    {
        return self::row($this->attempts()->where('id', $attemptId)->first());
    }

    /** Đọc không khóa để tra `booking_id` trước khi mở transaction. @return array<string,mixed>|null */
    public function findByMerchantRef(string $provider, string $merchantAccountCode, string $merchantRef): ?array
    {
        return self::row($this->attempts()
            ->where('provider', $provider)
            ->where('merchant_account_code', $merchantAccountCode)
            ->where('merchant_ref', $merchantRef)
            ->first());
    }

    private function attempts(): Builder
    {
        return $this->connection->table('payment_transactions')->select(self::COLUMNS);
    }

    /** @return array<string,mixed>|null */
    private static function row(?object $row): ?array
    {
        return $row === null ? null : (array) $row;
    }
}
