<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Illuminate\Database\Connection;

/** Tạo yêu cầu bù trừ trong transaction capture, không gọi gateway. `$requestedBy` null là hệ thống. */
final class RefundService
{
    private readonly PaymentRecordQueries $records;

    public function __construct(Connection $connection)
    {
        $this->records = new PaymentRecordQueries($connection);
    }

    public function requestCompensation(
        int $transactionId,
        int $reviewId,
        int $amountVnd,
        string $provider,
        string $merchantAccountCode,
        string $reason,
        string $now,
        ?int $requestedBy = null
    ): int {
        return $this->records->insertRefund([
            'publicCode' => bin2hex(random_bytes(24)), 'transactionId' => $transactionId,
            'reviewId' => $reviewId, 'amountVnd' => $amountVnd, 'refundRef' => bin2hex(random_bytes(24)),
            'provider' => $provider, 'merchantAccountCode' => $merchantAccountCode,
            'reason' => $reason, 'now' => $now, 'requestedBy' => $requestedBy,
        ]);
    }
}
