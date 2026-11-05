<?php

declare(strict_types=1);

namespace App\Services\Crypto;

/**
 * TokenVault (F1c, TASKS 13.3) — mã hóa token/payload bằng libsodium crypto_secretbox.
 *
 * - Khóa từ CINEMA_APP_KEYS dạng "kid:base64[,kid:base64...]"; khóa đầu là active,
 *   các khóa sau chỉ để giải mã dữ liệu cũ (xoay khóa).
 * - Ciphertext binary = nonce(24) ‖ secretbox(msg); keyId trả riêng để lưu cột key_id.
 * - Token 256 bit base64url; DB chỉ lưu hash sha256 (32 byte) của chuỗi raw.
 * - Mọi lỗi ném TokenVaultException với lý do template cố định (không lộ khóa).
 */
final class TokenVault
{
    private const KID_PATTERN = '/^[A-Za-z0-9_-]{1,32}$/';

    /**
     * @param array<string, string> $keys kid => khóa raw 32 byte, phần tử đầu là active
     */
    private function __construct(
        private readonly array $keys,
        private readonly string $activeKeyId
    ) {
    }

    public static function fromKeySpec(string $spec): self
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new TokenVaultException('ext-sodium unavailable');
        }
        if (trim($spec) === '') {
            throw new TokenVaultException('CINEMA_APP_KEYS is empty');
        }

        $keys = [];
        foreach (explode(',', $spec) as $index => $entry) {
            $prefix = 'CINEMA_APP_KEYS entry #' . ($index + 1) . ': ';
            $parts = explode(':', trim($entry), 2);
            if (count($parts) !== 2) {
                throw new TokenVaultException($prefix . 'malformed');
            }
            [$kid, $encoded] = $parts;
            if (preg_match(self::KID_PATTERN, $kid) !== 1) {
                throw new TokenVaultException($prefix . 'invalid key id');
            }
            $raw = base64_decode($encoded, true);
            if ($raw === false) {
                throw new TokenVaultException($prefix . 'invalid base64');
            }
            if (strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new TokenVaultException($prefix . 'wrong key length');
            }
            if (array_key_exists($kid, $keys)) {
                throw new TokenVaultException($prefix . 'duplicate key id');
            }
            $keys[$kid] = $raw;
        }

        // Kid toàn số bị PHP đổi thành key int — ép lại string.
        return new self($keys, (string) array_key_first($keys));
    }

    public function activeKeyId(): string
    {
        return $this->activeKeyId;
    }

    /**
     * @return array{raw: string, hash: string}
     */
    public function newToken(): array
    {
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return ['raw' => $raw, 'hash' => self::hashToken($raw)];
    }

    public static function hashToken(string $raw): string
    {
        return hash('sha256', $raw, true);
    }

    /**
     * @return array{ciphertext: string, keyId: string}
     */
    public function encrypt(string $plaintext): array
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox($plaintext, $nonce, $this->keys[$this->activeKeyId]);

        return ['ciphertext' => $nonce . $box, 'keyId' => $this->activeKeyId];
    }

    public function decrypt(string $ciphertext, string $keyId): string
    {
        $minLength = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
        if (!array_key_exists($keyId, $this->keys) || strlen($ciphertext) < $minLength) {
            throw new TokenVaultException('token decryption failed');
        }

        $plaintext = sodium_crypto_secretbox_open(
            substr($ciphertext, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($ciphertext, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->keys[$keyId]
        );
        if ($plaintext === false) {
            throw new TokenVaultException('token decryption failed');
        }

        return $plaintext;
    }

    /**
     * Kiểm khóa khi boot: hợp lệ ⇒ null; production ⇒ ném (fail-closed);
     * môi trường khác ⇒ trả chuỗi cảnh báo (không chứa vật liệu khóa).
     */
    public static function checkBoot(string $appEnv, string $spec): ?string
    {
        try {
            self::fromKeySpec($spec);
            return null;
        } catch (TokenVaultException $e) {
            if ($appEnv === 'production') {
                throw $e;
            }
            return 'CINEMA_APP_KEYS missing or invalid (' . $e->safeReason() . '); token encryption unavailable';
        }
    }
}
