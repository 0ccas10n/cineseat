<?php

declare(strict_types=1);

namespace App\Legacy;

/**
 * CSRF cho route cũ chạy trên session Laravel: token là `session()->token()` (Q-P4-3).
 * Tham số visitor id giữ lại để controller cũ không phải đổi chữ ký gọi.
 */
final class LegacyCsrf
{
    public function fieldName(): string
    {
        return '_token';
    }

    public function headerName(): string
    {
        return 'X-CSRF-Token';
    }

    public function validateToken(int $visitorId, ?string $token): bool
    {
        $expected = session()->token();

        return is_string($expected) && $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    public function getOrCreateToken(int $visitorId): string
    {
        return (string) session()->token();
    }
}
