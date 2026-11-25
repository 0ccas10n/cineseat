<?php

declare(strict_types=1);

namespace App\Services;

use App\Legacy\Models\UserSession;

/**
 * CsrfService — quản lý CSRF token lưu trong `user_sessions.payload`.
 *
 * Quy tắc:
 * - Một token / session. Token 32 hex (`random_bytes(16)`).
 * - So sánh timing-safe bằng `hash_equals`.
 * - KHÔNG consume token sau validate — user có thể back+submit form cũ.
 * - Khi sửa payload, giữ các trường khác (`auth_started_at`, ...) bằng
 *   `array_merge`. KHÔNG được ghi đè.
 */
final class CsrfService
{
    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param array<string, mixed> $config ['payload_key' => 'csrf', ...]
     */
    public function __construct(
        private readonly UserSession $userSession,
        array $config
    ) {
        $this->config = $config + [
            'field_name' => '_csrf_token',
            'header_name' => 'X-CSRF-Token',
            'payload_key' => 'csrf',
        ];
    }

    /**
     * Lấy token hiện tại; nếu payload sai/thiếu → sinh mới + ghi đè
     * (giữ các trường khác).
     */
    public function getOrCreateToken(int $sessionId): string
    {
        $payload = $this->userSession->getPayload($sessionId);
        $existing = $this->decodePayload($payload);
        $key = $this->payloadKey();
        if (isset($existing[$key]) && is_string($existing[$key])
            && $this->isValidHexToken($existing[$key])) {
            return $existing[$key];
        }
        $token = bin2hex(random_bytes(16));
        $merged = $existing;
        $merged[$key] = $token;
        $this->userSession->setPayload(
            $sessionId,
            json_encode($merged, JSON_THROW_ON_ERROR)
        );
        return $token;
    }

    /**
     * Validate token (timing-safe). Trả false nếu payload sai hoặc token
     * sai. KHÔNG consume.
     */
    public function validateToken(int $sessionId, ?string $providedToken): bool
    {
        if ($providedToken === null || $providedToken === '') {
            return false;
        }
        $payload = $this->userSession->getPayload($sessionId);
        $existing = $this->decodePayload($payload);
        $key = $this->payloadKey();
        if (!isset($existing[$key]) || !is_string($existing[$key])) {
            return false;
        }
        return hash_equals($existing[$key], $providedToken);
    }

    /**
     * Xoay token (login thành công). Giữ các trường khác trong payload.
     */
    public function rotateToken(int $sessionId): string
    {
        $payload = $this->userSession->getPayload($sessionId);
        $existing = $this->decodePayload($payload);
        $token = bin2hex(random_bytes(16));
        $existing[$this->payloadKey()] = $token;
        $this->userSession->setPayload(
            $sessionId,
            json_encode($existing, JSON_THROW_ON_ERROR)
        );
        return $token;
    }

    public function fieldName(): string
    {
        return (string) $this->config['field_name'];
    }

    public function headerName(): string
    {
        return (string) $this->config['header_name'];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }

    private function payloadKey(): string
    {
        return (string) $this->config['payload_key'];
    }

    private function isValidHexToken(string $token): bool
    {
        return (bool) preg_match('/^[a-f0-9]{32}$/', $token);
    }
}
