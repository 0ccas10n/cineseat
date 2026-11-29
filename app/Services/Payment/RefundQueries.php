<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Illuminate\Database\Connection;

/** Câu đọc/ghi của sổ hoàn tiền; mọi lệnh ghi chạy trong transaction đang giữ khóa suất, đơn và attempt. */
final class RefundQueries
{
    private const CAPTURE_REASONS = [ApplyOutcome::LATE_CAPTURE, ApplyOutcome::DUPLICATE_CAPTURE, ApplyOutcome::AMOUNT_MISMATCH];

    public function __construct(private readonly Connection $connection)
    {
    }

    /** Đọc không khóa để biết khoản thu nào cần khóa trước. */
    public function transactionIdOf(int $refundId): ?int
    {
        $id = $this->connection->table('refunds')->where('id', $refundId)->value('transaction_id');

        return $id === null ? null : (int) $id;
    }

    /** Khóa review rồi refund của một khoản thu (đúng thứ tự khóa chuẩn). @return list<array<string,mixed>> */
    public function lockCaptureReviews(int $transactionId): array
    {
        return $this->rows($this->connection->table('payment_reviews')
            ->where('transaction_id', $transactionId)
            ->whereIn('reason', self::CAPTURE_REASONS)
            ->orderBy('id')->lockForUpdate()->get()->all());
    }

    /** @return list<array<string,mixed>> */
    public function lockByTransaction(int $transactionId): array
    {
        return $this->rows($this->connection->table('refunds')
            ->where('transaction_id', $transactionId)
            ->orderBy('id')->lockForUpdate()->get()->all());
    }

    /** @param array<string,mixed> $values */
    public function insert(array $values, string $now): int
    {
        return (int) $this->connection->table('refunds')->insertGetId($values + [
            'public_code' => bin2hex(random_bytes(24)), 'refund_ref' => bin2hex(random_bytes(24)),
            'currency' => 'VND', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** @param array<string,mixed> $values */
    public function update(int $refundId, array $values, string $now): int
    {
        return $this->connection->table('refunds')->where('id', $refundId)
            ->increment('version', 1, $values + ['updated_at' => $now]);
    }

    /** Đã duyệt hoàn thì review chờ hoàn tiền; vẫn chưa `resolved` nên vẫn chặn như trước. */
    public function markRefundRequired(int $transactionId, string $now): void
    {
        $this->connection->table('payment_reviews')
            ->where('transaction_id', $transactionId)
            ->whereIn('reason', self::CAPTURE_REASONS)
            ->whereIn('status', ['open', 'investigating'])
            ->update(['status' => 'refund_required', 'updated_at' => $now]);
    }

    /**
     * @param array<array-key,object> $rows
     * @return list<array<string,mixed>>
     */
    private function rows(array $rows): array
    {
        return array_values(array_map(static fn (object $row): array => (array) $row, $rows));
    }
}
