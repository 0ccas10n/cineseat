<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/** Ghi và tái dùng review theo bất biến một lý do mỗi attempt. */
final class PaymentReview extends Model
{
    /** @param array{transactionId:int,reason:string,notes:string,now:string} $row */
    public function insert(array $row): int
    {
        $this->execute(
            "INSERT INTO payment_reviews (transaction_id, reason, status, notes, created_at, updated_at)
             VALUES (?, ?, 'open', ?, ?, ?)",
            [$row['transactionId'], $row['reason'], $row['notes'], $row['now'], $row['now']]
        );
        return (int) $this->lastInsertId();
    }

    public function lockByTransactionAndReason(int $transactionId, string $reason): ?array
    {
        return $this->fetchOne(
            'SELECT id, transaction_id, reason FROM payment_reviews WHERE transaction_id = ? AND reason = ? FOR UPDATE',
            [$transactionId, $reason]
        );
    }
}
