<?php

// Model Eloquent cho bảng seat_types.

declare(strict_types=1);

namespace App\Models;

final class SeatType extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
