<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;
use InvalidArgumentException;

/** Ticket (M2b, TASKS 9.9) — vé phát lúc confirm (`TicketIssuer`), 1 vé/`booking_item`. */
final class Ticket extends Model
{
    /**
     * Một INSERT nhiều VALUES (khuôn `ShowtimeSeat::insertSnapshot`/`BookingItem::insertMany`).
     *
     * @param list<array{publicCode:string,bookingItemId:int,bookingId:int,showtimeId:int,
     *                   seatId:int,qrTokenHash:string,qrTokenCiphertext:string,qrKeyId:string,
     *                   issuedAt:string}> $rows
     */
    public function insertMany(array $rows): int
    {
        if ($rows === []) {
            throw new InvalidArgumentException('Danh sách vé rỗng.');
        }

        $params = [];
        foreach ($rows as $row) {
            array_push(
                $params,
                $row['publicCode'],
                $row['bookingItemId'],
                $row['bookingId'],
                $row['showtimeId'],
                $row['seatId'],
                $row['qrTokenHash'],
                $row['qrTokenCiphertext'],
                $row['qrKeyId'],
                $row['issuedAt'],
                $row['issuedAt'],
                $row['issuedAt']
            );
        }

        $tuple = "(?, ?, ?, ?, ?, ?, ?, 'issued', ?, ?, ?, ?)";

        return $this->execute(
            'INSERT INTO tickets (public_code, booking_item_id, booking_id, showtime_id, seat_id,
                    qr_token_hash, qr_token_ciphertext, state, qr_key_id, issued_at, created_at, updated_at)
             VALUES ' . implode(', ', array_fill(0, count($rows), $tuple)),
            $params
        );
    }

    /**
     * Đọc lại vé vừa phát, CÙNG thứ tự `seat_id ASC` mà `insertMany()` nhận vào (`TicketIssuer`
     * dựa vào thứ tự này để khớp `id` thật với `rawToken` tương ứng, vì `lastInsertId()` chỉ
     * cho id dòng đầu của 1 câu INSERT nhiều VALUES).
     *
     * @return list<array{id:int,seatId:int}>
     */
    public function findIssuedByBooking(int $bookingId): array
    {
        $rows = $this->fetchAll(
            'SELECT id, seat_id FROM tickets WHERE booking_id = ? ORDER BY seat_id ASC',
            [$bookingId]
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'seatId' => (int) $row['seat_id'],
        ], $rows);
    }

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
}
