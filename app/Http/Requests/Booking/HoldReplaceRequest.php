<?php

declare(strict_types=1);

namespace App\Http\Requests\Booking;

/** Body của `POST /api/holds/replace`. */
final class HoldReplaceRequest extends HoldSeatsRequest
{
    protected function parse(): array
    {
        return [
            'code' => $this->code($this->postValue('code')),
            'seat_ids' => $this->seatIdList(),
        ];
    }

    public function holdCode(): string
    {
        return $this->parsed('code');
    }
}
