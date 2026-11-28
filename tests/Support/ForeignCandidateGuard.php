<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Chốt fail-closed cho test chạy job định kỳ: job quét cả DB nên ngoài fixture không được có hold `active`,
 * đơn `pending_payment` hay attempt nào — KHÔNG phải code production. Class dùng trait phải có HoldFixtureTrait
 * (khóa độc quyền của fixture chặn writer song song).
 */
trait ForeignCandidateGuard
{
    private function assertNoForeignCandidate(): void
    {
        $owned = array_values($this->ids['showtimes'] ?? []);
        $outside = static fn (string $column): string => $owned === []
            ? ''
            : " AND {$column} NOT IN (" . implode(',', array_fill(0, count($owned), '?')) . ')';

        $payments = $this->pdo->prepare('SELECT COUNT(*) FROM payment_transactions p JOIN bookings b ON b.id=p.booking_id WHERE 1=1'
            . $outside('b.showtime_id'));
        $payments->execute($owned);
        $this->assertSame(0, (int) $payments->fetchColumn(), 'Fail-closed: có payment candidate ngoài fixture.');
        // Kể cả hàng chưa tới hạn: nó có thể tới hạn trong lúc process con đang boot.
        foreach (['seat_holds' => 'active', 'bookings' => 'pending_payment'] as $table => $status) {
            $check = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE status=?" . $outside('showtime_id'));
            $check->execute([$status, ...$owned]);
            $this->assertSame(0, (int) $check->fetchColumn(), 'Fail-closed: job expiry có candidate không thuộc fixture.');
        }
    }
}
