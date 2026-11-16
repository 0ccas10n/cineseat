<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

final readonly class QueryResult
{
    /** @param array<string,mixed> $rawSafe */
    public function __construct(
        public string $status,
        public ?int $capturedAmountVnd,
        public array $rawSafe
    ) {
    }
}
