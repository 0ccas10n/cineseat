<?php

// Model Eloquent cho bảng concessions.
// Khóa giá lúc đặt vé nằm ở App\Services\BookingQueries.

declare(strict_types=1);

namespace App\Models;

final class Concession extends Model
{
    protected function casts(): array
    {
        return [
            'price_vnd' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
