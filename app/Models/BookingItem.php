<?php

// Model Eloquent cho bảng booking_items.
// Model PDO tương ứng: App\Legacy\Models\BookingItem.

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BookingItem extends Model
{
    protected function casts(): array
    {
        return [
            'unit_price_vnd' => 'integer',
            'discount_vnd' => 'integer',
            'final_price_vnd' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
