<?php

declare(strict_types=1);

namespace App\Http\Requests\Booking;

/** Body của `POST /api/bookings/cancel`. */
final class BookingCancelRequest extends VisitorFormRequest
{
    protected function parse(): array
    {
        return ['code' => $this->code($this->postValue('code'))];
    }

    public function bookingCode(): string
    {
        return $this->parsed('code');
    }
}
