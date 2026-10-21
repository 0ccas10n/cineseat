<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 401 — phiên chưa được xác thực (guest cố truy cập route yêu cầu auth).
 */
final class AuthRequiredException extends AuthException
{
    public function __construct(string $message = 'Authentication required')
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return 401;
    }
}
