<?php

declare(strict_types=1);

namespace App\Services\Payment;

/** Kết quả `PaymentService::applyVerified()` (M2b) — không có field số vé/outbox (D1 plan M2b). */
final readonly class ApplyOutcome
{
    public const CONFIRMED = 'confirmed';
    public const FAILED = 'failed';
    public const REPLAYED = 'replayed';

    public function __construct(
        public string $outcome,
        public string $bookingCode,
        public int $paymentTransactionId
    ) {
    }
}
