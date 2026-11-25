<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services;

use App\Core\Database;
use App\Legacy\Models\UserSession;
use App\Services\CsrfService;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * CsrfService — quản lý CSRF token lưu trong user_sessions.payload.
 *
 * Mỗi session có 1 token ổn định, so sánh timing-safe.
 * Khi sửa payload phải giữ các trường khác (auth_started_at) — nếu không
 * có `auth_started_at` thì ghi thêm, không xoá.
 */
final class CsrfServiceTest extends TestCase
{
    private PDO $pdo;
    private UserSession $userSession;
    private CsrfService $service;
    /** @var array<string, mixed> */
    private array $config;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec(
            'CREATE TABLE user_sessions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                sid_hash VARCHAR(64) NOT NULL UNIQUE,
                user_id INTEGER NULL,
                payload BLOB NULL,
                expires_at TEXT NOT NULL,
                revoked_at TEXT NULL,
                rotated_at TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )'
        );
        $db = new Database(config: null, pdoInject: $this->pdo);
        $this->userSession = new UserSession($db);
        $this->config = [
            'field_name' => '_csrf_token',
            'header_name' => 'X-CSRF-Token',
            'payload_key' => 'csrf',
        ];
        $this->service = new CsrfService($this->userSession, $this->config);
    }

    private function seedSession(?int $userId, ?string $payload): int
    {
        return $this->userSession->create(
            $userId,
            str_repeat((string) random_int(0, 15), 32),  // 64 hex chars
            $payload,
            new DateTimeImmutable('2099-01-01 00:00:00')
        );
    }

    public function testGetOrCreateGeneratesNewTokenWhenPayloadIsNull(): void
    {
        $sid = $this->seedSession(null, null);
        $token = $this->service->getOrCreateToken($sid);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);
        $stored = $this->userSession->getPayload($sid);
        $this->assertNotNull($stored);
        $decoded = json_decode($stored, true);
        $this->assertSame($token, $decoded['csrf']);
    }

    public function testGetOrCreateReturnsExistingTokenIfValid(): void
    {
        $sid = $this->seedSession(null, '{"csrf":"abc123abc123abc123abc123abc123ab"}');
        $token = $this->service->getOrCreateToken($sid);
        $this->assertSame('abc123abc123abc123abc123abc123ab', $token);
    }

    public function testGetOrCreateRegeneratesOnInvalidJson(): void
    {
        $sid = $this->seedSession(null, 'not json at all');
        $token = $this->service->getOrCreateToken($sid);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);
    }

    public function testGetOrCreateRegeneratesWhenCsrfKeyMissing(): void
    {
        $sid = $this->seedSession(null, '{"foo":"bar"}');
        $token = $this->service->getOrCreateToken($sid);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);
    }

    public function testGetOrCreatePreservesAuthStartedAtWhenWritingCsrf(): void
    {
        // Auth session có cả csrf + auth_started_at. Token hợp lệ 32 hex.
        $sid = $this->seedSession(
            42,
            '{"csrf":"0123456789abcdef0123456789abcdef","auth_started_at":"AAAABBBB"}'
        );
        $token = $this->service->getOrCreateToken($sid);
        $this->assertSame('0123456789abcdef0123456789abcdef', $token);

        // Rotate CSRF: phải giữ auth_started_at, KHÔNG xoá.
        $newToken = $this->service->rotateToken($sid);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $newToken);
        $stored = $this->userSession->getPayload($sid);
        $decoded = json_decode((string) $stored, true);
        $this->assertSame($newToken, $decoded['csrf']);
        $this->assertSame('AAAABBBB', $decoded['auth_started_at'],
            'rotateToken KHÔNG được xoá auth_started_at');
    }

    public function testValidateTokenAcceptsCorrectToken(): void
    {
        $sid = $this->seedSession(null, null);
        $token = $this->service->getOrCreateToken($sid);
        $this->assertTrue($this->service->validateToken($sid, $token));
    }

    public function testValidateTokenRejectsWrongToken(): void
    {
        $sid = $this->seedSession(null, null);
        $this->service->getOrCreateToken($sid);
        $this->assertFalse($this->service->validateToken(
            $sid,
            '00000000000000000000000000000000'
        ));
    }

    public function testValidateTokenRejectsNull(): void
    {
        $sid = $this->seedSession(null, null);
        $this->service->getOrCreateToken($sid);
        $this->assertFalse($this->service->validateToken($sid, null));
    }

    public function testValidateTokenDoesNotConsume(): void
    {
        $sid = $this->seedSession(null, null);
        $token = $this->service->getOrCreateToken($sid);
        $this->assertTrue($this->service->validateToken($sid, $token));
        $this->assertTrue($this->service->validateToken($sid, $token),
            'Token KHÔNG bị consume — cho phép back+submit form cũ');
    }

    public function testRotateTokenGeneratesAndPersists(): void
    {
        $sid = $this->seedSession(null, '{"csrf":"0123456789abcdef0123456789abcdef"}');
        $newToken = $this->service->rotateToken($sid);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $newToken);
        $this->assertNotSame('0123456789abcdef0123456789abcdef', $newToken);

        $stored = $this->userSession->getPayload($sid);
        $decoded = json_decode((string) $stored, true);
        $this->assertSame($newToken, $decoded['csrf']);
    }
}
