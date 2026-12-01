<?php

declare(strict_types=1);

namespace App\Services\Audit;

use InvalidArgumentException;

/**
 * AuditRedactor — lọc dữ liệu trước khi ghi `before_safe`/`after_safe` (F1b, D9).
 *
 * Thứ tự: allowlist top-level → denylist thắng allowlist ở mọi cấp → che email/điện thoại
 * → cắt chuỗi dài. Chỉ nhận scalar/null/array (sâu tối đa 4); kiểu khác bị từ chối để
 * không có giá trị nào được mã hoá JSON ngoài kiểm soát. Không đổi mảng đầu vào.
 */
final class AuditRedactor
{
    public const REDACTED = '[REDACTED]';

    private const MAX_DEPTH = 4;
    private const MAX_STRING = 500;

    /** Khoá chuẩn hoá (lowercase, bỏ `_`/`-`) chứa một trong các chuỗi này ⇒ che giá trị. */
    private const SENSITIVE = [
        'password', 'passwd', 'secret', 'token', 'signature', 'securehash', 'hash',
        'ciphertext', 'apikey', 'authorization', 'cookie', 'csrf', 'otp',
    ];

    private const EMAIL_PATTERN = '/[^\s@]+@[^\s@]+\.[^\s@]+/u';

    /**
     * @param array<string|int,mixed>|null $data
     * @param list<string> $allowedFields field top-level được giữ
     * @return array<string|int,mixed>|null
     * @throws InvalidArgumentException giá trị không an toàn để mã hoá
     */
    public function redact(?array $data, array $allowedFields): ?array
    {
        if ($data === null) {
            return null;
        }
        $result = [];
        foreach ($data as $key => $value) {
            if (!in_array($key, $allowedFields, true)) {
                continue;
            }
            $result[$key] = $this->clean($key, $value, 2);
        }
        return $result;
    }

    /** `$level` = cấp của $value nếu nó là array (mảng đầu vào là cấp 1). */
    private function clean(string|int $key, mixed $value, int $level): mixed
    {
        if (is_string($key) && $this->isSensitive($key)) {
            return self::REDACTED;
        }
        if (is_array($value)) {
            if ($level > self::MAX_DEPTH) {
                throw new InvalidArgumentException('audit data nested too deeply');
            }
            $out = [];
            foreach ($value as $childKey => $child) {
                $out[$childKey] = $this->clean($childKey, $child, $level + 1);
            }
            return $out;
        }
        if (is_string($value)) {
            return $this->cleanString(is_string($key) ? $this->normalize($key) : '', $value);
        }
        if (is_float($value) && !is_finite($value)) {
            throw new InvalidArgumentException('audit data contains a non-finite float');
        }
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        throw new InvalidArgumentException('audit data contains an unsupported type');
    }

    private function cleanString(string $normalizedKey, string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('audit data contains invalid UTF-8');
        }
        if (str_contains($normalizedKey, 'email')) {
            $value = str_contains($value, '@') ? $this->maskEmail($value) : '***';
        } elseif (str_contains($normalizedKey, 'phone')) {
            $value = '***' . substr((string) preg_replace('/\D/', '', $value), -3);
        } else {
            $value = (string) preg_replace_callback(
                self::EMAIL_PATTERN,
                fn(array $m): string => $this->maskEmail($m[0]),
                $value
            );
        }
        if (mb_strlen($value) > self::MAX_STRING) {
            $value = mb_substr($value, 0, self::MAX_STRING) . '…';
        }
        return $value;
    }

    /** `khang@example.com` → `k***@example.com`. */
    private function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');
        $local = (string) substr($email, 0, (int) $at);
        return mb_substr($local, 0, 1) . '***' . substr($email, (int) $at);
    }

    private function isSensitive(string $key): bool
    {
        $normalized = $this->normalize($key);
        foreach (self::SENSITIVE as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }
        return false;
    }

    private function normalize(string $key): string
    {
        return str_replace(['_', '-'], '', strtolower($key));
    }
}
