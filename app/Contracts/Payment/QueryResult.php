<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

use InvalidArgumentException;

/** Chỉ nhận bằng chứng query đã xác thực; API thành công không đồng nghĩa đã thu tiền. */
final readonly class QueryResult
{
    /** @param array<string,mixed> $rawSafe */
    public function __construct(
        public string $status,
        public ?int $capturedAmountVnd,
        public array $rawSafe,
        public ?string $gatewayTransactionId = null,
        public ?string $providerPaidAt = null
    ) {
        if (!in_array($status, ['captured', 'pending', 'failed', 'not_found', 'unknown'], true)) {
            throw new InvalidArgumentException('Trạng thái query không hợp lệ.');
        }
        if (($status === 'captured' && ($capturedAmountVnd === null || $capturedAmountVnd <= 0))
            || ($status !== 'captured' && $capturedAmountVnd !== null)) {
            throw new InvalidArgumentException('Số tiền capture không khớp trạng thái query.');
        }
    }
}
