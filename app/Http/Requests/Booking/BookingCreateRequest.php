<?php

declare(strict_types=1);

namespace App\Http\Requests\Booking;

use App\Http\Requests\Admin\FormBody;
use InvalidArgumentException;

/**
 * Body của `POST /api/bookings`. Thứ tự giữ như controller cũ: trường cấm (giá, chủ sở hữu, trạng
 * thái) bị từ chối trước mọi parse; miền giá trị nghiệp vụ do service kiểm.
 */
final class BookingCreateRequest extends VisitorFormRequest
{
    private const FORBIDDEN_FIELDS = [
        'price_vnd',
        'unit_price_vnd',
        'total_vnd',
        'subtotal_vnd',
        'discount_vnd',
        'seat_ids',
        'quantity',
        'user_id',
        'session_id',
        'status',
        'expires_at',
    ];

    protected function parse(): array
    {
        $body = FormBody::of($this);
        foreach (self::FORBIDDEN_FIELDS as $field) {
            if (array_key_exists($field, $body)) {
                $this->reject(400, 'forbidden_field', ['field' => $field]);
            }
        }

        return [
            'hold_code' => $this->code($this->postValue('hold_code')),
            'contact' => $this->contactFields($this->postValue('contact')),
            'concessions' => $this->concessionList($this->postValue('concessions')),
        ];
    }

    public function holdCode(): string
    {
        return $this->parsed('hold_code');
    }

    /** @return array<string,mixed> */
    public function contact(): array
    {
        return $this->parsed('contact');
    }

    /** @return list<array{concession_id:int,quantity:int}> */
    public function concessions(): array
    {
        return $this->parsed('concessions');
    }

    /** @return array<string,mixed> */
    private function contactFields(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException('contact phải là mảng.');
        }

        return $value;
    }

    /** @return list<array{concession_id:int,quantity:int}> */
    private function concessionList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('concessions phải là mảng.');
        }

        return array_map(function (mixed $line): array {
            if (!is_array($line) || !array_key_exists('concession_id', $line) || !array_key_exists('quantity', $line)) {
                throw new InvalidArgumentException('Dòng đồ ăn không hợp lệ.');
            }

            return [
                'concession_id' => $this->id($line['concession_id']),
                'quantity' => $this->quantity($line['quantity']),
            ];
        }, $value);
    }

    /** Không ép miền 1..20 ở đây — để service trả lỗi field=quantity đúng theo nghiệp vụ. */
    private function quantity(mixed $value): int
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('quantity phải là số nguyên.');
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new InvalidArgumentException('quantity phải là số nguyên.');
        }

        return $parsed;
    }
}
