<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** `POST /api/admin/showtimes`: tạo suất nháp. */
final class ShowtimeCreateRequest extends ShowtimeWriteRequest
{
    protected function parse(): array
    {
        return [
            'movie_id' => $this->requiredInteger('movie_id'),
            'room_id' => $this->requiredInteger('room_id'),
        ] + $this->schedule();
    }

    public function movieId(): int
    {
        return $this->parsed('movie_id');
    }

    public function roomId(): int
    {
        return $this->parsed('room_id');
    }
}
