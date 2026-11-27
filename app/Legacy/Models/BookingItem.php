<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/** Giá và nhãn ghế là snapshot từ inventory đã khóa, không tra layout hiện tại. */
final class BookingItem extends Model
{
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
