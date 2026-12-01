<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/** Lý do HoldService từ chối thao tác giữ ghế hoặc không xác nhận được kết quả. */
final class HoldException extends RuntimeException
{
    public const INVALID_SEATS = 'INVALID_SEATS';
    public const SHOWTIME_NOT_ON_SALE = 'SHOWTIME_NOT_ON_SALE';
    public const SEATS_UNAVAILABLE = 'SEATS_UNAVAILABLE';
    public const ACTIVE_HOLD_EXISTS = 'ACTIVE_HOLD_EXISTS';
    public const HOLD_NOT_FOUND = 'HOLD_NOT_FOUND';
    public const HOLD_EXPIRED = 'HOLD_EXPIRED';
    public const HOLD_NOT_ACTIVE = 'HOLD_NOT_ACTIVE';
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

    /**
     * Lỗi 4xx XÁC ĐỊNH: thao tác bị từ chối và transaction đã rollback, không có resource (F1a dùng để
     * nhả key idempotency). Lỗi hạ tầng hoặc commit không xác định ⇒ false.
     */
    public function isClientError(): bool
    {
        return in_array($this->reason(), [
            self::INVALID_SEATS,
            self::SHOWTIME_NOT_ON_SALE,
            self::SEATS_UNAVAILABLE,
            self::ACTIVE_HOLD_EXISTS,
            self::HOLD_NOT_FOUND,
            self::HOLD_EXPIRED,
            self::HOLD_NOT_ACTIVE,
        ], true);
    }

    /** @return array<string,mixed> */
    public function context(): array
    {
        return $this->context;
    }
}
