<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

use InvalidArgumentException;

/** Chỉ nhận bằng chứng query đã xác thực; API thành công không đồng nghĩa đã thu tiền. */
final readonly class QueryResult
{
    /**
     * @param array<string,mixed> $rawSafe
     * @param ?int $observedAmountVnd số tiền cổng báo cho kết quả KHÔNG thu; lệch với attempt thì giữ để đối soát
     */
    public function __construct(
        public string $status,
        public ?int $capturedAmountVnd,
        public array $rawSafe,
        public ?string $gatewayTransactionId = null,
        public ?string $providerPaidAt = null,
        public ?int $observedAmountVnd = null
    ) {
        // `suspect`: cổng báo có thể đã hoặc sẽ trừ tiền, chờ người đối soát.
        if (!in_array($status, ['captured', 'pending', 'failed', 'suspect', 'not_found', 'unknown'], true)) {
            throw new InvalidArgumentException('Trạng thái query không hợp lệ.');
        }
        if (($status === 'captured' && ($capturedAmountVnd === null || $capturedAmountVnd <= 0))
            || ($status !== 'captured' && $capturedAmountVnd !== null)) {
            throw new InvalidArgumentException('Số tiền capture không khớp trạng thái query.');
        }
        if ($observedAmountVnd !== null && ($status === 'captured' || $observedAmountVnd <= 0)) {
            throw new InvalidArgumentException('Số tiền quan sát không khớp trạng thái query.');
        }
    }
}
