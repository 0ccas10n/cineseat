<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 409 — email Google trùng một tài khoản mật khẩu có sẵn. Không tự liên kết (Q21 D2): đăng ký không xác minh email nên
 * tự liên kết mở đường chiếm tài khoản trước; người dùng phải đăng nhập bằng mật khẩu.
 */
final class GoogleEmailTakenException extends AuthException
{
    public function __construct(string $message = 'Email already registered with a password')
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return 409;
    }
}
