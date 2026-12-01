<?php

declare(strict_types=1);

namespace App\Http\Requests\Booking;

use App\Services\HoldService;
use InvalidArgumentException;

/** Input có tập ghế của API giữ ghế. */
abstract class HoldSeatsRequest extends VisitorFormRequest
{
    /**
     * `seat_ids[]` là mảng chuỗi id. Quá MAX_SEATS phần tử bị chặn ở đây (không chuyển mảng lớn xuống
     * service); số lượng/trùng còn lại do service kiểm.
     *
     * @return list<int>
     */
    protected function seatIdList(): array
    {
        $value = $this->postValue('seat_ids');
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('seat_ids phải là mảng.');
        }
        if (count($value) > HoldService::MAX_SEATS) {
            $this->reject(422, 'invalid_seats');
        }

        return array_map(fn (mixed $id): int => $this->id($id), $value);
    }

    /** @return list<int> */
    public function seatIds(): array
    {
        return $this->parsed('seat_ids');
    }
}
