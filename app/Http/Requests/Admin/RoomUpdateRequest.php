<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AdminRoomService;

/** Form sửa mã/tên phòng. */
final class RoomUpdateRequest extends AdminFormRequest
{
    protected function parse(): array
    {
        $this->rejectFields([...RoomCreateRequest::PROTECTED_FIELDS, ...RoomCreateRequest::IMMUTABLE_AFTER_CREATE]);

        return [
            'room_id' => $this->postPositiveInt('room_id'),
            'token' => $this->expectedUpdatedAt(),
            'fields' => $this->postStrings(AdminRoomService::UPDATE_FIELDS),
        ];
    }

    public function roomId(): int
    {
        return $this->parsed('room_id');
    }

    public function token(): ?string
    {
        return $this->parsed('token');
    }

    /** @return array<string,string> */
    public function fields(): array
    {
        return $this->parsed('fields');
    }
}
