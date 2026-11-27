<?php

declare(strict_types=1);

namespace App\Http\Requests\Booking;

/** Query của `GET /api/bookings/current`; mã được kiểm trước khi xét visitor. */
final class BookingCurrentRequest extends VisitorFormRequest
{
    protected function parse(): array
    {
        return ['code' => $this->code($this->queryValue('code'))];
    }

    public function bookingCode(): string
    {
        return $this->parsed('code');
    }
}
