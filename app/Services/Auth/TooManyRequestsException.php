<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 429 — vượt rate limit quota.
 *
 * `retryAfter` là số giây nguyên dương đến hết window, tính từ mốc thời
 * gian DB đã dùng để kiểm tra.
 */
final class TooManyRequestsException extends AuthException
{
    public function __construct(
        public readonly int $retryAfter,
        string $message = 'Too many requests'
    ) {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return 429;
    }

    /**
     * @return array<string, string>
     */
    public function retryAfterHeaders(): array
    {
        return ['Retry-After' => (string) $this->retryAfter];
    }
}