<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;

/**
 * Câu truy vấn khóa/ghi trên `bookings` và attempt thanh toán của đơn, trên một connection.
 *
 * Thứ tự khóa: sau hàng `showtimes` và `seat_holds`; khóa mọi đơn (id tăng dần) → mọi attempt của các đơn
 * đó (id tăng dần, kể cả terminal) → ghế (`SeatAllocationQueries`). UPDATE luôn kèm điều kiện trạng thái cũ.
 */
final class BookingQueries
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return list<int> đơn `pending_payment` tới hạn của suất, đã khóa, id tăng dần */
    public function lockDuePendingIds(int $showtimeId, string $now): array
    {
        return array_values(array_map(
            static fn (object $row): int => (int) $row->id,
            $this->connection->table('bookings')
                ->select('id')
                ->where('showtime_id', $showtimeId)
                ->where('status', 'pending_payment')
                ->where('expires_at', '<=', $now)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->all()
        ));
    }

    /** Đổi trạng thái nếu đơn còn ở `$from`; trả số hàng đổi (0 hoặc 1). */
    public function markStatus(int $bookingId, string $from, string $to, string $now): int
    {
        return $this->connection->table('bookings')
            ->where('id', $bookingId)
            ->where('status', $from)
            ->increment('version', 1, ['status' => $to, 'updated_at' => $now]);
    }

    /**
     * @param list<int> $bookingIds
     * @return list<array{id:int,status:string}> mọi attempt của các đơn, đã khóa, id tăng dần
     */
    public function lockAttempts(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }

        return array_values(array_map(
            static fn (object $row): array => ['id' => (int) $row->id, 'status' => (string) $row->status],
            $this->connection->table('payment_transactions')
                ->select(['id', 'booking_id', 'status'])
                ->whereIn('booking_id', $bookingIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->all()
        ));
    }

    /**
     * Đóng cục bộ attempt còn đang xử lý. Đóng cục bộ không chứng minh cổng chưa thu tiền, nên giữ lịch đối
     * soát mã cũ.
     *
     * @param list<int> $ids
     */
    public function closeAttempts(array $ids, string $now): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->connection->affectingStatement(
            "UPDATE payment_transactions SET status = 'expired', local_closed_at = COALESCE(local_closed_at, ?),
             reconciliation_state = 'pending', next_reconcile_at = ?, reconcile_locked_until = NULL,
             reconcile_locked_by = NULL, version = version + 1, updated_at = ? WHERE id IN ("
            . implode(', ', array_fill(0, count($ids), '?')) . ") AND status IN ('creating', 'pending', 'unknown')",
            [$now, $now, $now, ...$ids]
        );
    }
}
