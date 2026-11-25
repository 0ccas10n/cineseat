<?php

// Model Eloquent cho bảng refunds.
// Model PDO tương ứng: App\Legacy\Models\Refund.

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Refund extends Model
{
    protected function casts(): array
    {
        return [
            'amount_vnd' => 'integer',
            'provider_refunded_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'lease_until' => 'immutable_datetime',
            'next_check_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class);
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(PaymentReview::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }
}
