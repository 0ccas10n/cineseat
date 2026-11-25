<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use InvalidArgumentException;

/** BookingAccessToken (M2b, TASKS 9.9) — token xem đơn cho khách (`BookingAccessTokenIssuer`). */
final class BookingAccessToken extends Model
{
    public function findActiveBookingIdByHash(string $tokenHash): ?int
    {
        if (strlen($tokenHash) !== 32) {
            throw new InvalidArgumentException('Hash token phải dài 32 byte.');
        }

        $row = $this->fetchOne(
            "SELECT booking_id FROM booking_access_tokens
             WHERE token_hash = ? AND purpose = 'view_booking'
               AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(6)
             LIMIT 1",
            [$tokenHash]
        );

        return $row === null ? null : (int) $row['booking_id'];
    }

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
