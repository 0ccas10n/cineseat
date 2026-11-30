<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use InvalidArgumentException;

/**
 * Form `POST /api/admin/price-rules`. Chỉ kiểm dạng (số nguyên, chuỗi); miền giá trị do service trả mã riêng
 * cho từng trường. Trường tùy chọn vắng hoặc rỗng nghĩa là không giới hạn.
 */
final class PriceRuleCreateRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $strings = $this->postStrings(['price_vnd', 'priority', 'format']);
        $mask = $this->postOptionalString('weekday_mask');

        return ['rule' => [
            'cinema_id' => $this->postPositiveInt('cinema_id'),
            'seat_type_id' => $this->postPositiveInt('seat_type_id'),
            'format' => $strings['format'],
            'price_vnd' => $this->digits('price_vnd', $strings['price_vnd']),
            'priority' => $this->digits('priority', $strings['priority']),
            'weekday_mask' => $mask === null ? null : $this->digits('weekday_mask', $mask),
            'valid_from' => $this->postOptionalString('valid_from'),
            'valid_until' => $this->postOptionalString('valid_until'),
            'local_start_time' => $this->postOptionalString('local_start_time'),
            'local_end_time' => $this->postOptionalString('local_end_time'),
        ]];
    }

    /** @return array<string,mixed> */
    public function rule(): array
    {
        return $this->parsed('rule');
    }

    /** Số nguyên không âm canonical, tối đa 10 chữ số. */
    private function digits(string $field, string $value): int
    {
        if (preg_match('/\A(0|[1-9][0-9]{0,9})\z/D', $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be a whole number.");
        }

        return (int) $value;
    }
}
