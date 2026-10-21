<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 422 — sai email hoặc password. KHÔNG phân biệt giữa 2 trường hợp để
 * tránh lộ thông tin user existence qua timing / message.
 *
 * Email không tồn tại: đốt thời gian bằng `password_verify` với hash dummy.
 * AuthService giữ hash dummy ở field private; không in/log.
 */
final class InvalidCredentialsException extends AuthException
{
    public function __construct(string $message = 'Email or password is invalid')
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return 422;
    }
}
