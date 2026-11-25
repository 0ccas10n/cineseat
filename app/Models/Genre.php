<?php

// Model Eloquent cho bảng genres.

declare(strict_types=1);

namespace App\Models;

final class Genre extends Model
{
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
