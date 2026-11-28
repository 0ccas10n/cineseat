<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Chốt fail-closed cho test chạy job định kỳ: job quét cả DB nên không được có hàng tới hạn hay attempt nào
 * ngoài fixture — KHÔNG phải code production. Class dùng trait phải có HoldFixtureTrait.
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
        foreach (['seat_holds' => 'active', 'bookings' => 'pending_payment'] as $table => $status) {
            $check = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE status=? AND expires_at<=UTC_TIMESTAMP(6)"
                . $outside('showtime_id'));
            $check->execute([$status, ...$owned]);
            $this->assertSame(0, (int) $check->fetchColumn(), 'Fail-closed: job expiry có candidate không thuộc fixture.');
        }
    }
}
