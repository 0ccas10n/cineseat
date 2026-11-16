<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/**
 * PaymentNotification (M2b, TASKS 9.9) — cổng dedupe IPN/query qua UQ (provider,event_key).
 *
 * `insertReceived()` là câu ghi SAU khi đã khóa showtime→booking→attempt (D7 M2b, sửa sau
 * góp ý người dùng) — KHÔNG phải câu ghi đầu transaction, vì FK → payment_transactions khiến
 * InnoDB đặt khóa chia sẻ lên dòng attempt ngay lúc insert, phải khóa attempt trước đó.
 */
final class PaymentNotification extends Model
{
    private const COLUMNS = 'id, provider, event_key, merchant_ref, transaction_id, source,
                    observed_amount_vnd, signature_valid, payload_hash, safe_payload,
                    received_at, processed_at, result_code, created_at, updated_at';

    /**
     * @param array{provider:string,eventKey:string,merchantRef:string,transactionId:?int,
     *              source:string,observedAmountVnd:int,signatureValid:bool,payloadHash:string,
     *              safePayload:string,now:string} $row
     */
    public function insertReceived(array $row): int
    {
        $this->execute(
            "INSERT INTO payment_notifications (provider, event_key, merchant_ref, transaction_id,
                    source, observed_amount_vnd, signature_valid, payload_hash, safe_payload,
                    received_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $row['provider'], $row['eventKey'], $row['merchantRef'], $row['transactionId'],
                $row['source'], $row['observedAmountVnd'], $row['signatureValid'] ? 1 : 0,
                $row['payloadHash'], $row['safePayload'], $row['now'], $row['now'], $row['now'],
            ]
        );
        return (int) $this->lastInsertId();
    }

    public function markProcessed(int $id, string $resultCode, string $now): int
    {
        return $this->execute(
            'UPDATE payment_notifications SET processed_at = ?, result_code = ?, updated_at = ? WHERE id = ?',
            [$now, $resultCode, $now, $id]
        );
    }

    /** Đọc lại sau khi insert trùng khóa (D7) — KHÔNG khóa, transaction đã rollback trước đó. */
    public function findByProviderEventKey(string $provider, string $eventKeyBinary): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM payment_notifications
             WHERE provider = ? AND event_key = ? LIMIT 1',
            [$provider, $eventKeyBinary]
        );
    }

    /** Sau khóa showtime/booking/attempt, đọc dòng dedupe để replay hoặc xử lý legacy. */
    public function lockByProviderEventKey(string $provider, string $eventKeyBinary): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM payment_notifications
             WHERE provider = ? AND event_key = ? LIMIT 1 FOR UPDATE',
            [$provider, $eventKeyBinary]
        );
    }
}
