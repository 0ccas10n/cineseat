<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** `POST /api/admin/showtimes/update`: thay toàn bộ sáu trường lịch của suất nháp. */
final class ShowtimeUpdateRequest extends ShowtimeWriteRequest
{
    /** Gửi kèm trường bất biến là lỗi request, không bỏ qua câm. */
    private const IMMUTABLE_FIELDS = [
        'id', 'movie_id', 'room_id', 'status', 'movie_title_snapshot',
        'duration_minutes_snapshot', 'layout_version', 'created_at', 'updated_at',
        'ends_at', 'occupied_until',
    ];

    protected function parse(): array
    {
        $this->rejectFields(self::IMMUTABLE_FIELDS);

        return [
            'showtime_id' => $this->positiveInteger('showtime_id'),
            'token' => $this->requiredToken('expected_updated_at'),
        ] + $this->schedule();
    }

    public function showtimeId(): int
    {
        return $this->parsed('showtime_id');
    }

    public function token(): string
    {
        return $this->parsed('token');
    }
}
