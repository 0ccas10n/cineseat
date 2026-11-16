<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** BookingAccessToken (M2b, TASKS 9.9) — token xem đơn cho khách (`BookingAccessTokenIssuer`). */
final class BookingAccessToken extends Model
{
    /** @param array{bookingId:int,tokenHash:string,expiresAt:string,now:string} $row */
    public function insert(array $row): int
    {
        $this->execute(
            "INSERT INTO booking_access_tokens (booking_id, token_hash, purpose, expires_at, created_at, updated_at)
             VALUES (?, ?, 'view_booking', ?, ?, ?)",
            [$row['bookingId'], $row['tokenHash'], $row['expiresAt'], $row['now'], $row['now']]
        );
        return (int) $this->lastInsertId();
    }
}
