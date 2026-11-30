<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * Câu đọc, khóa và ghi các bảng đi kèm attempt: notification, review, refund, vé và token xem đơn.
 * Caller (PaymentService, PaymentReconciler) giữ transaction và đã khóa suất → đơn → attempt trước câu ghi.
 */
final class PaymentRecordQueries
{
    private const NOTIFICATION_COLUMNS = [
        'id', 'provider', 'event_key', 'merchant_ref', 'transaction_id', 'source', 'observed_amount_vnd',
        'signature_valid', 'payload_hash', 'safe_payload', 'received_at', 'processed_at', 'result_code',
        'created_at', 'updated_at',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    // ==============================================================
    // payment_notifications
    // ==============================================================

    /**
     * FK tới `payment_transactions` khiến InnoDB khóa chia sẻ dòng attempt ngay lúc INSERT: caller phải khóa
     * attempt trước.
     *
     * @param array{provider:string,eventKey:string,merchantRef:string,transactionId:?int,source:string,
     *              observedAmountVnd:?int,signatureValid:bool,payloadHash:string,safePayload:string,now:string} $row
     */
    public function insertNotification(array $row): int
    {
        return $this->insert(
            'INSERT INTO payment_notifications (provider, event_key, merchant_ref, transaction_id,
                    source, observed_amount_vnd, signature_valid, payload_hash, safe_payload,
                    received_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $row['provider'], $row['eventKey'], $row['merchantRef'], $row['transactionId'],
                $row['source'], $row['observedAmountVnd'], $row['signatureValid'] ? 1 : 0,
                $row['payloadHash'], $row['safePayload'], $row['now'], $row['now'], $row['now'],
            ]
        );
    }

    public function markNotificationProcessed(int $id, string $resultCode, string $now): int
    {
        return $this->connection->affectingStatement(
            'UPDATE payment_notifications SET processed_at = ?, result_code = ?, updated_at = ? WHERE id = ?',
            [$now, $resultCode, $now, $id]
        );
    }

    /** Sau khóa suất/đơn/attempt, đọc dòng dedupe để replay hoặc xử lý legacy. @return array<string,mixed>|null */
    public function lockNotification(string $provider, string $eventKey): ?array
    {
        return self::row($this->connection->table('payment_notifications')
            ->select(self::NOTIFICATION_COLUMNS)
            ->where('provider', $provider)
            ->where('event_key', $eventKey)
            ->lockForUpdate()
            ->first());
    }

    /** Đọc dưới mutex suất; audit legacy không được diễn dịch thành bằng chứng tiền. */
    public function hasDeferredReview(int $attemptId): bool
    {
        return $this->connection->table('payment_notifications')
            ->where('transaction_id', $attemptId)
            ->where('result_code', 'deferred_review')
            ->exists();
    }

    /** Safety scan không khóa, chia cùng limit/budget với query candidates. @return list<int> */
    public function deferredAttemptIds(int $limit): array
    {
        return self::ids($this->connection->select(
            "SELECT p.id FROM payment_transactions p WHERE p.reconciliation_state <> 'manual_review'
             AND EXISTS (SELECT 1 FROM payment_notifications n WHERE n.transaction_id = p.id
                         AND n.result_code = 'deferred_review')
             ORDER BY COALESCE(p.next_reconcile_at, p.created_at), p.id LIMIT " . $limit
        ));
    }

    // ==============================================================
    // payment_reviews, refunds
    // ==============================================================

    /** @param array{transactionId:int,reason:string,notes:string,now:string} $row */
    public function insertReview(array $row): int
    {
        return $this->insert(
            "INSERT INTO payment_reviews (transaction_id, reason, status, notes, created_at, updated_at)
             VALUES (?, ?, 'open', ?, ?, ?)",
            [$row['transactionId'], $row['reason'], $row['notes'], $row['now'], $row['now']]
        );
    }

    /** @return array<string,mixed>|null */
    public function lockReview(int $attemptId, string $reason): ?array
    {
        return self::row($this->connection->table('payment_reviews')
            ->select(['id', 'transaction_id', 'reason', 'status', 'resolution_code', 'action_reference'])
            ->where('transaction_id', $attemptId)
            ->where('reason', $reason)
            ->lockForUpdate()
            ->first());
    }

    /**
     * Đơn còn khoản thu chưa xác định (review `unknown_outcome` hoặc `amount_mismatch` chưa `resolved` trên bất kỳ
     * attempt nào; lệch tiền có thu thì đơn đã đóng, nên review này chỉ còn trên đơn chờ khi kết quả không rõ). Gọi trong transaction
     * READ COMMITTED đã khóa suất → đơn: mọi đường ghi review đều cần hai khóa đó nên đọc thường là đủ, không
     * khóa thêm hàng review.
     */
    public function hasUnresolvedCaptureReview(int $bookingId): bool
    {
        return $this->connection->selectOne(
            "SELECT r.id FROM payment_transactions p JOIN payment_reviews r ON r.transaction_id = p.id
             WHERE p.booking_id = ? AND r.status <> 'resolved'
               AND r.reason IN ('unknown_outcome', 'amount_mismatch') LIMIT 1",
            [$bookingId],
            false
        ) !== null;
    }

    /** Đang điều tra hay chờ hoàn tiền vẫn là chưa xong: chỉ `resolved` mới thôi chặn. */
    public function hasUnresolvedReview(int $attemptId): bool
    {
        return $this->connection->table('payment_reviews')
            ->where('transaction_id', $attemptId)
            ->where('status', '<>', 'resolved')
            ->exists();
    }

    /** Mọi review của lượt, đã khóa. @return list<array<string,mixed>> */
    public function lockReviews(int $attemptId): array
    {
        return array_values(array_map(static fn (object $row): array => (array) $row, $this->connection
            ->table('payment_reviews')->select(['id', 'transaction_id', 'reason', 'status'])
            ->where('transaction_id', $attemptId)->orderBy('id')->lockForUpdate()->get()->all()));
    }

    public function markInvestigating(int $reviewId, string $now): int
    {
        return $this->connection->table('payment_reviews')->where('id', $reviewId)->where('status', 'open')
            ->update(['status' => 'investigating', 'updated_at' => $now]);
    }

    public const MANUAL_CAPTURE_NOTE = 'manual_capture';

    /** Đánh dấu review của khoản thu ghi tay, kèm mã tham chiếu bằng chứng của người vận hành. */
    public function annotateReview(int $reviewId, string $reference, string $now): void
    {
        $this->connection->table('payment_reviews')->where('id', $reviewId)->update(
            ['action_reference' => $reference, 'notes' => self::MANUAL_CAPTURE_NOTE, 'updated_at' => $now]
        );
    }

    /** Khoản thu của lượt do người ghi nhận, nên hệ thống chưa từng thấy mã giao dịch của cổng. */
    /**
     * Chứng từ đã đại diện cho khoản thu của lượt khác chưa (không phân biệt hoa thường): mã giao dịch cổng của lượt,
     * hoặc mã đã dùng khi ghi thu tay. Mã ghi tay đọc từ audit vì mã trên review bị ghi đè khi review đóng.
     */
    public function captureReferenceUsed(string $reference, int $attemptId): bool
    {
        $gatewayId = $this->connection->table('payment_transactions')->where('id', '<>', $attemptId)
            ->whereRaw('LOWER(gateway_transaction_id) = LOWER(?)', [$reference])->exists();

        return $gatewayId || $this->manualEvidence($reference, $attemptId)->exists();
    }

    /**
     * Mã giao dịch cổng báo cho `$attempt` đã được nhập làm chứng từ thu tay cho lượt khác **cùng tài khoản cổng**
     * (mã giao dịch chỉ duy nhất trong phạm vi đó).
     *
     * @param array<string,mixed> $attempt
     */
    public function gatewayIdRecordedByHandElsewhere(array $attempt, string $gatewayTransactionId): bool
    {
        return $this->manualEvidence($gatewayTransactionId, (int) $attempt['id'])
            ->whereIn('entity_id', $this->connection->table('payment_transactions')->select('id')
                ->where('provider', $attempt['provider'])
                ->where('merchant_account_code', $attempt['merchant_account_code']))
            ->exists();
    }

    /** Chứng từ thu tay mang mã này của lượt khác; nội dung chỉ nằm ở audit. */
    private function manualEvidence(string $reference, int $attemptId): Builder
    {
        return $this->connection->table('audit_logs')
            ->where('entity_type', 'payment_transaction')
            ->where('action', 'payment_transaction.capture_recorded')
            ->where('entity_id', '<>', $attemptId)
            ->whereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(after_safe, '$.action_reference'))) = LOWER(?)", [$reference]);
    }

    public function isRecordedByHand(int $attemptId): bool
    {
        return $this->connection->table('payment_reviews')
            ->where('transaction_id', $attemptId)->where('notes', self::MANUAL_CAPTURE_NOTE)->exists();
    }

    /** Thông báo mới nhất của lượt (0 nếu chưa có): mốc "người vận hành đã xem tới đâu". */
    public function latestNotificationId(int $attemptId): int
    {
        return (int) $this->connection->table('payment_notifications')->where('transaction_id', $attemptId)->max('id');
    }

    public function closeDeferredNotifications(int $attemptId, string $resultCode, string $now): void
    {
        $this->connection->table('payment_notifications')
            ->where('transaction_id', $attemptId)->where('result_code', 'deferred_review')
            ->update(['result_code' => $resultCode, 'processed_at' => $now, 'updated_at' => $now]);
    }

    /** Đọc không khóa để biết lượt cần khóa trước. @return array<string,mixed>|null */
    public function findReview(int $reviewId): ?array
    {
        return self::row($this->reviewById($reviewId)->first());
    }

    /** @return array<string,mixed>|null */
    public function lockReviewById(int $reviewId): ?array
    {
        return self::row($this->reviewById($reviewId)->lockForUpdate()->first());
    }

    /** Lịch sử lần đóng nằm ở audit; dòng review quay về `open` như chưa đóng. */
    public function reopenReview(int $reviewId, string $now): int
    {
        return $this->connection->affectingStatement(
            "UPDATE payment_reviews SET status = 'open', resolution_code = NULL, action_reference = NULL,
             resolved_by = NULL, resolved_at = NULL, updated_at = ? WHERE id = ? AND status = 'resolved'",
            [$now, $reviewId]
        );
    }

    /** `$resolvedBy` null khi hệ thống hoặc người vận hành chạy lệnh CLI đóng review. */
    public function resolveReview(int $reviewId, string $resolutionCode, string $reference, string $now, ?int $resolvedBy = null): int
    {
        return $this->connection->affectingStatement(
            "UPDATE payment_reviews SET status = 'resolved', resolution_code = ?, action_reference = ?,
             resolved_by = ?, resolved_at = ?, updated_at = ? WHERE id = ? AND status <> 'resolved'",
            [$resolutionCode, $reference, $resolvedBy, $now, $now, $reviewId]
        );
    }

    /** @param array{publicCode:string,transactionId:int,reviewId:int,amountVnd:int,refundRef:string,provider:string,merchantAccountCode:string,reason:string,now:string,requestedBy?:int|null} $row */
    public function insertRefund(array $row): int
    {
        return $this->insert(
            "INSERT INTO refunds (public_code, transaction_id, review_id, amount_vnd, currency,
                refund_ref, provider, merchant_account_code, reason, status, requested_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'VND', ?, ?, ?, ?, 'requested', ?, ?, ?)",
            [$row['publicCode'], $row['transactionId'], $row['reviewId'], $row['amountVnd'],
                $row['refundRef'], $row['provider'], $row['merchantAccountCode'], $row['reason'], $row['requestedBy'] ?? null, $row['now'], $row['now']]
        );
    }

    /** @return array<string,mixed>|null */
    public function lockRefundByReview(int $reviewId): ?array
    {
        return self::row($this->connection->table('refunds')
            ->select(['id', 'transaction_id', 'review_id'])
            ->where('review_id', $reviewId)
            ->orderBy('id')
            ->lockForUpdate()
            ->first());
    }

    // ==============================================================
    // booking_items, tickets, booking_access_tokens
    // ==============================================================

    /** @return list<array{id:int,seatId:int}> dòng đơn, `seat_id` tăng dần */
    public function bookingItemSeats(int $bookingId): array
    {
        return $this->idsWithSeat('booking_items', $bookingId);
    }

    /** @return list<array{id:int,seatId:int}> vé của đơn, `seat_id` tăng dần */
    public function issuedTickets(int $bookingId): array
    {
        return $this->idsWithSeat('tickets', $bookingId);
    }

    /**
     * @param list<array{publicCode:string,bookingItemId:int,bookingId:int,showtimeId:int,seatId:int,
     *                    qrTokenHash:string,qrTokenCiphertext:string,qrKeyId:string,issuedAt:string}> $rows
     * @return int số dòng đã ghi
     */
    public function insertTickets(array $rows): int
    {
        if ($rows === []) {
            throw new InvalidArgumentException('Danh sách vé rỗng.');
        }
        $bindings = [];
        foreach ($rows as $row) {
            array_push(
                $bindings,
                $row['publicCode'],
                $row['bookingItemId'],
                $row['bookingId'],
                $row['showtimeId'],
                $row['seatId'],
                $row['qrTokenHash'],
                $row['qrTokenCiphertext'],
                $row['qrKeyId'],
                $row['issuedAt'],
                $row['issuedAt'],
                $row['issuedAt']
            );
        }
        $tuple = "(?, ?, ?, ?, ?, ?, ?, 'issued', ?, ?, ?, ?)";

        return $this->connection->affectingStatement(
            'INSERT INTO tickets (public_code, booking_item_id, booking_id, showtime_id, seat_id,
                    qr_token_hash, qr_token_ciphertext, state, qr_key_id, issued_at, created_at, updated_at)
             VALUES ' . implode(', ', array_fill(0, count($rows), $tuple)),
            $bindings
        );
    }

    /** @param array{bookingId:int,tokenHash:string,expiresAt:string,now:string} $row */
    public function insertAccessToken(array $row): int
    {
        return $this->insert(
            "INSERT INTO booking_access_tokens (booking_id, token_hash, purpose, expires_at, created_at, updated_at)
             VALUES (?, ?, 'view_booking', ?, ?, ?)",
            [$row['bookingId'], $row['tokenHash'], $row['expiresAt'], $row['now'], $row['now']]
        );
    }

    private function reviewById(int $reviewId): Builder
    {
        return $this->connection->table('payment_reviews')
            ->select(['id', 'transaction_id', 'reason', 'status'])
            ->where('id', $reviewId);
    }

    /** @param list<mixed> $bindings */
    private function insert(string $sql, array $bindings): int
    {
        $this->connection->insert($sql, $bindings);

        return (int) $this->connection->getPdo()->lastInsertId();
    }

    /** @return list<array{id:int,seatId:int}> */
    private function idsWithSeat(string $table, int $bookingId): array
    {
        return array_values(array_map(
            static fn (object $row): array => ['id' => (int) $row->id, 'seatId' => (int) $row->seat_id],
            $this->connection->table($table)
                ->select(['id', 'seat_id'])
                ->where('booking_id', $bookingId)
                ->orderBy('seat_id')
                ->get()
                ->all()
        ));
    }

    /** @return array<string,mixed>|null */
    private static function row(?object $row): ?array
    {
        return $row === null ? null : (array) $row;
    }

    /**
     * @param array<int,object> $rows
     * @return list<int>
     */
    private static function ids(array $rows): array
    {
        return array_values(array_map(static fn (object $row): int => (int) $row->id, $rows));
    }
}
