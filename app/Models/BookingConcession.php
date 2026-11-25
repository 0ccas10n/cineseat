<?php

// Model Eloquent cho bảng booking_concessions.
// Model PDO tương ứng: App\Legacy\Models\BookingConcession.

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BookingConcession extends Model
{
    protected function casts(): array
    {
        return [
            'unit_price_vnd' => 'integer',
            'line_total_vnd' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function concession(): BelongsTo
    {
        return $this->belongsTo(Concession::class);
    }
}
