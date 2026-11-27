<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use InvalidArgumentException;

/** Ticket (M2b, TASKS 9.9) — đọc vé để hiển thị và check-in (còn dùng tới P9). */
final class Ticket extends Model
{
    /**
     * @return list<array{publicCode:string,seatId:int,state:string,checkedInAt:?string,ciphertext:string,keyId:string}>
     */
    public function findForDisplayByBooking(int $bookingId): array
    {
        $rows = $this->fetchAll(
            'SELECT public_code, seat_id, state, checked_in_at, qr_token_ciphertext, qr_key_id
             FROM tickets WHERE booking_id = ? ORDER BY seat_id ASC',
            [$bookingId]
        );

        return array_map(static fn (array $row): array => [
            'publicCode' => (string) $row['public_code'],
            'seatId' => (int) $row['seat_id'],
            'state' => (string) $row['state'],
            'checkedInAt' => $row['checked_in_at'],
            'ciphertext' => (string) $row['qr_token_ciphertext'],
            'keyId' => (string) $row['qr_key_id'],
        ], $rows);
    }

    /** @return array<string,mixed>|null */
    public function lockForCheckinByHash(string $hash): ?array
    {
        if (strlen($hash) !== 32) {
            throw new InvalidArgumentException('Hash vé phải dài 32 byte.');
        }

        return $this->fetchOne(
            'SELECT t.id, t.state, t.checked_in_at, t.booking_id, b.public_code,
                    b.status AS booking_status, s.status AS showtime_status, s.starts_at, s.ends_at,
                    s.movie_title_snapshot, r.code AS room_code, bi.seat_code_snapshot
             FROM tickets t
             JOIN bookings b ON b.id = t.booking_id
             JOIN showtimes s ON s.id = t.showtime_id
             JOIN rooms r ON r.id = s.room_id
             JOIN booking_items bi ON bi.id = t.booking_item_id
             WHERE t.qr_token_hash = ? FOR UPDATE OF t',
            [$hash]
        );
    }

    public function markCheckedIn(int $id, int $userId, string $now): int
    {
        return $this->execute(
            "UPDATE tickets SET state = 'checked_in', checked_in_at = ?, checked_in_by = ?, updated_at = ?
             WHERE id = ? AND state = 'issued'",
            [$now, $userId, $now, $id]
        );
    }
}
