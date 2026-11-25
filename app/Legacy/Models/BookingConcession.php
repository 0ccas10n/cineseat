<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/** Snapshot sku/tên/giá tại lúc đặt; không tra lại danh mục hiện tại. */
final class BookingConcession extends Model
{
    /** @param list<array{concessionId:int,sku:string,name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}> $rows */
    public function insertMany(int $bookingId, array $rows, string $now): int
    {
        if ($rows === []) {
            return 0;
        }

        $params = [];
        foreach ($rows as $row) {
            array_push(
                $params,
                $bookingId,
                $row['concessionId'],
                $row['sku'],
                $row['name'],
                $row['quantity'],
                $row['unitPriceVnd'],
                $row['lineTotalVnd'],
                $now,
                $now
            );
        }

        return $this->execute(
            'INSERT INTO booking_concessions (booking_id, concession_id, sku_snapshot, name_snapshot,
                                               quantity, unit_price_vnd, line_total_vnd, created_at, updated_at)
             VALUES ' . implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?, ?, ?)')),
            $params
        );
    }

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
