<?php

// Model Eloquent cho bảng showtimes.
// Model PDO tương ứng: App\Legacy\Models\Showtime.

declare(strict_types=1);

namespace App\Models;

use App\Enums\ShowtimeStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Showtime extends Model
{
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'occupied_until' => 'immutable_datetime',
            'sales_open_at' => 'immutable_datetime',
            'sales_close_at' => 'immutable_datetime',
            'status' => ShowtimeStatus::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function movie(): BelongsTo
    {
        return $this->belongsTo(Movie::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function seats(): HasMany
    {
        return $this->hasMany(ShowtimeSeat::class);
    }
}
