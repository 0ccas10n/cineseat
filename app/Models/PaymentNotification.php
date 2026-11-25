<?php

// Model Eloquent cho bảng payment_notifications.
// Model PDO tương ứng: App\Legacy\Models\PaymentNotification.

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PaymentNotification extends Model
{
    protected $hidden = ['event_key', 'payload_hash'];

    protected function casts(): array
    {
        return [
            'observed_amount_vnd' => 'integer',
            'signature_valid' => 'boolean',
            'safe_payload' => 'array',
            'received_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class);
    }
}
