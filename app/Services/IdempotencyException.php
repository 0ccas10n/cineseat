<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/** Lý do IdempotencyService không hoàn tất được thao tác hoặc không xác nhận được kết quả. */
final class IdempotencyException extends RuntimeException
{
    public const INCONSISTENT_STATE = 'INCONSISTENT_STATE';
    public const ROLLBACK_FAILED = 'ROLLBACK_FAILED';
    public const COMMIT_OUTCOME_UNKNOWN = 'COMMIT_OUTCOME_UNKNOWN';

    /** @param array<string,mixed> $context */
    private function __construct(string $message, private readonly array $context, ?Throwable $previous = null)
    {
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
