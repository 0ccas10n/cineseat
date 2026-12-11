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

    /**
     * Đơn của một tài khoản, mới nhất trước.
     *
     * @return list<array<string,mixed>>
     */
    public function pageByUser(int $userId, int $limit, int $offset): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new InvalidArgumentException('Giới hạn hoặc độ lệch trang không hợp lệ.');
        }

        return array_map(static fn (object $row): array => (array) $row, $this->connection->select(
            'SELECT b.public_code, b.status, b.total_vnd, b.created_at,
                    s.movie_title_snapshot AS movie_title, m.title_en AS movie_title_en, s.starts_at
             FROM bookings b
             JOIN showtimes s ON s.id = b.showtime_id
             LEFT JOIN movies m ON m.id = s.movie_id
             WHERE b.user_id = ?
             ORDER BY b.created_at DESC, b.id DESC
             LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        ));
    }

    /**
     * Vé của đơn kèm ciphertext để dựng QR, `seat_id` tăng dần.
     *
     * @return list<array{publicCode:string,seatId:int,state:string,checkedInAt:?string,ciphertext:string,keyId:string}>
     */
    public function ticketsForDisplay(int $bookingId): array
    {
        return array_map(static fn (object $row): array => [
            'publicCode' => (string) $row->public_code,
            'seatId' => (int) $row->seat_id,
            'state' => (string) $row->state,
            'checkedInAt' => $row->checked_in_at,
            'ciphertext' => (string) $row->qr_token_ciphertext,
            'keyId' => (string) $row->qr_key_id,
        ], $this->connection->select(
            'SELECT public_code, seat_id, state, checked_in_at, qr_token_ciphertext, qr_key_id
             FROM tickets WHERE booking_id = ? ORDER BY seat_id ASC',
            [$bookingId]
        ));
    }

    /** Đơn mà token xem đơn còn hiệu lực theo giờ DB trỏ tới. */
    public function activeBookingIdByTokenHash(string $tokenHash): ?int
    {
        if (strlen($tokenHash) !== 32) {
            throw new InvalidArgumentException('Hash token phải dài 32 byte.');
        }

        $row = $this->connection->selectOne(
            "SELECT booking_id FROM booking_access_tokens
             WHERE token_hash = ? AND purpose = 'view_booking'
               AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(6)
             LIMIT 1",
            [$tokenHash]
        );

        return $row === null ? null : (int) $row->booking_id;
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
