<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use InvalidArgumentException;

/** `?code=` của chi tiết một đơn; mã lạ nhưng đúng dạng do service trả 404. */
final class BookingDetailRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $code = $this->query->all()['code'] ?? null;
        if (!is_string($code) || preg_match('/\A[A-Za-z0-9_-]{1,48}\z/D', $code) !== 1) {
            throw new InvalidArgumentException('code must be a booking code.');
        }

        return ['code' => $code];
    }

    public function code(): string
    {
        return $this->parsed('code');
    }
}
