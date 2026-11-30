<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use InvalidArgumentException;

/**
 * Form `POST /api/admin/concessions/update`: gửi đủ tên, giá, trạng thái bán và `expected_updated_at`.
 * Gửi `sku` là sai: SKU bất biến.
 */
final class ConcessionUpdateRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $this->rejectFields(['sku']);
        $strings = $this->postStrings(['name', 'price_vnd', 'is_active']);
        if (preg_match('/\A(0|[1-9][0-9]{0,9})\z/D', $strings['price_vnd']) !== 1
            || !in_array($strings['is_active'], ['0', '1'], true)) {
            throw new InvalidArgumentException('price_vnd must be a whole number and is_active 0 or 1.');
        }

        return [
            'concession_id' => $this->postPositiveInt('concession_id'),
            'name' => $strings['name'],
            'price_vnd' => (int) $strings['price_vnd'],
            'is_active' => $strings['is_active'] === '1',
            'expected_updated_at' => $this->expectedUpdatedAt(),
        ];
    }

    public function concessionId(): int
    {
        return $this->parsed('concession_id');
    }

    public function itemName(): string
    {
        return $this->parsed('name');
    }

    public function priceVnd(): int
    {
        return $this->parsed('price_vnd');
    }

    public function active(): bool
    {
        return $this->parsed('is_active');
    }

    public function expectedToken(): ?string
    {
        return $this->parsed('expected_updated_at');
    }
}
