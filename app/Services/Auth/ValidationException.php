<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 422 — input validation fail. Mang field + message để controller hiển thị
 * lại form với thông báo phù hợp.
 */
final class ValidationException extends AuthException
{
    public function __construct(
        private readonly string $field,
        string $message
    ) {
        parent::__construct($message);
    }

    public function field(): string
    {
        return $this->field;
    }

    public function statusCode(): int
    {
        return 422;
    }
}
