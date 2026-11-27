<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use LogicException;

/** Chỉ thu hồi allocation còn thuộc đơn tới hạn, trong transaction đã khóa suất. */
final class BookingExpiry
{
    private readonly BookingQueries $bookings;
    private readonly SeatAllocationQueries $seats;

    public function __construct(private readonly Connection $connection)
    {
        $this->bookings = new BookingQueries($connection);
        $this->seats = new SeatAllocationQueries($connection);
    }

    public function expireDue(int $showtimeId, string $now): int
    {
        if (!$this->connection->getPdo()->inTransaction()) {
            throw new LogicException('BookingExpiry::expireDue phải chạy trong transaction đã khóa suất.');
        }

        $expired = 0;
        $due = $this->bookings->lockDuePendingIds($showtimeId, $now);
        $activeIds = [];
        // Khóa tất cả booking rồi toàn bộ attempt ID tăng trước vòng release ghế.
        foreach ($this->bookings->lockAttempts($due) as $attempt) {
            if (in_array($attempt['status'], ['creating', 'pending', 'unknown'], true)) {
                $activeIds[] = $attempt['id'];
            }
        }
        if ($this->bookings->closeAttempts($activeIds, $now) !== count($activeIds)) {
            throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không đóng đủ attempt của đơn tới hạn.');
        }
        foreach ($due as $bookingId) {
            $seatIds = $this->seats->lockSeatIdsOfBooking($showtimeId, $bookingId);
            if ($seatIds !== [] && $this->seats->releasePending($showtimeId, $seatIds, $bookingId, $now) !== count($seatIds)) {
                throw BookingException::of(
                    BookingException::INCONSISTENT_STATE,
                    'Không thả đủ ghế của đơn quá hạn.',
                    ['booking_id' => $bookingId, 'seat_ids' => $seatIds]
                );
            }
            if ($this->bookings->markStatus($bookingId, 'pending_payment', 'expired', $now) !== 1) {
                throw BookingException::of(
                    BookingException::INCONSISTENT_STATE,
                    'Không chuyển được đơn quá hạn sang expired.',
                    ['booking_id' => $bookingId]
                );
            }
            $expired++;
        }
        return $expired;
    }
}
