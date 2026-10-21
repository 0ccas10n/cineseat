<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 423 — tài khoản `status='locked'`. KHÔNG rotate session, KHÔNG phát cookie.
 */
final class AccountLockedException extends AuthException
{
    public function __construct(string $message = 'Account is locked')
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return 423;
    }
}
