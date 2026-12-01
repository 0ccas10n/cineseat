<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 503 — storage lỗi (PDO fail) hoặc prerequisite thiếu (role seed chưa có).
 * KHÔNG fallback cấp guest mới; KHÔNG trả `InvalidCredentialsException` để
 * giấu lỗi DB.
 *
 * Batch B không có `TooManyRequestsException` vì rate limit hoãn sang đợt
 * riêng (chưa có schema).
 */
final class ServiceUnavailableException extends AuthException
{
    public function __construct(
        string $message = 'Service temporarily unavailable',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function statusCode(): int
    {
        return 503;
    }
}
