<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/** Giá và nhãn ghế là snapshot từ inventory đã khóa, không tra layout hiện tại. */
final class BookingItem extends Model
{
    /** @param list<array{seat_id:int,seat_code:string,seat_type:string,price_vnd:int}> $rows */
    public function insertMany(int $bookingId, int $showtimeId, array $rows, string $now): int
    {
        if ($rows === []) {
            return 0;
        }

        $params = [];
        foreach ($rows as $row) {
            array_push(
                $params,
                $bookingId,
                $showtimeId,
                $row['seat_id'],
                $row['seat_code'],
                $row['seat_type'],
                $row['price_vnd'],
                $row['price_vnd'],
                $now,
                $now
            );
        }

        return $this->execute(
            'INSERT INTO booking_items (booking_id, showtime_id, seat_id, seat_code_snapshot,
                                        seat_type_snapshot, unit_price_vnd, discount_vnd,
                                        final_price_vnd, created_at, updated_at)
             VALUES ' . implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, 0, ?, ?, ?)')),
            $params
        );
    }

    /** @return list<array{seatCode:string,seatType:string,priceVnd:int}> */
    public function findByBooking(int $bookingId): array
    {
        $rows = $this->fetchAll(
            'SELECT seat_code_snapshot, seat_type_snapshot, final_price_vnd
             FROM booking_items WHERE booking_id = ? ORDER BY seat_id ASC',
            [$bookingId]
        );
        return array_map(static fn (array $row): array => [
            'seatCode' => (string) $row['seat_code_snapshot'],
            'seatType' => (string) $row['seat_type_snapshot'],
            'priceVnd' => (int) $row['final_price_vnd'],
        ], $rows);
    }

    /**
     * Đọc KHÔNG khóa (`TicketIssuer`, M2b) — dòng `booking_items` bất biến sau khi tạo
     * (M1b), booking đã bị `applyVerified` khóa `FOR UPDATE` nên không ai ghi thêm được.
     *
     * @return list<array{id:int,seatId:int}>
     */
    public function findSeatIdsByBooking(int $bookingId): array
    {
        $rows = $this->fetchAll(
            'SELECT id, seat_id FROM booking_items WHERE booking_id = ? ORDER BY seat_id ASC',
            [$bookingId]
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'seatId' => (int) $row['seat_id'],
        ], $rows);
    }
}
