<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 403 — đã đăng nhập nhưng role không đủ quyền.
 */
final class ForbiddenException extends AuthException
{
    public function __construct(string $message = 'Forbidden')
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return 403;
    }
}
