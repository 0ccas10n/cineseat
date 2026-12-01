<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** `?room_id=N` của chi tiết phòng và sơ đồ ghế. */
final class RoomDetailRequest extends AdminFormRequest
{
    protected function parse(): array
    {
        return ['room_id' => $this->queryPositiveInt('room_id')];
    }

    public function roomId(): int
    {
        return $this->parsed('room_id');
    }
}
