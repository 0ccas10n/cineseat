<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** Các locking read/write chỉ dùng trong transaction PaymentService đã khóa booking. */
final class PaymentTransaction extends Model
{
    private const COLUMNS = 'id, public_code, booking_id, provider, merchant_account_code,
                    protocol_version, merchant_ref, gateway_transaction_id, amount_vnd,
                    captured_amount_vnd, currency, status, gateway_expires_at, local_closed_at,
                    request_id, provider_created_at, provider_created_at_raw,
                    payment_url_ciphertext, encryption_key_id, provider_paid_at,
                    captured_observed_at, last_queried_at, next_reconcile_at,
                    reconciliation_state, reconcile_locked_until, reconcile_locked_by,
                    failure_code, version, active_booking_id, created_at, updated_at';

    /**
     * @param array{publicCode:string,bookingId:int,provider:string,merchantAccountCode:string,
     *              protocolVersion:string,merchantRef:string,amountVnd:int,requestId:string,
     *              encryptionKeyId:string,now:string} $row
     */
    public function insertCreating(array $row): int
    {
        $this->execute(
            "INSERT INTO payment_transactions (public_code, booking_id, provider, merchant_account_code,
                    protocol_version, merchant_ref, amount_vnd, currency, status, request_id,
                    encryption_key_id, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'VND', 'creating', ?, ?, ?, ?)",
            [
                $row['publicCode'], $row['bookingId'], $row['provider'], $row['merchantAccountCode'],
                $row['protocolVersion'], $row['merchantRef'], $row['amountVnd'], $row['requestId'],
                $row['encryptionKeyId'], $row['now'], $row['now'],
            ]
        );
        return (int) $this->lastInsertId();
    }

    /** Khóa attempt đang xử lý (creating/pending/unknown) của booking, nếu có — trước khi insert mới. */
    public function lockActiveByBookingId(int $bookingId): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM payment_transactions
             WHERE booking_id = ? AND active_booking_id IS NOT NULL LIMIT 1 FOR UPDATE',
            [$bookingId]
        );
    }

    /** Chỉ cập nhật nếu còn `creating` — không đè nếu IPN đã vượt (chưa có IPN ở M2a, vẫn đúng ngay). */
    public function markPending(
        int $id,
        string $redirectUrlCiphertext,
        string $encryptionKeyId,
        ?string $gatewayTransactionId,
        string $now
    ): int {
        return $this->execute(
            "UPDATE payment_transactions
             SET status = 'pending', payment_url_ciphertext = ?, encryption_key_id = ?,
                 gateway_transaction_id = ?, version = version + 1, updated_at = ?
             WHERE id = ? AND status = 'creating'",
            [$redirectUrlCiphertext, $encryptionKeyId, $gatewayTransactionId, $now, $id]
        );
    }

    public function markFailed(int $id, string $now): int
    {
        return $this->execute(
            "UPDATE payment_transactions SET status = 'failed', version = version + 1, updated_at = ?
             WHERE id = ? AND status = 'creating'",
            [$now, $id]
        );
    }

    public function markUnknown(int $id, string $now): int
    {
        return $this->execute(
            "UPDATE payment_transactions SET status = 'unknown', version = version + 1, updated_at = ?
             WHERE id = ? AND status = 'creating'",
            [$now, $id]
        );
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        return $this->fetchOne('SELECT ' . self::COLUMNS . ' FROM payment_transactions WHERE id = ? LIMIT 1', [$id]);
    }
}
