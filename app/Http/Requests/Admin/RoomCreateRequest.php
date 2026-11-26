<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AdminRoomService;

/** Form tạo phòng kèm lưới ghế. */
final class RoomCreateRequest extends AdminFormRequest
{
    /** Cột và dữ liệu không ghi được qua API quản trị. */
    public const PROTECTED_FIELDS = [
        'id', 'layout_version', 'is_active', 'seat_type_id', 'seats', 'created_at', 'updated_at',
    ];

    /** Sửa phòng và sửa ghế không đổi rạp/kích thước: gửi kèm là lỗi request. */
    public const IMMUTABLE_AFTER_CREATE = ['cinema_id', 'row_count', 'col_count'];

    protected function parse(): array
    {
        $this->rejectFields([...self::PROTECTED_FIELDS, 'room_id', 'expected_updated_at']);

        return ['fields' => $this->postStrings(AdminRoomService::CREATE_FIELDS)];
    }

    /** @return array<string,string> */
    public function fields(): array
    {
        return $this->parsed('fields');
    }
}
