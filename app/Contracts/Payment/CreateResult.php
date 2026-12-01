<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

use InvalidArgumentException;

/** Kết quả tạo giao dịch; `rawSafe` chỉ chứa field an toàn để log (không chữ ký/secret). */
final readonly class CreateResult
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    public const UNKNOWN = 'unknown';

    /** @param array<string,mixed> $rawSafe */
    public function __construct(
        public string $redirectUrl,
        public ?string $gatewayTransactionId,
        public array $rawSafe,
        public string $outcome
    ) {
        if (!in_array($outcome, [self::ACCEPTED, self::REJECTED, self::UNKNOWN], true)) {
            throw new InvalidArgumentException("outcome không hợp lệ: {$outcome}");
        }
    }
}
