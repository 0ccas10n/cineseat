<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

/** Phản hồi HTTP trả provider sau IPN — không phụ thuộc `App\Core\Response`. */
final readonly class GatewayAckResponse
{
    /** @param array<string,string> $headers */
    public function __construct(
        public int $statusCode,
        public string $body,
        public array $headers
    ) {
    }
}
