<?php

// Model Eloquent cho bảng tickets.
// Model PDO tương ứng: App\Legacy\Models\Ticket.

declare(strict_types=1);

namespace App\Models;

use App\Enums\TicketStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Ticket extends Model
{
    protected $hidden = ['qr_token_hash', 'qr_token_ciphertext'];

    protected function casts(): array
    {
        return [
            'state' => TicketStatus::class,
            'issued_at' => 'immutable_datetime',
            'checked_in_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function bookingItem(): BelongsTo
    {
        return $this->belongsTo(BookingItem::class);
    }

    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }
}
