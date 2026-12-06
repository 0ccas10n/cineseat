<?php

declare(strict_types=1);

namespace App\Services\Auth;

/** Danh tính Google đã chuẩn hóa: `sub` là định danh bền, email chữ thường, tên đã trim (có thể rỗng). */
final readonly class GoogleIdentity
{
    public function __construct(
        public string $sub,
        public string $email,
        public bool $emailVerified,
        public string $name,
    ) {
    }
}
