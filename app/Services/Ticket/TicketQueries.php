<?php

declare(strict_types=1);

namespace App\Services\Ticket;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;

/**
 * Câu SQL của vé trên connection được tiêm. Không mở/đóng transaction: service sở hữu transaction.
 * Dòng trả về dạng mảng như model cũ, kiểu theo driver (caller tự ép).
 */
final class TicketQueries
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Khóa đúng hàng vé (`FOR UPDATE OF t`); đơn, suất, phòng và dòng đơn chỉ đọc, không khóa.
     *
     * @return array<string,mixed>|null
     */
    public function lockForCheckinByHash(string $hash): ?array
    {
        if (strlen($hash) !== 32) {
            throw new InvalidArgumentException('Hash vé phải dài 32 byte.');
        }

        $row = $this->connection->selectOne(
            'SELECT t.id, t.state, t.checked_in_at, t.booking_id, b.public_code,
                    b.status AS booking_status, s.status AS showtime_status, s.starts_at, s.ends_at,
                    s.movie_title_snapshot, r.code AS room_code, bi.seat_code_snapshot
             FROM tickets t
             JOIN bookings b ON b.id = t.booking_id
             JOIN showtimes s ON s.id = t.showtime_id
             JOIN rooms r ON r.id = s.room_id
             JOIN booking_items bi ON bi.id = t.booking_item_id
             WHERE t.qr_token_hash = ? FOR UPDATE OF t',
            [$hash],
            false
        );

        return $row === null ? null : (array) $row;
    }

    /** Giờ UTC của DB; đọc sau khi đã khóa vé. */
    public function dbNow(): string
    {
        $row = $this->connection->selectOne('SELECT UTC_TIMESTAMP(6) AS now', [], false);
        if ($row === null || !is_string($row->now)) {
            throw new LogicException('Không đọc được thời gian DB để check-in.');
        }

        return $row->now;
    }

    /** `issued` → `checked_in`; trả số hàng đổi (0 hoặc 1). */
    public function markCheckedIn(int $id, int $userId, string $now): int
    {
        return $this->connection->update(
            "UPDATE tickets SET state = 'checked_in', checked_in_at = ?, checked_in_by = ?, updated_at = ?
             WHERE id = ? AND state = 'issued'",
            [$now, $userId, $now, $id]
        );
    }
}
