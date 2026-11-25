<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use App\Core\Database;
use App\Legacy\Models\UserSession;
use App\Services\CsrfService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * CsrfService — chạy trên cinema_booking_test (MySQL BLOB).
 */
final class CsrfServiceIntegrationTest extends TestCase
{
    use AuthFixtureTrait;

    private Database $db;
    private CsrfService $service;
    private UserSession $userSession;
    private int $testUserId;

    protected function setUp(): void
    {
        $this->initAuthPdo();
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        $pdo = new \PDO(
            $dsn,
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        $this->db = new Database(config: null, pdoInject: $pdo);
        $this->userSession = new UserSession($this->db);
        $this->service = new CsrfService($this->userSession, [
            'field_name' => '_csrf_token',
            'header_name' => 'X-CSRF-Token',
            'payload_key' => 'csrf',
        ]);
        // Tạo user test tạm.
        $email = 'w5test-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->authPdo()->prepare(
            'INSERT INTO users (email, password_hash, full_name) VALUES (?, ?, ?)'
        )->execute([$email, 'x', 'W5 Csrf Test']);
        $this->testUserId = (int) $this->authPdo()->lastInsertId();
        $this->trackUserId($this->testUserId);
    }

    protected function tearDown(): void
    {
        $this->cleanupTracked();
    }

    private function seedSession(?int $userId, ?string $payload): int
    {
        $id = $this->userSession->create(
            $userId,
            hash('sha256', bin2hex(random_bytes(32))),
            $payload,
            new DateTimeImmutable('2099-01-01 00:00:00')
        );
        $this->trackSessionId($id);
        return $id;
    }

    public function testGetOrCreateGeneratesAndPersistsCsrfInBlob(): void
    {
        $sid = $this->seedSession(null, null);
        $token = $this->service->getOrCreateToken($sid);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);
        // Đọc raw từ MySQL BLOB.
        $stmt = $this->authPdo()->prepare('SELECT payload FROM user_sessions WHERE id = ?');
        $stmt->execute([$sid]);
        $raw = $stmt->fetchColumn();
        $payload = json_decode((string) $raw, true);
        $this->assertSame($token, $payload['csrf']);
    }

    public function testRotateTokenKeepsAuthStartedAtInBlob(): void
    {
        // Auth session có cả csrf + auth_started_at.
        $existingPayload = json_encode([
            'csrf' => '0123456789abcdef0123456789abcdef',
            'auth_started_at' => '2026-01-01 12:00:00.000000',
        ]);
        $sid = $this->seedSession($this->testUserId, $existingPayload);
        $newToken = $this->service->rotateToken($sid);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $newToken);

        // Đọc raw từ MySQL.
        $stmt = $this->authPdo()->prepare('SELECT payload FROM user_sessions WHERE id = ?');
        $stmt->execute([$sid]);
        $raw = $stmt->fetchColumn();
        $payload = json_decode((string) $raw, true);
        $this->assertSame($newToken, $payload['csrf']);
        $this->assertSame('2026-01-01 12:00:00.000000', $payload['auth_started_at'],
            'rotateToken KHÔNG được xoá auth_started_at (BLOB level)');
    }

    public function testGetOrCreateTokenKeepsCustomPayloadKey(): void
    {
        // CSRF key đặt trong payload — key khác phải được giữ nguyên.
        $existingPayload = json_encode([
            'csrf' => '0123456789abcdef0123456789abcdef',
            'auth_started_at' => '2026-01-01 12:00:00.000000',
            'cart_id' => 'cart-99',
        ]);
        $sid = $this->seedSession($this->testUserId, $existingPayload);
        $token = $this->service->getOrCreateToken($sid);
        // Đã có csrf hợp lệ → KHÔNG đổi payload.
        $this->assertSame('0123456789abcdef0123456789abcdef', $token);
        $stmt = $this->authPdo()->prepare('SELECT payload FROM user_sessions WHERE id = ?');
        $stmt->execute([$sid]);
        $payload = json_decode((string) $stmt->fetchColumn(), true);
        $this->assertSame('cart-99', $payload['cart_id'] ?? null,
            'Các key tùy ý trong payload KHÔNG được xoá khi getOrCreate gặp token hợp lệ');
        $this->assertSame('2026-01-01 12:00:00.000000', $payload['auth_started_at']);
    }
}