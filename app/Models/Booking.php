<?php

// Model Eloquent cho bảng bookings.
// Model PDO tương ứng: App\Legacy\Models\Booking.

declare(strict_types=1);

namespace App\Models;

use App\Enums\BookingStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Booking extends Model
{
    protected function casts(): array
    {
        return [
            'subtotal_vnd' => 'integer',
            'discount_vnd' => 'integer',
            'total_vnd' => 'integer',
            'status' => BookingStatus::class,
            'expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function visitorSession(): BelongsTo
    {
        return $this->belongsTo(UserSession::class, 'session_id');
    }

    public function showtime(): BelongsTo
    {
        return $this->belongsTo(Showtime::class);
    }

    public function hold(): BelongsTo
    {
        return $this->belongsTo(SeatHold::class);
    }

    public function confirmedPayment(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class, 'confirmed_payment_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BookingItem::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function concessions(): HasMany
    {
        return $this->hasMany(BookingConcession::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }
}
