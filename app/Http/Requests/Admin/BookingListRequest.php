<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\BookingStatus;
use InvalidArgumentException;

/** `?status=&showtime_id=&q=&page=&per_page=` của danh sách đơn; trường rỗng hoặc vắng là không lọc. */
final class BookingListRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $status = $this->filter('status');
        if ($status !== null && BookingStatus::tryFrom($status) === null) {
            throw new InvalidArgumentException('status is not a booking status.');
        }
        $q = $this->filter('q');
        // 254 là độ dài cột email, trường dài nhất được so.
        if ($q !== null && (!mb_check_encoding($q, 'UTF-8') || mb_strlen($q, 'UTF-8') > 254)) {
            throw new InvalidArgumentException('q must be a booking code or an email.');
        }

        return [
            'status' => $status,
            'showtime_id' => $this->filter('showtime_id') === null ? null : $this->queryPositiveInt('showtime_id'),
            'q' => $q,
        ] + $this->pagination();
    }

    /** @return array{status:?string,showtime_id:?int,q:?string} */
    public function filters(): array
    {
        return ['status' => $this->parsed('status'), 'showtime_id' => $this->parsed('showtime_id'),
            'q' => $this->parsed('q')];
    }

    public function page(): int
    {
        return $this->parsed('page');
    }

    public function perPage(): int
    {
        return $this->parsed('per_page');
    }

    private function filter(string $field): ?string
    {
        $value = $this->query->all()[$field] ?? '';
        if (!is_string($value)) {
            throw new InvalidArgumentException("{$field} must be a string.");
        }
        $value = trim($value, ' ');

        return $value === '' ? null : $value;
    }
}
