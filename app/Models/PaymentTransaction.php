<?php

// Model Eloquent cho bảng payment_transactions.
// Model PDO tương ứng: App\Legacy\Models\PaymentTransaction.

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PaymentTransaction extends Model
{
    protected $hidden = ['payment_url_ciphertext'];

    protected $guarded = ['active_booking_id'];

    protected function casts(): array
    {
        return [
            'amount_vnd' => 'integer',
            'captured_amount_vnd' => 'integer',
            'status' => PaymentStatus::class,
            'gateway_expires_at' => 'immutable_datetime',
            'local_closed_at' => 'immutable_datetime',
            'provider_created_at' => 'immutable_datetime',
            'provider_paid_at' => 'immutable_datetime',
            'captured_observed_at' => 'immutable_datetime',
            'last_queried_at' => 'immutable_datetime',
            'next_reconcile_at' => 'immutable_datetime',
            'reconcile_locked_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
