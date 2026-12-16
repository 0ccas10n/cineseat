<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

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
            "SELECT b.public_code AS booking_code,b.user_id,b.session_id,b.status AS booking_status,b.showtime_id,
                    b.expires_at,UTC_TIMESTAMP(6) AS server_now,p.public_code AS payment_code,
                    p.status AS payment_status,p.provider,p.reconciliation_state,
                    EXISTS(SELECT 1 FROM payment_reviews r JOIN payment_transactions rp ON rp.id=r.transaction_id
                           WHERE rp.booking_id=b.id AND r.status<>'resolved') AS open_review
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
        return $this->linkSnapshot('p.id=?', $attemptId);
    }

    /** Như `replaySnapshot` nhưng cho lượt đang xử lý của đơn theo mã công khai. @return array<string,mixed>|null */
    public function activeSnapshot(string $bookingCode): ?array
    {
        return $this->linkSnapshot('b.public_code=? AND p.active_booking_id IS NOT NULL', $bookingCode);
    }

    /** @return array<string,mixed>|null */
    private function linkSnapshot(string $where, int|string $binding): ?array
    {
        return self::row($this->connection->selectOne(
            "SELECT p.*,b.user_id,b.session_id,b.status AS booking_status,b.expires_at AS booking_expires_at,
                    s.sales_close_at,UTC_TIMESTAMP(6) AS server_now,
                    EXISTS(SELECT 1 FROM payment_reviews r JOIN payment_transactions rp ON rp.id=r.transaction_id
                           WHERE rp.booking_id=b.id AND r.status<>'resolved'
                           AND r.reason IN ('unknown_outcome','amount_mismatch')) AS unresolved_review
             FROM payment_transactions p JOIN bookings b ON b.id=p.booking_id
             JOIN showtimes s ON s.id=b.showtime_id WHERE {$where} LIMIT 1",
            [$binding]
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

    /** @return array<string,mixed>|null attempt đang xử lý của đơn, đã khóa */
    public function lockActiveByBooking(int $bookingId): ?array
    {
        return self::row($this->attempts()
            ->where('booking_id', $bookingId)
            ->whereNotNull('active_booking_id')
            ->lockForUpdate()
            ->first());
    }

    /** Khóa mọi attempt theo ID trước ghế/review, kể cả attempt terminal nhận tiền muộn. @return list<array<string,mixed>> */
    public function lockByBooking(int $bookingId): array
    {
        return array_values(array_map(
            static fn (object $row): array => (array) $row,
            $this->attempts()->where('booking_id', $bookingId)->orderBy('id')->lockForUpdate()->get()->all()
        ));
    }

    /**
     * @param array{publicCode:string,bookingId:int,provider:string,merchantAccountCode:string,
     *              protocolVersion:string,merchantRef:string,amountVnd:int,requestId:string,
     *              encryptionKeyId:string,now:string,providerCreatedAt?:string,
     *              providerCreatedAtRaw?:string,gatewayExpiresAt?:string} $row
     */
    public function insertCreating(array $row): int
    {
        $this->connection->insert(
            "INSERT INTO payment_transactions (public_code, booking_id, provider, merchant_account_code,
                    protocol_version, merchant_ref, amount_vnd, currency, status, request_id,
                    encryption_key_id, provider_created_at, provider_created_at_raw, gateway_expires_at,
                    created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'VND', 'creating', ?, ?, ?, ?, ?, ?, ?)",
            [
                $row['publicCode'], $row['bookingId'], $row['provider'], $row['merchantAccountCode'],
                $row['protocolVersion'], $row['merchantRef'], $row['amountVnd'], $row['requestId'],
                $row['encryptionKeyId'], $row['providerCreatedAt'] ?? null, $row['providerCreatedAtRaw'] ?? null,
                $row['gatewayExpiresAt'] ?? null, $row['now'], $row['now'],
            ]
        );

        return (int) $this->connection->getPdo()->lastInsertId();
    }

    /** Chỉ cập nhật nếu còn `creating`: không đè khi IPN đã tới trước. */
    public function markPending(int $id, string $urlCiphertext, string $keyId, ?string $gatewayTransactionId, string $now): int
    {
        return $this->write(
            "UPDATE payment_transactions
             SET status = 'pending', payment_url_ciphertext = ?, encryption_key_id = ?,
                 gateway_transaction_id = ?, version = version + 1, updated_at = ?
             WHERE id = ? AND status = 'creating'",
            [$urlCiphertext, $keyId, $gatewayTransactionId, $now, $id]
        );
    }

    public function markFailed(int $id, string $now): int
    {
        return $this->write(
            "UPDATE payment_transactions SET status = 'failed', version = version + 1, updated_at = ?
             WHERE id = ? AND status = 'creating'",
            [$now, $id]
        );
    }

    public function markUnknown(int $id, string $now): int
    {
        return $this->write(
            "UPDATE payment_transactions SET status = 'unknown', version = version + 1, updated_at = ?
             WHERE id = ? AND status = 'creating'",
            [$now, $id]
        );
    }

    /** `COALESCE`: notification không mang mã giao dịch cổng không được xóa mã đã lưu lúc tạo. */
    public function markSucceeded(int $id, int $capturedAmountVnd, ?string $gatewayTransactionId, ?string $providerPaidAt, string $now): int
    {
        return $this->write(
            "UPDATE payment_transactions
             SET status = 'succeeded', captured_amount_vnd = ?, captured_observed_at = ?,
                 provider_paid_at = ?, local_closed_at = ?,
                 gateway_transaction_id = COALESCE(?, gateway_transaction_id),
                 version = version + 1, updated_at = ?
             WHERE id = ? AND status IN ('creating', 'pending', 'unknown')",
            [$capturedAmountVnd, $now, $providerPaidAt, $now, $gatewayTransactionId, $now, $id]
        );
    }

    /** Nhận mã giao dịch cổng cho lượt đã thu chưa có mã: khoản chuyển khác về sau sẽ lộ là mâu thuẫn. */
    public function adoptGatewayTransactionId(int $id, string $gatewayTransactionId, string $now): int
    {
        return $this->write(
            "UPDATE payment_transactions SET gateway_transaction_id = ?, version = version + 1, updated_at = ?
             WHERE id = ? AND status = 'succeeded' AND gateway_transaction_id IS NULL",
            [$gatewayTransactionId, $now, $id]
        );
    }

    /** Notification báo thất bại đóng được cả `pending`/`unknown`, khác `markFailed()` lúc tạo. */
    public function markFailedByNotification(int $id, string $now): int
    {
        return $this->write(
            "UPDATE payment_transactions SET status = 'failed', version = version + 1, updated_at = ?
             WHERE id = ? AND status IN ('creating', 'pending', 'unknown')",
            [$now, $id]
        );
    }

    /** Capture xác minh đến sau nhãn terminal: đổi status và số tiền trong cùng UPDATE để giữ CHECK. */
    public function markSucceededFromTerminal(int $id, int $capturedAmountVnd, ?string $gatewayTransactionId, ?string $providerPaidAt, string $now): int
    {
        return $this->write(
            "UPDATE payment_transactions
             SET status = 'succeeded', captured_amount_vnd = ?, captured_observed_at = ?,
                 provider_paid_at = ?, local_closed_at = ?,
                 gateway_transaction_id = COALESCE(?, gateway_transaction_id),
                 version = version + 1, updated_at = ?
             WHERE id = ? AND status IN ('failed','expired') AND captured_amount_vnd IS NULL",
            [$capturedAmountVnd, $now, $providerPaidAt, $now, $gatewayTransactionId, $now, $id]
        );
    }

    /** Caller đã giữ khóa attempt và đã chắc không có query đang chạy: lệnh này xóa lease. */
    public function setReconciliation(int $id, string $state, ?string $nextAt, string $now): int
    {
        return $this->write(
            'UPDATE payment_transactions SET reconciliation_state = ?, next_reconcile_at = ?,
             reconcile_locked_until = NULL, reconcile_locked_by = NULL, version = version + 1, updated_at = ? WHERE id = ?',
            [$state, $nextAt, $now, $id]
        );
    }

    /** Điều kiện đến hạn dùng chung; tham số: now, now, now, số giây grace của `creating`. */
    private const DUE = "p.reconciliation_state = 'pending'
             AND (p.next_reconcile_at IS NULL OR p.next_reconcile_at <= ?)
             AND (p.reconcile_locked_until IS NULL OR p.reconcile_locked_until <= ?)
             AND (p.status <> 'creating' OR p.created_at <= DATE_SUB(?, INTERVAL ? SECOND))
             AND NOT EXISTS (SELECT 1 FROM payment_notifications n WHERE n.transaction_id=p.id
                             AND n.result_code='deferred_review')";

    /**
     * Cold scan; NULL đến hạn ngay, dùng created_at để không mất thứ tự chờ. Chỉ lấy lượt thuộc cổng hỏi
     * được, để lượt của cổng đã tắt không bị claim và không chiếm chỗ trong limit.
     *
     * @param list<array{provider:string,merchantAccountCode:string,protocolVersion:string}> $targets
     * @return list<int>
     */
    public function dueReconcileIds(string $now, int $limit, int $creatingGraceSeconds, array $targets): array
    {
        if ($targets === []) {
            return [];
        }
        [$matches, $bindings] = $this->targetClause($targets);

        return array_values(array_map(static fn (object $row): int => (int) $row->id, $this->connection->select(
            'SELECT p.id FROM payment_transactions p WHERE ' . self::DUE . ' AND (' . $matches . ')
             ORDER BY COALESCE(p.next_reconcile_at, p.created_at), p.id LIMIT ' . $limit,
            [$now, $now, $now, $creatingGraceSeconds, ...$bindings]
        )));
    }

    /**
     * Lượt cần người xử lý theo nhóm (`review`: còn review chưa đóng; `manual`: chờ đối soát tay; `skipped`: đến
     * hạn nhưng không cổng nào đang bật hỏi được), kèm mã đơn, mới trước.
     *
     * @param list<array{provider:string,merchantAccountCode:string,protocolVersion:string}> $targets
     * @return list<array<string,mixed>>
     */
    public function attention(
        string $group,
        string $now,
        int $creatingGraceSeconds,
        array $targets,
        int $limit,
        int $offset
    ): array {
        [$where, $bindings] = $this->attentionClause($group, $now, $creatingGraceSeconds, $targets);

        return array_values(array_map(static fn (object $row): array => (array) $row, $this->connection->select(
            'SELECT p.id, b.public_code AS booking_code, p.provider, p.amount_vnd, p.captured_amount_vnd, p.status,
                    p.reconciliation_state, p.created_at
             FROM payment_transactions p JOIN bookings b ON b.id = p.booking_id
             WHERE ' . $where . ' ORDER BY p.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            $bindings
        )));
    }

    /** @param list<array{provider:string,merchantAccountCode:string,protocolVersion:string}> $targets */
    public function countAttention(string $group, string $now, int $creatingGraceSeconds, array $targets): int
    {
        [$where, $bindings] = $this->attentionClause($group, $now, $creatingGraceSeconds, $targets);

        return (int) $this->connection->selectOne(
            'SELECT COUNT(*) AS total FROM payment_transactions p WHERE ' . $where,
            $bindings
        )->total;
    }

    /**
     * Số lượt khác nhau thuộc ít nhất một nhóm cần xử lý.
     *
     * @param list<array{provider:string,merchantAccountCode:string,protocolVersion:string}> $targets
     */
    public function countAttentionAny(string $now, int $creatingGraceSeconds, array $targets): int
    {
        $clauses = [];
        $bindings = [];
        foreach (['review', 'manual', 'skipped'] as $group) {
            [$where, $more] = $this->attentionClause($group, $now, $creatingGraceSeconds, $targets);
            $clauses[] = '(' . $where . ')';
            array_push($bindings, ...$more);
        }

        return (int) $this->connection->selectOne(
            'SELECT COUNT(*) AS total FROM payment_transactions p WHERE ' . implode(' OR ', $clauses),
            $bindings
        )->total;
    }

    /**
     * @param list<array{provider:string,merchantAccountCode:string,protocolVersion:string}> $targets
     * @return array{0:string,1:list<int|string>}
     */
    private function attentionClause(string $group, string $now, int $creatingGraceSeconds, array $targets): array
    {
        return match ($group) {
            'review' => ["EXISTS (SELECT 1 FROM payment_reviews r WHERE r.transaction_id = p.id
                          AND r.status <> 'resolved')", []],
            'manual' => ["p.reconciliation_state = 'manual_review'", []],
            'skipped' => $this->skippedClause($now, $creatingGraceSeconds, $targets),
            default => throw new InvalidArgumentException('Nhóm cần xử lý không tồn tại.'),
        };
    }

    /**
     * @param list<array{provider:string,merchantAccountCode:string,protocolVersion:string}> $targets
     * @return array{0:string,1:list<int|string>}
     */
    private function skippedClause(string $now, int $creatingGraceSeconds, array $targets): array
    {
        $bindings = [$now, $now, $now, $creatingGraceSeconds];
        $exclude = '';
        if ($targets !== []) {
            [$matches, $targetBindings] = $this->targetClause($targets);
            $exclude = ' AND NOT (' . $matches . ')';
            array_push($bindings, ...$targetBindings);
        }

        return [self::DUE . $exclude, $bindings];
    }

    /**
     * Số lượt đến hạn nhưng không cổng nào đang bật hỏi được.
     *
     * @param list<array{provider:string,merchantAccountCode:string,protocolVersion:string}> $targets
     */
    public function countSkippedDue(string $now, int $creatingGraceSeconds, array $targets): int
    {
        return $this->countAttention('skipped', $now, $creatingGraceSeconds, $targets);
    }

    /**
     * @param non-empty-list<array{provider:string,merchantAccountCode:string,protocolVersion:string}> $targets
     * @return array{0:string,1:list<string>}
     */
    private function targetClause(array $targets): array
    {
        $bindings = [];
        foreach ($targets as $target) {
            array_push($bindings, $target['provider'], $target['merchantAccountCode'], $target['protocolVersion']);
        }
        // So từng byte như PHP: collation của bảng không phân biệt hoa thường, lượt gần giống sẽ bị claim
        // rồi làm hỏng cả lượt đối soát.
        $one = '(p.provider COLLATE utf8mb4_0900_bin = ? AND p.merchant_account_code COLLATE utf8mb4_0900_bin = ?'
            . ' AND p.protocol_version COLLATE utf8mb4_0900_bin = ?)';

        return [implode(' OR ', array_fill(0, count($targets), $one)), $bindings];
    }

    /** Hẹn lần hỏi đầu, tính từ lúc tạo; lượt đã có lịch, đã được hỏi hay đang bị claim thì giữ nguyên. */
    public function scheduleFirstQuery(int $id, int $delaySeconds, string $now): int
    {
        return $this->write(
            "UPDATE payment_transactions SET next_reconcile_at = DATE_ADD(created_at, INTERVAL ? SECOND),
             version = version + 1, updated_at = ?
             WHERE id = ? AND reconciliation_state = 'pending' AND status IN ('pending', 'unknown')
             AND next_reconcile_at IS NULL AND last_queried_at IS NULL AND reconcile_locked_by IS NULL",
            [$delaySeconds, $now, $id]
        );
    }

    public function claimReconcile(int $id, string $owner, string $now, string $until): int
    {
        return $this->write(
            "UPDATE payment_transactions SET reconcile_locked_by=?, reconcile_locked_until=?,
             version=version+1, updated_at=? WHERE id=? AND reconciliation_state='pending'
             AND (reconcile_locked_until IS NULL OR reconcile_locked_until <= ?)",
            [$owner, $until, $now, $id, $now]
        );
    }

    /** Owner còn hạn là fencing; token cũ không được ghi hoặc xóa lease của người mới. */
    public function finishReconcile(int $id, string $owner, string $state, ?string $nextAt, string $now): int
    {
        return $this->write(
            'UPDATE payment_transactions SET reconciliation_state=?, next_reconcile_at=?,
             reconcile_locked_by=NULL, reconcile_locked_until=NULL, version=version+1, updated_at=?
             WHERE id=? AND reconcile_locked_by=? AND reconcile_locked_until > ?',
            [$state, $nextAt, $now, $id, $owner, $now]
        );
    }

    public function stampQueried(int $id, string $owner, string $now): int
    {
        return $this->write(
            'UPDATE payment_transactions SET last_queried_at=?, version=version+1, updated_at=?
             WHERE id=? AND reconcile_locked_by=? AND reconcile_locked_until > ?',
            [$now, $now, $id, $owner, $now]
        );
    }

    /** Provider đã nhận creating, nhưng query không cung cấp URL thanh toán. */
    public function markQueryPending(int $id, string $now): int
    {
        return $this->write(
            "UPDATE payment_transactions SET status='pending', version=version+1, updated_at=?
             WHERE id=? AND status='creating'",
            [$now, $id]
        );
    }

    /** @param list<mixed> $bindings */
    private function write(string $sql, array $bindings): int
    {
        return $this->connection->affectingStatement($sql, $bindings);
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
