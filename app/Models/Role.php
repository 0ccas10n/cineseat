<?php

// Model Eloquent cho bảng roles.
// Model PDO tương ứng: App\Legacy\Models\Role.

declare(strict_types=1);

namespace App\Models;

final class Role extends Model
{
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
