<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/** Snapshot sku/tên/giá tại lúc đặt; không tra lại danh mục hiện tại. */
final class BookingConcession extends Model
{
    /** @return list<array{name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}> */
    public function findByBooking(int $bookingId): array
    {
        $rows = $this->fetchAll(
            'SELECT name_snapshot, quantity, unit_price_vnd, line_total_vnd
             FROM booking_concessions WHERE booking_id = ? ORDER BY id ASC',
            [$bookingId]
        );
        return array_map(static fn (array $row): array => [
            'name' => (string) $row['name_snapshot'],
            'quantity' => (int) $row['quantity'],
            'unitPriceVnd' => (int) $row['unit_price_vnd'],
            'lineTotalVnd' => (int) $row['line_total_vnd'],
        ], $rows);
    }
}
