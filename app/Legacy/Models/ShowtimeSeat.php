<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/**
 * ShowtimeSeat — ghế của đơn đang thanh toán (bảng `showtime_seats`), còn dùng cho PaymentService.
 *
 * Quy tắc:
 * - Chỉ gọi trong transaction đã khóa hàng `showtimes`, khóa ghế theo `seat_id` tăng dần (thứ tự khóa
 *   chuẩn). UPDATE luôn kèm điều kiện trạng thái cũ để không ghi đè allocation của người khác.
 * - Giữ ghế và đặt vé dùng `SeatAllocationQueries`; ghi inventory lúc publish nằm ở
 *   `ShowtimeQueries::insertInventory()`; sơ đồ ghế công khai ở `PublicCatalogService::showtimeSeats()`.
 */
final class ShowtimeSeat extends Model
{
    /** @return list<int> */
    public function lockByBooking(int $showtimeId, int $bookingId): array
    {
        $rows = $this->fetchAll(
            "SELECT seat_id FROM showtime_seats
             WHERE showtime_id = ? AND booking_id = ? AND status = 'pending_payment'
             ORDER BY seat_id ASC FOR UPDATE",
            [$showtimeId, $bookingId]
        );
        return array_map(static fn (array $row): int => (int) $row['seat_id'], $rows);
    }

    /**
     * `pending_payment` của đúng booking → `sold` (applyVerified, confirm). `hold_id` giữ
     * nguyên (đã bất biến từ lúc `markPendingPayment`, không đụng — CHECK `ck_showtime_seats_sold_nulls`
     * chỉ bắt `booking_id NOT NULL`/`expires_at NULL`, không bắt `hold_id`).
     *
     * @param list<int> $seatIds
     */
    public function markSold(int $showtimeId, array $seatIds, int $bookingId, string $now): int
    {
        return $this->execute(
            "UPDATE showtime_seats
             SET status = 'sold', expires_at = NULL, version = version + 1, updated_at = ?
             WHERE showtime_id = ? AND seat_id IN (" . $this->placeholders($seatIds) . ")
               AND status = 'pending_payment' AND booking_id = ?",
            [$now, $showtimeId, ...$seatIds, $bookingId]
        );
    }

    /** @param list<int> $seatIds */
    public function releasePending(int $showtimeId, array $seatIds, int $bookingId, string $now): int
    {
        return $this->execute(
            "UPDATE showtime_seats
             SET status = 'available', hold_id = NULL, booking_id = NULL, expires_at = NULL,
                 version = version + 1, updated_at = ?
             WHERE showtime_id = ? AND seat_id IN (" . $this->placeholders($seatIds) . ")
               AND status = 'pending_payment' AND booking_id = ?",
            [$now, $showtimeId, ...$seatIds, $bookingId]
        );
    }

    /** @param list<int> $values */
    private function placeholders(array $values): string
    {
        if ($values === []) {
            throw new \InvalidArgumentException('Danh sách seat_id rỗng.');
        }
        return implode(', ', array_fill(0, count($values), '?'));
    }
}