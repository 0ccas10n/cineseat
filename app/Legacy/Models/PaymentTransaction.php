<?php

declare(strict_types=1);

namespace App\Legacy\Models;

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

    /** Một consistent read cho owner, đồng hồ DB và attempt được ưu tiên. */
    public function findBookingStatusSnapshot(string $bookingCode): ?array
    {
        return $this->fetchOne(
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
        );
    }

    /** Replay đọc ciphertext cùng owner/thời hạn trong một snapshot, không khóa. */
    public function findReplaySnapshot(int $attemptId): ?array
    {
        return $this->fetchOne(
            'SELECT p.*,b.user_id,b.session_id,b.status AS booking_status,b.expires_at AS booking_expires_at,
                    s.sales_close_at,UTC_TIMESTAMP(6) AS server_now
             FROM payment_transactions p JOIN bookings b ON b.id=p.booking_id
             JOIN showtimes s ON s.id=b.showtime_id WHERE p.id=? LIMIT 1',
            [$attemptId]
        );
    }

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

    /** Khóa attempt theo id (applyVerified, sau khi đã khóa showtime→booking — D6/D7 M2b). */
    public function lockById(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM payment_transactions WHERE id = ? LIMIT 1 FOR UPDATE',
            [$id]
        );
    }

    /** Khóa toàn bộ attempt theo ID trước ghế/review, kể cả attempt terminal nhận tiền muộn. */
    public function lockByBookingId(int $bookingId): array
    {
        return $this->lockByBookingIds([$bookingId]);
    }

    /** @param list<int> $bookingIds */
    public function lockByBookingIds(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }
        return $this->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM payment_transactions WHERE booking_id IN ('
            . implode(', ', array_fill(0, count($bookingIds), '?')) . ') ORDER BY id ASC FOR UPDATE',
            $bookingIds
        );
    }

    /** Local close không chứng minh provider chưa thu; giữ lịch đối soát ref cũ. @param list<int> $ids */
    public function closeActive(array $ids, string $now): int
    {
        if ($ids === []) {
            return 0;
        }
        return $this->execute(
            "UPDATE payment_transactions SET status = 'expired', local_closed_at = COALESCE(local_closed_at, ?),
             reconciliation_state = 'pending', next_reconcile_at = ?, reconcile_locked_until = NULL,
             reconcile_locked_by = NULL, version = version + 1, updated_at = ? WHERE id IN ("
            . implode(', ', array_fill(0, count($ids), '?')) . ") AND status IN ('creating', 'pending', 'unknown')",
            [$now, $now, $now, ...$ids]
        );
    }

    /**
     * Đọc KHÔNG khóa để tra `booking_id`/`showtime_id` từ merchant_ref TRƯỚC khi mở
     * transaction (database-design.md dòng 128: "tra ID trước bằng đọc không khóa").
     */
    public function findByProviderMerchantRef(string $provider, string $merchantAccountCode, string $merchantRef): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM payment_transactions
             WHERE provider = ? AND merchant_account_code = ? AND merchant_ref = ? LIMIT 1',
            [$provider, $merchantAccountCode, $merchantRef]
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

    /** IPN có thể đến khi create còn đang chờ response; không bỏ sót capture sớm. */
    public function markSucceeded(
        int $id,
        int $capturedAmountVnd,
        ?string $gatewayTransactionId,
        ?string $providerPaidAt,
        string $now
    ): int {
        // Review độc lập (F2): COALESCE — notification xác nhận không mang gateway_transaction_id
        // (NULL) không được xóa giá trị markPending đã lưu trước đó (khóa UQ provider+merchant_
        // account+gateway_tx dùng cột này để đối soát; adapter thật M3/M4 có thể hợp lệ không gửi
        // lại id trong IPN xác nhận).
        return $this->execute(
            "UPDATE payment_transactions
             SET status = 'succeeded', captured_amount_vnd = ?, captured_observed_at = ?,
                 provider_paid_at = ?, local_closed_at = ?,
                 gateway_transaction_id = COALESCE(?, gateway_transaction_id),
                 version = version + 1, updated_at = ?
             WHERE id = ? AND status IN ('creating', 'pending', 'unknown')",
            [$capturedAmountVnd, $now, $providerPaidAt, $now, $gatewayTransactionId, $now, $id]
        );
    }

    /**
     * `creating`/`pending`/`unknown` → `failed` khi gateway báo thất bại rõ ràng qua notification
     * (applyVerified) — khác `markFailed()` chỉ chuyển từ `creating` (startAttempt, M2a).
     */
    public function markFailedByNotification(int $id, string $now): int
    {
        return $this->execute(
            "UPDATE payment_transactions SET status = 'failed', version = version + 1, updated_at = ?
             WHERE id = ? AND status IN ('creating', 'pending', 'unknown')",
            [$now, $id]
        );
    }

    /** Capture xác minh đến sau nhãn terminal: đổi status và số tiền trong cùng UPDATE để giữ CHECK. */
    public function markSucceededFromTerminal(
        int $id,
        int $capturedAmountVnd,
        ?string $gatewayTransactionId,
        ?string $providerPaidAt,
        string $now
    ): int {
        return $this->execute(
            "UPDATE payment_transactions
             SET status = 'succeeded', captured_amount_vnd = ?, captured_observed_at = ?,
                 provider_paid_at = ?, local_closed_at = ?,
                 gateway_transaction_id = COALESCE(?, gateway_transaction_id),
                 version = version + 1, updated_at = ?
             WHERE id = ? AND status IN ('failed','expired') AND captured_amount_vnd IS NULL",
            [$capturedAmountVnd, $now, $providerPaidAt, $now, $gatewayTransactionId, $now, $id]
        );
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        return $this->fetchOne('SELECT ' . self::COLUMNS . ' FROM payment_transactions WHERE id = ? LIMIT 1', [$id]);
    }

    /** Caller đã giữ khóa attempt; thay state sẽ vô hiệu lease cũ nếu có. */
    public function setReconciliation(int $id, string $state, ?string $nextAt, string $now): int
    {
        return $this->execute(
            'UPDATE payment_transactions SET reconciliation_state = ?, next_reconcile_at = ?,
             reconcile_locked_until = NULL, reconcile_locked_by = NULL, version = version + 1, updated_at = ? WHERE id = ?',
            [$state, $nextAt, $now, $id]
        );
    }

    /** Cold scan; NULL đến hạn ngay, dùng created_at để không mất thứ tự chờ. @return list<int> */
    public function findDueReconcileIds(string $now, int $limit, int $creatingGraceSeconds): array
    {
        return array_map(static fn (array $row): int => (int) $row['id'], $this->fetchAll(
            "SELECT p.id FROM payment_transactions p WHERE p.reconciliation_state = 'pending'
             AND (p.next_reconcile_at IS NULL OR p.next_reconcile_at <= ?)
             AND (p.reconcile_locked_until IS NULL OR p.reconcile_locked_until <= ?)
             AND (p.status <> 'creating' OR p.created_at <= DATE_SUB(?, INTERVAL ? SECOND))
             AND NOT EXISTS (SELECT 1 FROM payment_notifications n WHERE n.transaction_id=p.id
                             AND n.result_code='deferred_review')
             ORDER BY COALESCE(p.next_reconcile_at, p.created_at), p.id LIMIT " . $limit,
            [$now, $now, $now, $creatingGraceSeconds]
        ));
    }

    public function claimReconcile(int $id, string $owner, string $now, string $until): int
    {
        return $this->execute(
            "UPDATE payment_transactions SET reconcile_locked_by=?, reconcile_locked_until=?,
             version=version+1, updated_at=? WHERE id=? AND reconciliation_state='pending'
             AND (reconcile_locked_until IS NULL OR reconcile_locked_until <= ?)",
            [$owner, $until, $now, $id, $now]
        );
    }

    /** Owner còn hạn là fencing; token cũ không được ghi hoặc xóa lease của người mới. */
    public function finishReconcile(int $id, string $owner, string $state, ?string $nextAt, string $now): int
    {
        return $this->execute(
            'UPDATE payment_transactions SET reconciliation_state=?, next_reconcile_at=?,
             reconcile_locked_by=NULL, reconcile_locked_until=NULL, version=version+1, updated_at=?
             WHERE id=? AND reconcile_locked_by=? AND reconcile_locked_until > ?',
            [$state, $nextAt, $now, $id, $owner, $now]
        );
    }

    public function stampQueried(int $id, string $owner, string $now): int
    {
        return $this->execute(
            'UPDATE payment_transactions SET last_queried_at=?, version=version+1, updated_at=?
             WHERE id=? AND reconcile_locked_by=? AND reconcile_locked_until > ?',
            [$now, $now, $id, $owner, $now]
        );
    }

    /** Provider đã nhận creating, nhưng query không cung cấp URL thanh toán. */
    public function markQueryPending(int $id, string $now): int
    {
        return $this->execute(
            "UPDATE payment_transactions SET status='pending', version=version+1, updated_at=?
             WHERE id=? AND status='creating'", [$now, $id]
        );
    }
}
