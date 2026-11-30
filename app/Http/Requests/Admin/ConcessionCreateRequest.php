<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use InvalidArgumentException;

/** Form `POST /api/admin/concessions`. Chỉ kiểm dạng; miền giá trị do service trả mã riêng. */
final class ConcessionCreateRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $strings = $this->postStrings(['sku', 'name', 'price_vnd']);
        if (preg_match('/\A(0|[1-9][0-9]{0,9})\z/D', $strings['price_vnd']) !== 1) {
            throw new InvalidArgumentException('price_vnd must be a whole number.');
        }

        return ['sku' => $strings['sku'], 'name' => $strings['name'], 'price_vnd' => (int) $strings['price_vnd']];
    }

    public function sku(): string
    {
        return $this->parsed('sku');
    }

    public function itemName(): string
    {
        return $this->parsed('name');
    }

    public function priceVnd(): int
    {
        return $this->parsed('price_vnd');
    }
}
