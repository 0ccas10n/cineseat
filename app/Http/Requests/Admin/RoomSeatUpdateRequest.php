<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AdminRoomService;
use InvalidArgumentException;

/** Đổi loại / khóa / mở ghế theo lô. */
final class RoomSeatUpdateRequest extends AdminFormRequest
{
    protected function parse(): array
    {
        // Sơ đồ ghế không đổi phòng/kích thước/mã/tên: gửi kèm là lỗi request, không bỏ qua câm.
        $this->rejectFields([
            ...RoomCreateRequest::PROTECTED_FIELDS,
            ...RoomCreateRequest::IMMUTABLE_AFTER_CREATE,
            'code',
            'name',
        ]);
        $roomId = $this->postPositiveInt('room_id');
        $body = $this->body();
        $action = $body['action'] ?? null;
        if (!is_string($action) || !in_array($action, AdminRoomService::SEAT_ACTIONS, true)) {
            throw new InvalidArgumentException('action không hợp lệ.');
        }
        // `seat_type_code` chỉ đi kèm `set_type`; nội dung mã do service kiểm (⇒ 422).
        $seatTypeCode = $body['seat_type_code'] ?? null;
        $hasSeatTypeCode = array_key_exists('seat_type_code', $body);
        if (($hasSeatTypeCode && !is_string($seatTypeCode)) || ($hasSeatTypeCode && $action !== 'set_type')) {
            throw new InvalidArgumentException('seat_type_code chỉ là chuỗi và chỉ dùng với set_type.');
        }

        return [
            'room_id' => $roomId,
            'token' => $this->expectedUpdatedAt(),
            'action' => $action,
            'seat_ids' => $this->ids($body['seat_ids'] ?? null),
            'seat_type_code' => is_string($seatTypeCode) ? $seatTypeCode : null,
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

    public function action(): string
    {
        return $this->parsed('action');
    }

    /** @return list<int> */
    public function seatIds(): array
    {
        return $this->parsed('seat_ids');
    }

    public function seatTypeCode(): ?string
    {
        return $this->parsed('seat_type_code');
    }

    /**
     * `seat_ids[]` là mảng chuỗi id dương.
     *
     * @return list<int>
     */
    private function ids(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            throw new InvalidArgumentException('seat_ids phải là mảng không rỗng.');
        }
        // Trần một phòng; chặn ở đây để mảng lớn không xuống tới SQL.
        if (count($value) > AdminRoomService::MAX_ROWS * AdminRoomService::MAX_COLS) {
            throw new InvalidArgumentException('seat_ids vượt số ghế tối đa của một phòng.');
        }
        $ids = [];
        foreach ($value as $id) {
            $parsed = is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) === 1
                ? filter_var($id, FILTER_VALIDATE_INT)
                : false;
            if ($parsed === false) {
                throw new InvalidArgumentException('seat_ids chỉ gồm id số nguyên dương.');
            }
            $ids[] = $parsed;
        }

        return $ids;
    }
}
