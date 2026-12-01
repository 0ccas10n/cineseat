<?php

declare(strict_types=1);

namespace App\Services\Payment;

use RuntimeException;
use Throwable;

/** Lỗi nghiệp vụ của sổ hoàn tiền; `reason()` là mã cố định, không mang dữ liệu người nhập. */
final class RefundException extends RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const INVALID_INPUT = 'invalid_input';
    public const INVALID_STATE = 'invalid_state';
    public const STALE_VERSION = 'stale_version';
    public const NOT_CAPTURED = 'not_captured';
    public const WINNING_PAYMENT = 'winning_payment';
    public const OVER_LIMIT = 'over_limit';
    public const ACTIVE_REFUND_EXISTS = 'active_refund_exists';
    public const EVIDENCE_REQUIRED = 'evidence_required';
    public const DUPLICATE_REFUND_ID = 'duplicate_refund_id';
    /** Chỉ người đã bắt đầu chuyển tiền được ghi "thất bại". */
    public const NOT_EXECUTOR = 'not_executor';
    public const COMMIT_UNKNOWN = 'commit_unknown';

    private function __construct(private readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct('Refund bị từ chối: ' . $reason, 0, $previous);
    }

    public static function of(string $reason, ?Throwable $previous = null): self
    {
        return new self($reason, $previous);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
