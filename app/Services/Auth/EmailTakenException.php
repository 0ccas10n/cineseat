<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 409 — email đã được sử dụng bởi user khác (UQ `uq_users_email` chặn).
 *
 * AuthService ném exception này ở 2 lớp:
 * 1. Pre-check UX qua `User::findByEmail` trước INSERT.
 * 2. PDOException SQLSTATE 23000 / MySQL code 1062 + tên UQ `uq_users_email`
 *    khi INSERT fail (race: pre-check miss do transaction giữa).
 *
 * KHÔNG biến mọi PDOException thành EmailTakenException — chỉ match đúng
 * constraint đã nêu. Các lỗi khác bubble up.
 */
final class EmailTakenException extends AuthException
{
    public function __construct(string $message = 'Email already taken')
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return 409;
    }
}
