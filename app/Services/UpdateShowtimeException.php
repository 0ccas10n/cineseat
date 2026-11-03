<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/** Lý do ShowtimeUpdater từ chối hoặc không xác nhận được kết quả. */
final class UpdateShowtimeException extends RuntimeException
{
    // Input/nghiệp vụ không hợp lệ — cùng nhóm lý do với CreateShowtimeException.
    public const INVALID_INPUT = 'INVALID_INPUT';
    public const INVALID_TIME_WINDOW = 'INVALID_TIME_WINDOW';
    public const STARTS_IN_PAST = 'STARTS_IN_PAST';
    public const MOVIE_NOT_FOUND = 'MOVIE_NOT_FOUND';
    public const MOVIE_NOT_PUBLISHED = 'MOVIE_NOT_PUBLISHED';
    public const ROOM_INACTIVE = 'ROOM_INACTIVE';
    public const CINEMA_INACTIVE = 'CINEMA_INACTIVE';

    // Trạng thái suất / xung đột.
    public const NOT_FOUND = 'NOT_FOUND';
    public const NOT_EDITABLE = 'NOT_EDITABLE';
    public const STALE = 'STALE';
    public const ROOM_CHANGED = 'ROOM_CHANGED';
    public const ROOM_BUSY = 'ROOM_BUSY';
    public const INCONSISTENT_STATE = 'INCONSISTENT_STATE';

    // Transaction.
    public const CALLER_TRANSACTION = 'CALLER_TRANSACTION';
    public const TRANSACTION_BEGIN_FAILED = 'TRANSACTION_BEGIN_FAILED';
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
