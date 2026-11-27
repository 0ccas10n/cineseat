<?php

declare(strict_types=1);

namespace App\Http\Requests\Booking;

use InvalidArgumentException;

/** Query của `GET /api/holds/current`: `showtime_id` và `start` (chỉ nhận `1`). */
final class HoldCurrentRequest extends VisitorFormRequest
{
    protected function parse(): array
    {
        $showtimeId = $this->id($this->queryValue('showtime_id'));
        $start = $this->queryValue('start');
        if ($start !== null && $start !== '1') {
            throw new InvalidArgumentException('start chỉ nhận 1.');
        }

        return ['showtime_id' => $showtimeId, 'start' => $start === '1'];
    }

    public function showtimeId(): int
    {
        return $this->parsed('showtime_id');
    }

    public function startRequested(): bool
    {
        return $this->parsed('start');
    }
}
