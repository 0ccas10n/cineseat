<?php

// Model Eloquent cho bảng idempotency_keys.
// Model PDO tương ứng: App\Legacy\Models\IdempotencyKey.

declare(strict_types=1);

namespace App\Models;

final class IdempotencyKey extends Model
{
    protected $hidden = ['actor_scope_hash', 'key_hash', 'request_hash', 'lease_token'];

    protected function casts(): array
    {
        return [
            'lease_until' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
