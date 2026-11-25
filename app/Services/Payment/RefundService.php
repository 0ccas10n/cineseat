<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Core\Database;
use App\Legacy\Models\Refund;

/** Tạo yêu cầu bù trừ trong transaction capture, không gọi gateway. */
final class RefundService
{
    private readonly Refund $refunds;

    public function __construct(Database $database)
    {
        $this->refunds = new Refund($database);
    }

    public function requestCompensation(
        int $transactionId,
        int $reviewId,
        int $amountVnd,
        string $provider,
        string $merchantAccountCode,
        string $reason,
        string $now
    ): int {
        return $this->refunds->insert([
            'publicCode' => bin2hex(random_bytes(24)), 'transactionId' => $transactionId,
            'reviewId' => $reviewId, 'amountVnd' => $amountVnd, 'refundRef' => bin2hex(random_bytes(24)),
            'provider' => $provider, 'merchantAccountCode' => $merchantAccountCode,
            'reason' => $reason, 'now' => $now,
        ]);
    }
}
