<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** `GET /api/admin/showtimes/detail?showtime_id=N`. */
final class ShowtimeDetailRequest extends AdminFormRequest
{
    protected function parse(): array
    {
        return ['showtime_id' => $this->queryPositiveInt('showtime_id')];
    }

    public function showtimeId(): int
    {
        return $this->parsed('showtime_id');
    }
}
