<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/** Lý do AdminMovieService từ chối hoặc không xác nhận được kết quả ghi phim. */
final class MovieException extends RuntimeException
{
    // Dữ liệu form sai nghiệp vụ; `context()['field']` chỉ trường lỗi.
    public const INVALID_INPUT = 'INVALID_INPUT';

    // Trạng thái phim / xung đột.
    public const NOT_FOUND = 'NOT_FOUND';
    public const STALE = 'STALE';
    public const ARCHIVED = 'ARCHIVED';
    public const NOT_ARCHIVED = 'NOT_ARCHIVED';
    public const HAS_ACTIVE_SHOWTIMES = 'HAS_ACTIVE_SHOWTIMES';
    public const SLUG_CONFLICT = 'SLUG_CONFLICT';
    public const INCONSISTENT_STATE = 'INCONSISTENT_STATE';

    // Transaction.
    public const CALLER_TRANSACTION = 'CALLER_TRANSACTION';
    public const TRANSACTION_BEGIN_FAILED = 'TRANSACTION_BEGIN_FAILED';
    public const COMMIT_OUTCOME_UNKNOWN = 'COMMIT_OUTCOME_UNKNOWN';
    public const TRANSACTION_CLOSE_FAILED = 'TRANSACTION_CLOSE_FAILED';
    public const ROLLBACK_FAILED = 'ROLLBACK_FAILED';

    /** @param array<string,mixed> $context */
    private function __construct(
        string $message,
        private readonly array $context,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** @param array<string,mixed> $context */
    public static function of(string $reason, string $message, array $context = [], ?Throwable $previous = null): self
    {
        return new self($message, ['reason' => $reason] + $context, $previous);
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
