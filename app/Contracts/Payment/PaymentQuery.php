<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

/** Metadata đã lưu bền để hỏi lại provider (không truyền Model DB vào adapter). */
final readonly class PaymentQuery
{
    public function __construct(
        public string $merchantRef,
        public string $provider,
        public string $merchantAccountCode,
        public ?string $gatewayTransactionId,
        public ?string $requestId = null,
        public ?string $protocolVersion = null,
        public ?string $providerCreatedAt = null,
        public ?string $providerCreatedAtRaw = null,
        public ?string $gatewayExpiresAt = null,
        public ?int $amountVnd = null
    ) {
    }
}
