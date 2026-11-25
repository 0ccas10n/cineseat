<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Legacy\Models\Booking;
use App\Legacy\Models\ShowtimeSeat;
use App\Legacy\Models\PaymentTransaction;
use LogicException;

/** Chỉ thu hồi allocation còn thuộc đơn tới hạn, trong transaction đã khóa suất. */
final class BookingExpiry
{
    private readonly Booking $bookings;
    private readonly ShowtimeSeat $seats;

    public function __construct(private readonly Database $database)
    {
        $this->bookings = new Booking($database);
        $this->seats = new ShowtimeSeat($database);
    }

    public function expireDue(int $showtimeId, string $now): int
    {
        if (!$this->database->pdo()->inTransaction()) {
            throw new LogicException('BookingExpiry::expireDue phải chạy trong transaction đã khóa suất.');
        }

        $expired = 0;
        $due = $this->bookings->lockDuePending($showtimeId, $now);
        $payments = new PaymentTransaction($this->database);
        $activeIds = [];
        // Khóa tất cả booking rồi toàn bộ attempt ID tăng trước vòng release ghế.
        foreach ($payments->lockByBookingIds(array_column($due, 'id')) as $attempt) {
            if (in_array($attempt['status'], ['creating', 'pending', 'unknown'], true)) {
                $activeIds[] = (int) $attempt['id'];
            }
        }
        if ($payments->closeActive($activeIds, $now) !== count($activeIds)) {
            throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không đóng đủ attempt của đơn tới hạn.');
        }
        foreach ($due as $booking) {
            $bookingId = $booking['id'];
            $seatIds = $this->seats->lockByBooking($showtimeId, $bookingId);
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
