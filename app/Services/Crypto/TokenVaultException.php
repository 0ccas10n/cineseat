<?php

declare(strict_types=1);

namespace App\Services\Crypto;

use RuntimeException;

/**
 * Lỗi cấu hình khóa hoặc giải mã của TokenVault (F1c).
 *
 * Lý do luôn dựng từ template cố định (không chứa kid/khóa/ciphertext), nên
 * safeReason() là giá trị duy nhất được phép ghi log — không log getMessage().
 */
final class TokenVaultException extends RuntimeException
{
    public function __construct(private readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function safeReason(): string
    {
        return $this->reason;
    }
}
