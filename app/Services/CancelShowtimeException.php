<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/** Lý do ShowtimeCanceller từ chối hoặc không xác nhận được kết quả. */
final class CancelShowtimeException extends RuntimeException
{
    public const NOT_FOUND = 'NOT_FOUND';
    public const CALLER_TRANSACTION = 'CALLER_TRANSACTION';
    public const ROOM_CHANGED = 'ROOM_CHANGED';
    public const NOT_CANCELLABLE = 'NOT_CANCELLABLE';
    public const INCONSISTENT_STATE = 'INCONSISTENT_STATE';
    public const COMMIT_OUTCOME_UNKNOWN = 'COMMIT_OUTCOME_UNKNOWN';
    public const TRANSACTION_CLOSE_FAILED = 'TRANSACTION_CLOSE_FAILED';
    public const ROLLBACK_FAILED = 'ROLLBACK_FAILED';

    /** @param array<string,mixed> $context */
    private function __construct(
        string $reason,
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
        return new self(
            $reason,
            $message,
            ['reason' => $reason] + $context,
            $previous,
            $graftedFrom
        );
    }

    public function reason(): string
    {
        return $this->context['reason'];
    }

    /** @return array<string,mixed> */
    public function context(): array
    {
        return $this->context;
    }
}
