<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 409 — session hiện tại đang authenticated. Login lại trên session auth
 * active bị từ chối để:
 * - Tránh "đè" session auth không mong muốn.
 * - Không để session cũ "treo" ngoài ý muốn trên browser khác.
 *
 * Caller phải logout trước rồi login lại.
 *
 * AuthService KHÔNG rotate, KHÔNG tạo session mới, KHÔNG phát cookie khi
 * throw exception này.
 */
final class AlreadyAuthenticatedException extends AuthException
{
    public function __construct(string $message = 'Already authenticated; logout first')
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return 409;
    }
}
