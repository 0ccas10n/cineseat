<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/** Phân biệt từ chối nghiệp vụ với lỗi không xác nhận được transaction. */
final class BookingException extends RuntimeException
{
    public const HOLD_NOT_FOUND = 'HOLD_NOT_FOUND';
    public const HOLD_EXPIRED = 'HOLD_EXPIRED';
    public const HOLD_NOT_ACTIVE = 'HOLD_NOT_ACTIVE';
    public const SHOWTIME_NOT_ON_SALE = 'SHOWTIME_NOT_ON_SALE';
    public const LOGIN_REQUIRED = 'LOGIN_REQUIRED';
    public const BOOKING_NOT_FOUND = 'BOOKING_NOT_FOUND';
    public const BOOKING_EXPIRED = 'BOOKING_EXPIRED';
    public const BOOKING_NOT_CANCELLABLE = 'BOOKING_NOT_CANCELLABLE';
    public const INVALID_BOOKING = 'INVALID_BOOKING';
    public const INCONSISTENT_STATE = 'INCONSISTENT_STATE';
    public const CALLER_TRANSACTION = 'CALLER_TRANSACTION';
    public const COMMIT_OUTCOME_UNKNOWN = 'COMMIT_OUTCOME_UNKNOWN';
    public const TRANSACTION_CLOSE_FAILED = 'TRANSACTION_CLOSE_FAILED';
    public const ROLLBACK_FAILED = 'ROLLBACK_FAILED';

    /** @param array<string,mixed> $context */
    private function __construct(
        string $message,
        private readonly array $context,
        ?Throwable $previous = null,
        ?Throwable $graftedFrom = null
    ) {
        if ($graftedFrom !== null) {
            $message .= ' [gốc: ' . $graftedFrom->getMessage() . ']';
        }
        parent::__construct($message, 0, $previous);
    }

    /** @param array<string,mixed> $context */
    public static function of(
        string $reason,
        string $message,
        array $context = [],
        ?Throwable $previous = null,
        ?Throwable $graftedFrom = null
    ): self {
        return new self($message, ['reason' => $reason] + $context, $previous, $graftedFrom);
    }

    public function reason(): string
    {
        return $this->context['reason'];
    }

    public function isClientError(): bool
    {
        return in_array($this->reason(), [
            self::HOLD_NOT_FOUND,
            self::HOLD_EXPIRED,
            self::HOLD_NOT_ACTIVE,
            self::SHOWTIME_NOT_ON_SALE,
            self::LOGIN_REQUIRED,
            self::BOOKING_NOT_FOUND,
            self::BOOKING_EXPIRED,
            self::BOOKING_NOT_CANCELLABLE,
            self::INVALID_BOOKING,
        ], true);
    }

    /** @return array<string,mixed> */
    public function context(): array
    {
        return $this->context;
    }
}
