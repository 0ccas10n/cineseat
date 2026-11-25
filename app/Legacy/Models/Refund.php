<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/** Yêu cầu hoàn tiền hệ thống, chưa duyệt hay thực thi thanh toán. */
final class Refund extends Model
{
    /** @param array{publicCode:string,transactionId:int,reviewId:int,amountVnd:int,refundRef:string,provider:string,merchantAccountCode:string,reason:string,now:string} $row */
    public function insert(array $row): int
    {
        $this->execute(
            "INSERT INTO refunds (public_code, transaction_id, review_id, amount_vnd, currency,
                refund_ref, provider, merchant_account_code, reason, status, requested_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'VND', ?, ?, ?, ?, 'requested', NULL, ?, ?)",
            [$row['publicCode'], $row['transactionId'], $row['reviewId'], $row['amountVnd'],
                $row['refundRef'], $row['provider'], $row['merchantAccountCode'], $row['reason'], $row['now'], $row['now']]
        );
        return (int) $this->lastInsertId();
    }

    public function lockByReviewId(int $reviewId): ?array
    {
        return $this->fetchOne('SELECT id, transaction_id, review_id FROM refunds WHERE review_id = ? ORDER BY id LIMIT 1 FOR UPDATE', [$reviewId]);
    }
}
