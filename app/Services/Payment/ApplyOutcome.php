<?php

declare(strict_types=1);

namespace App\Services\Payment;

/** Kết quả `PaymentService::applyVerified()` (M2b) — không có field số vé/job email (D1 plan M2b). */
final readonly class ApplyOutcome
{
    public const CONFIRMED = 'confirmed';
    public const FAILED = 'failed';
    public const REPLAYED = 'replayed';
    public const LATE_CAPTURE = 'late_capture';
    public const DUPLICATE_CAPTURE = 'duplicate_capture';
    public const AMOUNT_MISMATCH = 'amount_mismatch';
    public const UNKNOWN_OUTCOME = 'unknown_outcome';
    public const IGNORED = 'ignored';

    public function __construct(
        public string $outcome,
        public string $bookingCode,
        public int $paymentTransactionId,
        public ?int $reviewId = null,
        public ?int $refundId = null
    ) {
    }
}
