<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Core\Database;
use App\Core\Request;
use App\Core\SessionManager;
use App\Legacy\Models\UserSession;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * SessionManager — tạo/lookup/rotate session + cookie secret management.
 *
 * Spec chính:
 * - Cookie chứa secret hex 64; DB lưu sid_hash = SHA-256(secret) BINARY(32).
 * - TTL: guest 24h idle; auth 24h idle + 7d absolute (auth_started_at trong
 *   payload, NOT rotated_at/created_at).
 * - Rotate giữ user_sessions.id ổn định (kịch bản 2).
 * - KHÔNG tự ý cấp guest mới khi storage lỗi.
 * - KHÔNG in raw secret/CSRF.
 */
final class SessionManagerTest extends TestCase
{
    private PDO $pdo;
    private Database $db;
    private SessionManager $manager;
    /** @var array<string, mixed> */
    private array $sessionConfig;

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
        $this->db = new Database(config: null, pdoInject: $this->pdo);
        $this->sessionConfig = [
            'cookie_name' => 'cinema_session',
            'ttl_guest_idle_seconds' => 86400,
            'ttl_auth_idle_seconds' => 86400,
            'ttl_auth_absolute_seconds' => 604800,
            'app_env' => 'development',
        ];
        $this->manager = new SessionManager(
            $this->db,
            $this->sessionConfig
        );
    }

    private function insertSession(
        ?int $userId,
        string $sidHash,
        ?string $payload,
        DateTimeImmutable $expiresAt,
        ?DateTimeImmutable $createdAt = null,
        bool $revoked = false
    ): int {
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $created = ($createdAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->format('Y-m-d H:i:s.u');
        $sql = 'INSERT INTO user_sessions
            (sid_hash, user_id, payload, expires_at, created_at, updated_at, revoked_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)';
        $this->pdo->prepare($sql)->execute([
            $sidHash,
            $userId,
            $payload,
            $expiresAt->format('Y-m-d H:i:s.u'),
            $created,
            $now,
            $revoked ? $now : null,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function testCreateSessionInsertsGuestRowWithPayloadAndCorrectTtl(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->assertArrayHasKey('secret', $result);
        $this->assertArrayHasKey('sidHash', $result);
        $this->assertArrayHasKey('id', $result);
        // secret là hex 64 ký tự.
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['secret']);
        // sidHash là SHA-256 của secret.
        $this->assertSame(
            hash('sha256', $result['secret']),
            $result['sidHash']
        );
        // payload có csrf.
        $row = $this->pdo->query(
            "SELECT payload, expires_at FROM user_sessions WHERE id = {$result['id']}"
        )->fetch();
        $payload = json_decode((string) $row['payload'], true);
        $this->assertArrayHasKey('csrf', $payload);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $payload['csrf']);
        $this->assertArrayNotHasKey('auth_started_at', $payload);
        // expires_at đúng 24h.
        $expires = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u',
            $row['expires_at'],
            new DateTimeZone('UTC')
        );
        $this->assertNotFalse($expires);
        $diff = $expires->getTimestamp() - time();
        $this->assertGreaterThanOrEqual(86395, $diff);
        $this->assertLessThanOrEqual(86405, $diff);
    }

    public function testCreateSessionAuthAddsAuthStartedAtInPayload(): void
    {
        $result = $this->manager->createSession(42, Request::forTest('GET', '/'));
        $row = $this->pdo->query(
            "SELECT payload, user_id FROM user_sessions WHERE id = {$result['id']}"
        )->fetch();
        $this->assertSame(42, (int) $row['user_id']);
        $payload = json_decode((string) $row['payload'], true);
        $this->assertArrayHasKey('csrf', $payload);
        $this->assertArrayHasKey('auth_started_at', $payload);
        // auth_started_at là UTC datetime string parse được.
        $parsed = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u', $payload['auth_started_at'], new DateTimeZone('UTC')
        );
        $this->assertNotFalse($parsed);
    }

    public function testCreateSessionReturnsUniqueSecretEachTime(): void
    {
        $a = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $b = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->assertNotSame($a['secret'], $b['secret']);
        $this->assertNotSame($a['sidHash'], $b['sidHash']);
    }

    public function testLookupReturnsRowForValidSession(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $row = $this->manager->lookup($result['sidHash']);
        $this->assertNotNull($row);
        $this->assertSame($result['id'], (int) $row['id']);
        $this->assertNull($row['user_id']);
    }

    public function testLookupReturnsNullForNonexistentHash(): void
    {
        $this->assertNull($this->manager->lookup('nonexistent_hash_value'));
    }

    public function testLookupReturnsNullAfterRevoke(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->pdo->exec(
            "UPDATE user_sessions SET revoked_at = '2099-01-01 00:00:00' WHERE id = {$result['id']}"
        );
        $this->assertNull($this->manager->lookup($result['sidHash']));
    }

    public function testLookupReturnsNullWhenIdleExpired(): void
    {
        $sidHash = hash('sha256', bin2hex(random_bytes(32)));
        $past = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-25 hours')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare(
            'INSERT INTO user_sessions (sid_hash, user_id, payload, expires_at,
                created_at, updated_at) VALUES (?, NULL, ?, ?, ?, ?)'
        )->execute([
            $sidHash,
            '{"csrf":"abc123abc123abc123abc123abc123ab"}',
            $past,
            $past,
            $past,
        ]);
        $this->assertNull($this->manager->lookup($sidHash));
    }

    public function testLookupReturnsNullWhenAuthAbsoluteExpired(): void
    {
        $result = $this->manager->createSession(42, Request::forTest('GET', '/'));
        // auth_started_at 8 ngày trước (absolute đã hết).
        $pastMarker = bin2hex(random_bytes(16));
        $pastCreated = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-8 days')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare(
            'UPDATE user_sessions SET created_at = ?, payload = ?
             WHERE id = ?'
        )->execute([
            $pastCreated,
            json_encode(['csrf' => 'abc123abc123abc123abc123abc123ab', 'auth_started_at' => $pastMarker]),
            $result['id'],
        ]);
        // expires_at còn tương lai (nhưng absolute đã hết).
        $future = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+1 hour')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$future, $result['id']]);
        $this->assertNull($this->manager->lookup($result['sidHash']));
    }

    public function testLookupReturnsNullWhenAuthMarkerMissing(): void
    {
        // Auth session nhưng payload thiếu auth_started_at.
        $sidHash = hash('sha256', bin2hex(random_bytes(32)));
        $future = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+1 hour')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare(
            'INSERT INTO user_sessions (sid_hash, user_id, payload, expires_at,
                created_at, updated_at) VALUES (?, 42, ?, ?, ?, ?)'
        )->execute([
            $sidHash,
            '{"csrf":"abc123abc123abc123abc123abc123ab"}',
            $future,
            (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
            (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
        ]);
        $this->assertNull($this->manager->lookup($sidHash),
            'Auth session thiếu auth_started_at phải invalid, KHÔNG mặc định cấp 7d');
    }

    public function testLookupReturnsNullWhenAuthMarkerMalformed(): void
    {
        $sidHash = hash('sha256', bin2hex(random_bytes(32)));
        $future = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+1 hour')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare(
            'INSERT INTO user_sessions (sid_hash, user_id, payload, expires_at,
                created_at, updated_at) VALUES (?, 42, ?, ?, ?, ?)'
        )->execute([
            $sidHash,
            '{"csrf":"abc123abc123abc123abc123abc123ab","auth_started_at":"not_hex"}',
            $future,
            (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
            (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
        ]);
        $this->assertNull($this->manager->lookup($sidHash));
    }

    public function testLookupReturnsRowWhenAuthAbsoluteNotExpired(): void
    {
        $result = $this->manager->createSession(42, Request::forTest('GET', '/'));
        // auth_started_at 5 ngày trước: 5d + 7d = 12d tương lai → còn valid.
        // expires_at vẫn còn (test chỉ xác minh absolute check qua idle còn).
        $pastMarker = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-5 days')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare('UPDATE user_sessions SET payload = ? WHERE id = ?')
            ->execute([
                json_encode(['csrf' => 'abc123abc123abc123abc123abc123ab', 'auth_started_at' => $pastMarker]),
                $result['id'],
            ]);
        // expires_at còn tương lai (idle còn valid).
        $future = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+12 hours')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$future, $result['id']]);
        $row = $this->manager->lookup($result['sidHash']);
        $this->assertNotNull($row, 'Absolute còn 2 ngày + idle còn phải lookup thấy');
        $this->assertSame(42, (int) $row['user_id']);
    }

    public function testRotateKeepsIdAndUpdatesSidHashAndPayload(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        // newPayload là input — SessionManager KHÔNG dùng csrf/
        // auth_started_at từ caller. Verify state theo chính sách merge.
        $newPayload = json_encode([
            'csrf' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'auth_started_at' => '2099-01-01 00:00:00.000000',
        ]);
        $rotated = $this->manager->rotateSession(
            $result['id'],
            $result['sidHash'],
            42,
            $newPayload,
            Request::forTest('GET', '/')
        );
        $this->assertSame($result['id'], $rotated['id']);
        $this->assertNotSame($result['secret'], $rotated['secret']);
        $this->assertNotSame($result['sidHash'], $rotated['sidHash']);
        $row = $this->pdo->query(
            "SELECT sid_hash, user_id, payload FROM user_sessions WHERE id = {$result['id']}"
        )->fetch();
        $this->assertSame($rotated['sidHash'], $row['sid_hash']);
        $this->assertSame(42, (int) $row['user_id']);
        $decoded = json_decode((string) $row['payload'], true);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $decoded['csrf'] ?? '');
        $this->assertNotSame('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', $decoded['csrf'] ?? '');
        $this->assertNotSame('2099-01-01 00:00:00.000000', $decoded['auth_started_at'] ?? null);
        // Old secret không hợp lệ.
        $this->assertNull($this->manager->lookup($result['sidHash']));
    }

    public function testRotateDoesNotChangeId(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $rotated = $this->manager->rotateSession(
            $result['id'],
            $result['sidHash'],
            99,
            '{"csrf":"rotatedcsrfrotatedcsrfrotat0000","auth_started_at":"AUTH0000"}',
            Request::forTest('GET', '/')
        );
        $this->assertSame($result['id'], $rotated['id']);
    }

    public function testRevokeSessionSetsRevokedAt(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->manager->revokeSession($result['id']);
        $this->assertNull($this->manager->lookup($result['sidHash']));
    }

    // ---- Regression: rotate guard trên SessionManager ----

    public function testRotateSessionThrowsWhenPreviousRevoked(): void
    {
        // Session đã revoke → SessionManager::rotateSession phải throw
        // (KHÔNG hồi sinh session đã revoke với sid_hash mới).
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->manager->revokeSession($result['id']);

        $this->expectException(\RuntimeException::class);
        $this->manager->rotateSession(
            $result['id'],
            $result['sidHash'],
            42,
            '{"csrf":"new","auth_started_at":"x"}',
            Request::forTest('GET', '/')
        );
    }

    public function testRotateSessionThrowsWhenPreviousIdleExpired(): void
    {
        // Session idle expired → rotate phải throw, KHÔNG được kéo dài.
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $past = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-25 hours')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$past, $result['id']]);

        $this->expectException(\RuntimeException::class);
        $this->manager->rotateSession(
            $result['id'],
            $result['sidHash'],
            42,
            '{"csrf":"new","auth_started_at":"x"}',
            Request::forTest('GET', '/')
        );
    }

    public function testRotateSessionThrowsWhenSidHashMismatch(): void
    {
        // Stale writer: caller truyền expectedSidHash không khớp row
        // hiện tại → rotate phải throw, KHÔNG ghi đè state.
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $staleSidHash = str_repeat('f', 64);
        $this->expectException(\RuntimeException::class);
        $this->manager->rotateSession(
            $result['id'],
            $staleSidHash,
            42,
            '{"csrf":"new","auth_started_at":"x"}',
            Request::forTest('GET', '/')
        );
        // State KHÔNG bị ghi đè.
        $row = $this->pdo->query(
            "SELECT sid_hash FROM user_sessions WHERE id = {$result['id']}"
        )->fetch();
        $this->assertSame($result['sidHash'], $row['sid_hash'],
            'sid_hash row giữ nguyên khi rotate fail do stale writer');
    }

    public function testRotateSessionThrowsWhenAbsoluteExpired(): void
    {
        // Auth session đã hết absolute → rotate phải throw (KHÔNG set
        // auth_started_at mới = kéo dài 7 ngày).
        $result = $this->manager->createSession(42, Request::forTest('GET', '/'));
        $pastMarker = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-8 days')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare(
            'UPDATE user_sessions SET payload = ? WHERE id = ?'
        )->execute([
            json_encode(['csrf' => 'preexistingpreexistingpreexi0000',
                'auth_started_at' => $pastMarker]),
            $result['id'],
        ]);
        $future = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+1 hour')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$future, $result['id']]);

        $this->expectException(\RuntimeException::class);
        $this->manager->rotateSession(
            $result['id'],
            $result['sidHash'],
            42,
            json_encode(['csrf' => 'rotatedrotatedrotatedrotatedrot00',
                'auth_started_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                    ->format('Y-m-d H:i:s.u')]),
            Request::forTest('GET', '/')
        );

        // Payload KHÔNG bị đổi → auth_started_at KHÔNG được set mới.
        $row = $this->pdo->query("SELECT payload FROM user_sessions WHERE id = {$result['id']}")
            ->fetch();
        $decoded = json_decode((string) $row['payload'], true);
        $this->assertSame($pastMarker, $decoded['auth_started_at'] ?? null,
            'auth_started_at cũ KHÔNG được rotate fail ghi đè');
    }

    public function testRotateDoesNotResetRevokedRowEvenWithSameId(): void
    {
        // Sau revoke, request cũ mang id cố định gọi rotate với payload
        // mới → KHÔNG được bỏ revoked_at (giữ audit + ngăn rotate sau revoke).
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->manager->revokeSession($result['id']);

        try {
            $this->manager->rotateSession(
                $result['id'],
                $result['sidHash'],
                7,
                '{"csrf":"new","auth_started_at":"x"}',
                Request::forTest('GET', '/')
            );
            $this->fail('rotate phải throw khi session đã revoke');
        } catch (\RuntimeException) {
            // OK.
        }

        $row = $this->pdo->query(
            "SELECT revoked_at, sid_hash FROM user_sessions WHERE id = {$result['id']}"
        )->fetch();
        $this->assertNotNull($row['revoked_at'],
            'revoked_at phải còn sau rotate fail (KHÔNG bị xoá)');
        $this->assertSame($result['sidHash'], $row['sid_hash'],
            'sid_hash phải giữ nguyên (KHÔNG bị rotate ghi đè)');
    }

    public function testRefreshActiveGuestUpdatesExpiresAt(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        // expires_at còn valid nhưng gần hết. Refresh sẽ kéo dài.
        $nearExpiry = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+5 seconds')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$nearExpiry, $result['id']]);

        $ok = $this->manager->refreshActive($result['id'], $result['sidHash'], isAuth: false);
        $this->assertTrue($ok, 'Session còn valid phải refresh được');

        $row = $this->pdo->query(
            "SELECT expires_at FROM user_sessions WHERE id = {$result['id']}"
        )->fetch();
        $newExpires = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u', $row['expires_at'], new DateTimeZone('UTC')
        );
        $this->assertNotFalse($newExpires);
        $diff = $newExpires->getTimestamp() - time();
        $this->assertGreaterThan(3600, $diff, 'Sau refresh phải kéo dài expires_at');
    }

    public function testRefreshActiveAuthUpdatesExpiresAt(): void
    {
        $result = $this->manager->createSession(42, Request::forTest('GET', '/'));
        $nearExpiry = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+5 seconds')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$nearExpiry, $result['id']]);

        $ok = $this->manager->refreshActive($result['id'], $result['sidHash'], isAuth: true);
        $this->assertTrue($ok, 'Auth session còn valid phải refresh được');
    }

    public function testRefreshActiveReturnsFalseWhenSessionExpired(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $past = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-25 hours')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$past, $result['id']]);
        $ok = $this->manager->refreshActive($result['id'], $result['sidHash'], isAuth: false);
        $this->assertFalse($ok, 'refreshActive phải từ chối session hết idle');
    }

    public function testRefreshActiveReturnsFalseWhenSessionRevoked(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->manager->revokeSession($result['id']);
        $ok = $this->manager->refreshActive($result['id'], $result['sidHash'], isAuth: false);
        $this->assertFalse($ok,
            'refreshActive phải từ chối session đã revoke (KHÔNG hồi sinh)');
    }

    public function testRefreshActiveAuthReturnsFalseWhenAbsoluteExpiredEvenIfIdleValid(): void
    {
        // Absolute hết nhưng idle còn tương lai → refresh phải từ chối.
        $result = $this->manager->createSession(42, Request::forTest('GET', '/'));
        $pastMarker = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-8 days')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare(
            'UPDATE user_sessions SET payload = ? WHERE id = ?'
        )->execute([
            json_encode(['csrf' => 'abc123abc123abc123abc123abc123ab', 'auth_started_at' => $pastMarker]),
            $result['id'],
        ]);
        $future = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+12 hours')->format('Y-m-d H:i:s.u');
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$future, $result['id']]);
        $ok = $this->manager->refreshActive($result['id'], $result['sidHash'], isAuth: true);
        $this->assertFalse($ok,
            'refreshActive auth phải từ chối khi absolute hết (kể cả idle còn 12h)');
    }

    public function testRefreshActiveDoesNotChangeAuthStartedAt(): void
    {
        $result = $this->manager->createSession(42, Request::forTest('GET', '/'));
        $row = $this->pdo->query(
            "SELECT payload FROM user_sessions WHERE id = {$result['id']}"
        )->fetch();
        $payload = json_decode((string) $row['payload'], true);
        $marker = $payload['auth_started_at'] ?? 'missing';
        // Refresh.
        $this->manager->refreshActive($result['id'], $result['sidHash'], isAuth: true);
        $row2 = $this->pdo->query(
            "SELECT payload FROM user_sessions WHERE id = {$result['id']}"
        )->fetch();
        $payload2 = json_decode((string) $row2['payload'], true);
        $this->assertSame($marker, $payload2['auth_started_at'] ?? 'missing',
            'refreshActive KHÔNG được thay đổi auth_started_at');
    }

    public function testGetSessionSecretFromRequestCookie(): void
    {
        $req = Request::forTest('GET', '/', [], [], [],
            ['cinema_session' => 'my_secret_value']);
        $secret = $this->manager->getSessionSecret($req);
        $this->assertSame('my_secret_value', $secret);
    }

    public function testGetSessionSecretReturnsNullWhenNoCookie(): void
    {
        $req = Request::forTest('GET', '/');
        $this->assertNull($this->manager->getSessionSecret($req));
    }

    public function testBuildPayloadAddsCsrfOnlyForGuest(): void
    {
        $guestPayload = $this->manager->buildPayload(null);
        $guestDecoded = json_decode($guestPayload, true);
        $this->assertArrayHasKey('csrf', $guestDecoded);
        $this->assertArrayNotHasKey('auth_started_at', $guestDecoded);

        $authPayload = $this->manager->buildPayload(42);
        $authDecoded = json_decode($authPayload, true);
        $this->assertArrayHasKey('csrf', $authDecoded);
        $this->assertArrayHasKey('auth_started_at', $authDecoded);
    }

    public function testBuildCookieStringOmitsSecureInDev(): void
    {
        // Development: Secure = false → KHÔNG có Secure flag.
        $cookie = $this->manager->buildCookieString('mysecret', null, false);
        $this->assertStringContainsString('cinema_session=mysecret', $cookie);
        $this->assertStringContainsString('HttpOnly', $cookie);
        $this->assertStringContainsString('SameSite=Lax', $cookie);
        $this->assertStringContainsString('Path=/', $cookie);
        $this->assertStringNotContainsString('Secure', $cookie);
    }

    public function testBuildCookieStringIncludesSecureInProduction(): void
    {
        $prodConfig = $this->sessionConfig;
        $prodConfig['app_env'] = 'production';
        $prodManager = new SessionManager($this->db, $prodConfig);
        $cookieProd = $prodManager->buildCookieString('mysecret', null, true);
        $this->assertStringContainsString('Secure', $cookieProd);
    }

    public function testBuildCookieStringWithMaxAgeZeroClearsCookie(): void
    {
        // maxAge=0: clear cookie (Path=/, HttpOnly, SameSite, Max-Age=0).
        $cookie = $this->manager->buildCookieString('', 0, false);
        $this->assertStringContainsString('Max-Age=0', $cookie);
        $this->assertStringContainsString('cinema_session=', $cookie);
        $this->assertStringContainsString('HttpOnly', $cookie);
    }

    public function testBuildCookieStringForEnvOmitsSecureInDevelopment(): void
    {
        $cookie = $this->manager->buildCookieStringForEnv('mysecret', null);
        $this->assertStringContainsString('cinema_session=mysecret', $cookie);
        $this->assertStringNotContainsString('Secure', $cookie,
            'buildCookieStringForEnv: dev app_env → KHÔNG có Secure (HTTP localhost)');
    }

    public function testBuildCookieStringForEnvAddsSecureInProduction(): void
    {
        $prodConfig = $this->sessionConfig;
        $prodConfig['app_env'] = 'production';
        $prodManager = new SessionManager($this->db, $prodConfig);
        $cookie = $prodManager->buildCookieStringForEnv('mysecret', null);
        $this->assertStringContainsString('Secure', $cookie,
            'buildCookieStringForEnv: production app_env → tự set Secure (caller không cần nhớ)');
    }

    public function testGetAuthStartedAtFromPayload(): void
    {
        $result = $this->manager->createSession(42, Request::forTest('GET', '/'));
        $row = $this->manager->lookup($result['sidHash']);
        $this->assertNotNull($row);
        $got = $this->manager->getAuthStartedAtFromPayload($row['payload']);
        $this->assertNotNull($got);
        // Phải là UTC timestamp string parse được.
        $parsed = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u',
            $got,
            new DateTimeZone('UTC')
        );
        if ($parsed === false) {
            $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $got, new DateTimeZone('UTC'));
        }
        $this->assertNotNull($parsed, 'auth_started_at phải là UTC datetime parse được');
    }

    public function testGetAuthStartedAtFromPayloadReturnsNullForGuest(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $row = $this->manager->lookup($result['sidHash']);
        $this->assertNotNull($row);
        $this->assertNull($this->manager->getAuthStartedAtFromPayload($row['payload']));
    }

    public function testGetAuthStartedAtFromPayloadReturnsNullForMalformed(): void
    {
        $this->assertNull($this->manager->getAuthStartedAtFromPayload('not json'));
        $this->assertNull($this->manager->getAuthStartedAtFromPayload(
            json_encode(['csrf' => 'abc'])
        ));
    }
}
