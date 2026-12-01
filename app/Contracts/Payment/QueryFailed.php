<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Query không cho ra kết quả. `reason` là mã ngắn an toàn để ghi log, không chứa dữ liệu của cổng. */
final class QueryFailed extends RuntimeException
{
    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        if (preg_match('/\A[a-z0-9_]{1,40}\z/D', $reason) !== 1) {
            throw new InvalidArgumentException('Mã lý do query không hợp lệ.');
        }
        parent::__construct('Query cổng thanh toán thất bại: ' . $reason, 0, $previous);
    }
}
