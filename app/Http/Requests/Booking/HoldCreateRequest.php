<?php

declare(strict_types=1);

namespace App\Http\Requests\Booking;

/** Body của `POST /api/holds`. */
final class HoldCreateRequest extends HoldSeatsRequest
{
    protected function parse(): array
    {
        return [
            'showtime_id' => $this->id($this->postValue('showtime_id')),
            'seat_ids' => $this->seatIdList(),
        ];
    }

    public function showtimeId(): int
    {
        return $this->parsed('showtime_id');
    }
}
