<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services\Crypto;

use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * TokenVault (F1c, TASKS 13.3): mã hóa libsodium nhiều khóa có key_id, token 256 bit,
 * boot check fail-closed ở production. Lý do lỗi phải theo template cố định, không
 * bao giờ chứa vật liệu khóa (plan 2026-11-05-f1c-log-hygiene.md D1/D4).
 */
final class TokenVaultTest extends TestCase
{
    // Khóa base64 cố định cho data provider (static): 32 byte 0x01..0x20, 32 byte 0x21..0x40, 16 byte 0x41..0x50.
    private const K = 'AQIDBAUGBwgJCgsMDQ4PEBESExQVFhcYGRobHB0eHyA=';
    private const K2 = 'ISIjJCUmJygpKissLS4vMDEyMzQ1Njc4OTo7PD0+P0A=';
    private const B16 = 'QUJDREVGR0hJSktMTU5PUA==';

    private static function key(): string
    {
        return base64_encode(random_bytes(32));
    }

    public function testRoundTripWithActiveKey(): void
    {
        $vault = TokenVault::fromKeySpec('k1:' . self::key());

        $box = $vault->encrypt('xin chào');

        $this->assertSame('k1', $box['keyId']);
        $this->assertSame('xin chào', $vault->decrypt($box['ciphertext'], 'k1'));
    }

    public function testFirstKeyIsActive(): void
    {
        $vault = TokenVault::fromKeySpec('k2:' . self::key() . ',k1:' . self::key());

        $this->assertSame('k2', $vault->activeKeyId());
        $this->assertSame('k2', $vault->encrypt('x')['keyId']);
    }

    public function testRotationDecryptsWithOlderKey(): void
    {
        $old = self::key();
        $box = TokenVault::fromKeySpec('k1:' . $old)->encrypt('vé cũ');

        $rotated = TokenVault::fromKeySpec('k2:' . self::key() . ',k1:' . $old);

        $this->assertSame('k2', $rotated->activeKeyId());
        $this->assertSame('vé cũ', $rotated->decrypt($box['ciphertext'], 'k1'));
    }

    public function testCiphertextDiffersEachTime(): void
    {
        $vault = TokenVault::fromKeySpec('k1:' . self::key());

        $this->assertNotSame(
            $vault->encrypt('cùng nội dung')['ciphertext'],
            $vault->encrypt('cùng nội dung')['ciphertext']
        );
    }

    public function testTamperedCiphertextThrows(): void
    {
        $vault = TokenVault::fromKeySpec('k1:' . self::key());
        $ciphertext = $vault->encrypt('payload')['ciphertext'];
        $last = strlen($ciphertext) - 1;
        $ciphertext[$last] = chr(ord($ciphertext[$last]) ^ 0x01);

        $this->assertDecryptFails($vault, $ciphertext, 'k1');
    }

    public function testUnknownKeyIdThrows(): void
    {
        $vault = TokenVault::fromKeySpec('k1:' . self::key());

        $this->assertDecryptFails($vault, $vault->encrypt('payload')['ciphertext'], 'nope');
    }

    public function testShortCiphertextThrows(): void
    {
        $vault = TokenVault::fromKeySpec('k1:' . self::key());

        $this->assertDecryptFails($vault, str_repeat("\0", 39), 'k1');
    }

    public function testNewTokenRawIs256BitBase64Url(): void
    {
        $raw = TokenVault::fromKeySpec('k1:' . self::key())->newToken()['raw'];

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $raw);
        $decoded = base64_decode(strtr($raw, '-_', '+/') . '=', true);
        $this->assertIsString($decoded);
        $this->assertSame(32, strlen($decoded));
    }

    public function testNewTokenHashIsSha256OfRaw(): void
    {
        $token = TokenVault::fromKeySpec('k1:' . self::key())->newToken();

        $this->assertSame(32, strlen($token['hash']));
        $this->assertSame(hash('sha256', $token['raw'], true), $token['hash']);
        $this->assertSame(TokenVault::hashToken($token['raw']), $token['hash']);
        $this->assertStringNotContainsString($token['raw'], $token['hash']);
    }

    public function testNewTokenIsUniquePerCall(): void
    {
        $vault = TokenVault::fromKeySpec('k1:' . self::key());

        $this->assertNotSame($vault->newToken()['raw'], $vault->newToken()['raw']);
    }

    #[DataProvider('invalidKeySpecs')]
    public function testInvalidKeySpecsThrowWithoutKeyMaterial(
        string $spec,
        ?string $secretFragment,
        string $expectedReason
    ): void {
        try {
            TokenVault::fromKeySpec($spec);
            $this->fail('fromKeySpec phải ném TokenVaultException');
        } catch (TokenVaultException $e) {
            $this->assertSame($expectedReason, $e->safeReason());
            $this->assertSame($expectedReason, $e->getMessage());
            if ($secretFragment !== null && $secretFragment !== '') {
                $this->assertStringNotContainsString($secretFragment, $e->safeReason());
            }
        }
    }

    /**
     * @return array<string, array{string, ?string, string}>
     */
    public static function invalidKeySpecs(): array
    {
        return [
            'empty'            => ['', null, 'CINEMA_APP_KEYS is empty'],
            'blank'            => ['   ', null, 'CINEMA_APP_KEYS is empty'],
            'missing colon'    => ['k1', null, 'CINEMA_APP_KEYS entry #1: malformed'],
            'short key'        => ['k1:' . self::B16, self::B16, 'CINEMA_APP_KEYS entry #1: wrong key length'],
            'not base64'       => ['k1:%%%notbase64', '%%%notbase64', 'CINEMA_APP_KEYS entry #1: invalid base64'],
            'bad kid chars'    => ['bad kid!:' . self::K, self::K, 'CINEMA_APP_KEYS entry #1: invalid key id'],
            'kid too long'     => [str_repeat('a', 33) . ':' . self::K, self::K, 'CINEMA_APP_KEYS entry #1: invalid key id'],
            'duplicate kid'    => ['k1:' . self::K . ',k1:' . self::K2, self::K2, 'CINEMA_APP_KEYS entry #2: duplicate key id'],
        ];
    }

    public function testCheckBootReturnsNullWhenValid(): void
    {
        $this->assertNull(TokenVault::checkBoot('production', 'k1:' . self::key()));
    }

    public function testCheckBootProductionThrowsWhenMissing(): void
    {
        try {
            TokenVault::checkBoot('production', '');
            $this->fail('checkBoot production phải ném TokenVaultException');
        } catch (TokenVaultException $e) {
            $this->assertSame('CINEMA_APP_KEYS is empty', $e->safeReason());
        }
    }

    public function testCheckBootNonProductionReturnsWarning(): void
    {
        foreach (['development', 'test'] as $env) {
            $warning = TokenVault::checkBoot($env, 'k1:' . self::B16);

            $this->assertSame(
                'CINEMA_APP_KEYS missing or invalid (CINEMA_APP_KEYS entry #1: wrong key length); token encryption unavailable',
                $warning,
                "env={$env}"
            );
            $this->assertStringNotContainsString(self::B16, (string) $warning);
        }
    }

    private function assertDecryptFails(TokenVault $vault, string $ciphertext, string $keyId): void
    {
        try {
            $vault->decrypt($ciphertext, $keyId);
            $this->fail('decrypt phải ném TokenVaultException');
        } catch (TokenVaultException $e) {
            $this->assertSame('token decryption failed', $e->safeReason());
        }
    }
}
