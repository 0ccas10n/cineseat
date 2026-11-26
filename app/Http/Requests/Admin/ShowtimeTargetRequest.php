<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** Publish và hủy: chỉ nhận `showtime_id`. */
final class ShowtimeTargetRequest extends ShowtimeWriteRequest
{
    protected function parse(): array
    {
        return ['showtime_id' => $this->positiveInteger('showtime_id')];
    }

    public function showtimeId(): int
    {
        return $this->parsed('showtime_id');
    }
}
