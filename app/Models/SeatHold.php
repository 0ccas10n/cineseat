<?php

// Model Eloquent cho bảng seat_holds.
// Ghi và khóa nằm ở App\Services\SeatAllocationQueries.

declare(strict_types=1);

namespace App\Models;

use App\Enums\HoldStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SeatHold extends Model
{
    protected $guarded = ['active_session_id'];

    protected function casts(): array
    {
        return [
            'status' => HoldStatus::class,
            'expires_at' => 'immutable_datetime',
            'hard_expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function visitorSession(): BelongsTo
    {
        return $this->belongsTo(UserSession::class, 'session_id');
    }

    public function showtime(): BelongsTo
    {
        return $this->belongsTo(Showtime::class);
    }

    public function showtimeSeats(): HasMany
    {
        return $this->hasMany(ShowtimeSeat::class, 'hold_id');
    }
}
