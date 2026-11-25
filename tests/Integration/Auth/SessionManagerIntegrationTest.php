<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use App\Core\Database;
use App\Core\Request;
use App\Core\SessionManager;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * SessionManager — chạy trên cinema_booking_test (MySQL) để xác minh:
 * - sid_hash BINARY(32) (không lưu raw secret).
 * - TTL absolute dựa trên auth_started_at trong payload.
 * - Rotate giữ id ổn định.
 * - Refresh KHÔNG đổi auth_started_at.
 * - Cookie string đúng format.
 *
 * KHÔNG sửa Wave1SeedTest.
 */
final class SessionManagerIntegrationTest extends TestCase
{
    use AuthFixtureTrait;

    private Database $db;
    private SessionManager $manager;
    /** @var array<string, mixed> */
    private array $config;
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
        $this->config = [
            'cookie_name' => 'cinema_session',
            'ttl_guest_idle_seconds' => 86400,
            'ttl_auth_idle_seconds' => 86400,
            'ttl_auth_absolute_seconds' => 604800,
            'app_env' => 'development',
        ];
        $this->manager = new SessionManager($this->db, $this->config);
        // Tạo user test tạm để FK không fail.
        $email = 'w5test-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->authPdo()->prepare(
            'INSERT INTO users (email, password_hash, full_name) VALUES (?, ?, ?)'
        )->execute([$email, 'x', 'W5 Test User']);
        $this->testUserId = (int) $this->authPdo()->lastInsertId();
        $this->trackUserId($this->testUserId);
    }

    protected function tearDown(): void
    {
        // Cleanup chính xác theo id track được (FK: session trước, user sau).
        $this->cleanupTracked();
    }

    public function testCreateSessionWrites32ByteBinarySidHash(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $row = $this->fetchSessionRaw($result['sidHash']);
        $this->assertNotNull($row);
        // BINARY(32) = 32 bytes raw.
        $stmt = $this->authPdo()->prepare(
            'SELECT LENGTH(sid_hash) AS len, HEX(sid_hash) AS h FROM user_sessions WHERE id = ?'
        );
        $stmt->execute([$row['id']]);
        $raw = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(32, (int) $raw['len'],
            'sid_hash phải lưu BINARY(32) = 32 bytes (KHÔNG lưu hex 64 char)');
        $this->assertSame(64, strlen((string) $raw['h']));
    }

    public function testSidHashMatchesSha256OfSecret(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $stmt = $this->authPdo()->prepare('SELECT HEX(sid_hash) AS h FROM user_sessions WHERE id = ?');
        $stmt->execute([$result['id']]);
        $raw = $stmt->fetch(\PDO::FETCH_ASSOC);
        // MySQL HEX() trả uppercase; PHP hash() trả lowercase. So sánh không phân biệt hoa/thường.
        $this->assertSame(0, strcasecmp(hash('sha256', $result['secret']), (string) $raw['h']));
    }

    public function testCreateSessionAuthWritesAuthStartedAtInPayload(): void
    {
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $row = $this->fetchSessionRaw($result['sidHash']);
        $this->assertNotNull($row);
        $payload = json_decode((string) $row['payload'], true);
        $this->assertArrayHasKey('auth_started_at', $payload);
        // Datetime parse được.
        $parsed = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u', $payload['auth_started_at'], new \DateTimeZone('UTC')
        );
        $this->assertNotFalse($parsed);
    }

    public function testCreateSessionGuestOmitsAuthStartedAt(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $row = $this->fetchSessionRaw($result['sidHash']);
        $payload = json_decode((string) $row['payload'], true);
        $this->assertArrayNotHasKey('auth_started_at', $payload);
    }

    public function testLookupInvalidatesAuthSessionWhenAbsoluteExpired(): void
    {
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        // Sửa auth_started_at về 8 ngày trước — JSON_OBJECT dùng cho MySQL.
        $pastMarker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-8 days')->format('Y-m-d H:i:s.u');
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET payload = ? WHERE id = ?'
        )->execute([
            json_encode(['csrf' => 'deadbeefdeadbeefdeadbeefdeadbeef', 'auth_started_at' => $pastMarker]),
            $result['id'],
        ]);
        $this->assertNull($this->manager->lookup($result['sidHash']));
    }

    public function testRotateKeepsIdAndPersistsAuthPayload(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        // newPayload chỉ là input — SessionManager KHÔNG dùng csrf/
        // auth_started_at từ caller. Verify state sau rotate theo
        // chính sách merge: csrf mới hex ngẫu nhiên + auth_started_at
        // = now (guest → auth).
        $newPayload = json_encode([
            'csrf' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'auth_started_at' => '2099-01-01 00:00:00.000000',
        ]);
        $rotated = $this->manager->rotateSession(
            $result['id'],
            $result['sidHash'],
            $this->testUserId,
            $newPayload,
            Request::forTest('GET', '/')
        );
        $this->assertSame($result['id'], $rotated['id']);
        $row = $this->fetchSessionRaw($rotated['sidHash']);
        $this->assertNotNull($row);
        $decoded = json_decode((string) $row['payload'], true);
        // csrf: hex 32 char (không phải từ caller).
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $decoded['csrf'] ?? '');
        $this->assertNotSame('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', $decoded['csrf'] ?? '',
            'csrf KHÔNG được lấy từ caller — phải do SessionManager sinh ra');
        // auth_started_at: parse được, ~ now (KHÔNG phải từ caller).
        $marker = $decoded['auth_started_at'] ?? null;
        $this->assertIsString($marker);
        $parsed = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u', $marker, new \DateTimeZone('UTC')
        );
        $this->assertNotFalse($parsed, 'auth_started_at phải là UTC datetime parse được');
        $this->assertNotSame('2099-01-01 00:00:00.000000', $marker,
            'auth_started_at KHÔNG được lấy từ caller');
        // user_id rotate đúng.
        $this->assertSame($this->testUserId, (int) $row['user_id']);
        // Old secret không lookup được.
        $this->assertNull($this->manager->lookup($result['sidHash']));
    }

    public function testRotateRefusesRevokedSessionOnMySql(): void
    {
        // MySQL BINARY(32): guard `revoked_at IS NULL` trong WHERE phải
        // hoạt động giống SQLite.
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $this->assertTrue($this->manager->revokeSession($result['id']));

        try {
            $this->manager->rotateSession(
                $result['id'],
                $result['sidHash'],
                $this->testUserId,
                json_encode(['csrf' => 'rotatedrotatedrotatedrotatedrot00',
                    'auth_started_at' => '2026-01-01 00:00:00.000000']),
                Request::forTest('GET', '/')
            );
            $this->fail('rotate phải throw khi session đã revoke');
        } catch (\RuntimeException) {
            // OK.
        }

        $row = $this->fetchSessionRaw($result['sidHash']);
        $this->assertNotNull($row,
            'sid_hash cũ phải còn trong DB (rotate fail không ghi đè)');
        $this->assertNotNull($row['revoked_at'],
            'revoked_at phải còn sau rotate fail');
    }

    public function testRotateRefusesIdleExpiredSessionOnMySql(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $past = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-25 hours')->format('Y-m-d H:i:s.u');
        $this->authPdo()->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$past, $result['id']]);

        try {
            $this->manager->rotateSession(
                $result['id'],
                $result['sidHash'],
                $this->testUserId,
                json_encode(['csrf' => 'rotatedrotatedrotatedrotatedrot00',
                    'auth_started_at' => '2026-01-01 00:00:00.000000']),
                Request::forTest('GET', '/')
            );
            $this->fail('rotate phải throw khi session idle expired');
        } catch (\RuntimeException) {
            // OK.
        }
        $row = $this->fetchSessionRaw($result['sidHash']);
        $this->assertNotNull($row,
            'sid_hash cũ phải còn (KHÔNG bị rotate ghi đè với expires_at mới)');
    }

    public function testRotateKeepsIdStableButCallerCannotReuseOldSecretForRotate(): void
    {
        // Sau rotate: secret cũ trả null khi lookup → caller không có cách
        // nào "tiếp tục" rotate dựa trên quyền của secret cũ (vì caller
        // phải lookup qua secret mới). Verify chuỗi: rotate → old secret
        // lookup = null → không có cách nào từ old secret suy ra id đang
        // active (findByHash cũ = null, findById dùng id thẳng cần id đã
        // biết — id giữ ổn định, nhưng spec đã chốt: caller chỉ có id
        // khi đã lookup được secret hiệu lực).
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $rotated = $this->manager->rotateSession(
            $result['id'],
            $result['sidHash'],
            $this->testUserId,
            json_encode(['csrf' => 'rotatedrotatedrotatedrotatedrot00',
                'auth_started_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                    ->format('Y-m-d H:i:s.u')]),
            Request::forTest('GET', '/')
        );
        // id giữ ổn định.
        $this->assertSame($result['id'], $rotated['id']);
        // Old secret không lookup được — KHÔNG có đường nào từ old secret
        // đến session active.
        $this->assertNull($this->manager->lookup($result['sidHash']),
            'Old secret không tra được session (sid_hash đã bị rotate ghi đè)');
        // New secret lookup OK.
        $row = $this->manager->lookup($rotated['sidHash']);
        $this->assertNotNull($row);
        $this->assertSame($this->testUserId, (int) $row['user_id']);
    }

    // ---- Stale writer sau rotate (compare-and-set với sid_hash) ----

    public function testRefreshActiveRefusesStaleWriterAfterRotate(): void
    {
        // A đọc session trước khi B rotate. B rotate → giữ id, thay sid_hash.
        // A.refreshActive dùng context cũ (id + sid_hash A) → phải fail,
        // KHÔNG ghi đè state B vừa set.
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $aContextSidHash = $result['sidHash'];
        $aContextId = $result['id'];

        // B rotate thành công (giữ id).
        $newPayload = json_encode(['csrf' => 'rotatedrotatedrotatedrotatedrot00',
            'auth_started_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->format('Y-m-d H:i:s.u')]);
        $bRotated = $this->manager->rotateSession(
            $aContextId,
            $aContextSidHash,
            $this->testUserId,
            $newPayload,
            Request::forTest('GET', '/')
        );
        $this->assertNotSame($aContextSidHash, $bRotated['sidHash'],
            'rotate phải đổi sid_hash');

        // Lưu state ngay sau B.
        $rowAfterB = $this->fetchSessionRaw($bRotated['sidHash']);
        $this->assertNotNull($rowAfterB);
        $sidHashAfterB = bin2hex((string) $rowAfterB['sid_hash']);
        $expiresAfterB = (string) $rowAfterB['expires_at'];

        // A refresh bằng context cũ (sid_hash A, id A) → phải fail.
        $ok = $this->manager->refreshActive(
            $aContextId,
            $aContextSidHash,
            isAuth: false
        );
        $this->assertFalse($ok,
            'refreshActive phải từ chối khi sid_hash không khớp (stale writer)');

        // State B không bị A ghi đè.
        $rowAfterA = $this->fetchSessionRaw($bRotated['sidHash']);
        $this->assertNotNull($rowAfterA);
        $this->assertSame($sidHashAfterB, bin2hex((string) $rowAfterA['sid_hash']),
            'sid_hash B KHÔNG được A ghi đè');
        $this->assertSame($expiresAfterB, (string) $rowAfterA['expires_at'],
            'expires_at B KHÔNG được A ghi đè');
    }

    public function testRotateRefusesStaleWriterAfterRotate(): void
    {
        // A đọc session. B rotate thành công (giữ id, set auth_started_at mới).
        // A.rotate bằng context cũ → phải fail vì sid_hash không còn khớp.
        // QUAN TRỌNG: phải chứng minh A không thể set auth_started_at mới
        // để "kéo dài" absolute deadline.
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $aContextSidHash = $result['sidHash'];
        $aContextId = $result['id'];

        // B rotate (auth_started_at = now để absolute còn valid).
        $bMarker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->format('Y-m-d H:i:s.u');
        $bPayload = json_encode(['csrf' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            'auth_started_at' => $bMarker]);
        $bRotated = $this->manager->rotateSession(
            $aContextId,
            $aContextSidHash,
            $this->testUserId,
            $bPayload,
            Request::forTest('GET', '/')
        );
        $this->assertSame($aContextId, $bRotated['id']);

        // Lưu state sau B.
        $rowAfterB = $this->fetchSessionRaw($bRotated['sidHash']);
        $bPayloadSaved = (string) $rowAfterB['payload'];
        $bUserId = (int) $rowAfterB['user_id'];

        // A rotate bằng context cũ + auth_started_at = now+1d (cố kéo dài
        // absolute deadline). Phải fail.
        $futureMarker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+1 day')->format('Y-m-d H:i:s.u');
        $aPayload = json_encode(['csrf' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'auth_started_at' => $futureMarker]);

        try {
            $this->manager->rotateSession(
                $aContextId,
                $aContextSidHash,
                $this->testUserId,
                $aPayload,
                Request::forTest('GET', '/')
            );
            $this->fail('rotate phải từ chối khi sid_hash không khớp (stale writer)');
        } catch (\RuntimeException) {
            // OK.
        }

        // State B KHÔNG bị đổi.
        $rowAfterA = $this->fetchSessionRaw($bRotated['sidHash']);
        $this->assertSame($bPayloadSaved, (string) $rowAfterA['payload'],
            'payload B (chứa auth_started_at) KHÔNG được A ghi đè');
        $this->assertSame($bUserId, (int) $rowAfterA['user_id'],
            'user_id B KHÔNG được A ghi đè');
    }

    public function testRotateRefusesAbsoluteExpiredAuthSession(): void
    {
        // Auth session đã hết absolute TTL → rotate phải fail (KHÔNG set
        // auth_started_at mới = kéo dài absolute 7 ngày).
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        // auth_started_at 8 ngày trước → absolute đã hết.
        $pastMarker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-8 days')->format('Y-m-d H:i:s.u');
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET payload = ? WHERE id = ?'
        )->execute([
            json_encode(['csrf' => 'cccccccccccccccccccccccccccccccc', 'auth_started_at' => $pastMarker]),
            $result['id'],
        ]);
        // expires_at còn tương lai để idle guard không reject.
        $future = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+1 hour')->format('Y-m-d H:i:s.u');
        $this->authPdo()->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$future, $result['id']]);

        $before = $this->fetchSessionRaw($result['sidHash']);
        $payloadBefore = (string) $before['payload'];

        // Rotate với auth_started_at = now (cố kéo dài absolute 7 ngày).
        $newMarker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->format('Y-m-d H:i:s.u');
        try {
            $this->manager->rotateSession(
                $result['id'],
                $result['sidHash'],
                $this->testUserId,
                json_encode(['csrf' => 'dddddddddddddddddddddddddddddddd',
                    'auth_started_at' => $newMarker]),
                Request::forTest('GET', '/')
            );
            $this->fail('rotate phải từ chối khi absolute đã hết (KHÔNG kéo dài)');
        } catch (\RuntimeException) {
            // OK.
        }

        $row = $this->fetchSessionRaw($result['sidHash']);
        $this->assertSame($payloadBefore, (string) $row['payload'],
            'auth_started_at cũ KHÔNG được rotate ghi đè (giữ absolute cũ)');
    }

    public function testRefreshActiveRequiresExpectedSidHashEvenWhenIdIsActive(): void
    {
        // id alone không đủ để refresh — caller phải chứng minh đang
        // giữ secret hiệu lực (sid_hash khớp).
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $realSid = $result['sidHash'];

        $ok = $this->manager->refreshActive(
            $result['id'],
            'f' . str_repeat('0', 63),
            isAuth: false
        );
        $this->assertFalse($ok,
            'refreshActive phải từ chối sid_hash không khớp dù id active');
        $row = $this->fetchSessionRaw($realSid);
        $this->assertNotNull($row, 'session vẫn còn nguyên (không bị refresh sai)');
    }

    public function testRefreshActiveDoesNotChangeAuthStartedAt(): void
    {
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $row = $this->fetchSessionRaw($result['sidHash']);
        $originalPayload = $row['payload'];

        $ok = $this->manager->refreshActive($result['id'], $result['sidHash'], isAuth: true);
        $this->assertTrue($ok);

        $row2 = $this->fetchSessionRaw($result['sidHash']);
        $this->assertSame($originalPayload, $row2['payload'],
            'refreshActive KHÔNG được đổi payload (giữ auth_started_at)');
    }

    public function testRefreshActiveReturnsFalseWhenSessionRevoked(): void
    {
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $this->assertTrue($this->manager->revokeSession($result['id']));
        $ok = $this->manager->refreshActive($result['id'], $result['sidHash'], isAuth: true);
        $this->assertFalse($ok,
            'refreshActive phải từ chối session đã revoke (KHÔNG hồi sinh)');
    }

    public function testRefreshActiveReturnsFalseWhenAuthAbsoluteExpired(): void
    {
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        // auth_started_at 8 ngày trước (absolute hết) nhưng idle còn tương lai.
        $pastMarker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-8 days')->format('Y-m-d H:i:s.u');
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET payload = ? WHERE id = ?'
        )->execute([
            json_encode(['csrf' => 'abcdef0123456789abcdef0123456789', 'auth_started_at' => $pastMarker]),
            $result['id'],
        ]);
        $future = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+1 hour')->format('Y-m-d H:i:s.u');
        $this->authPdo()->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$future, $result['id']]);
        $ok = $this->manager->refreshActive($result['id'], $result['sidHash'], isAuth: true);
        $this->assertFalse($ok,
            'refreshActive auth phải từ chối khi absolute hết (kể cả idle còn)');
    }

    // ---- CAS tại model rotate (compare-and-set sid_hash) ----

    public function testRotateCasRefusesStaleWriterAtModelLevel(): void
    {
        // A giữ id + expected hash cũ. B rotate thành công, giữ id,
        // thay sid_hash. A gọi model rotate trực tiếp với expected hash
        // cũ → assert false và state sau B không bị ghi đè. Verify
        // guard ở SQL UPDATE (không chỉ ở pre-check SessionManager).
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $aExpectedSidHash = $result['sidHash'];
        $aContextId = $result['id'];

        // B rotate thành công.
        $newPayload = json_encode(['csrf' => 'rotatedrotatedrotatedrotatedrot00',
            'auth_started_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->format('Y-m-d H:i:s.u')]);
        $bRotated = $this->manager->rotateSession(
            $aContextId,
            $aExpectedSidHash,
            $this->testUserId,
            $newPayload,
            Request::forTest('GET', '/')
        );
        $this->assertSame($aContextId, $bRotated['id']);

        // Snapshot state sau B.
        $rowAfterB = $this->fetchSessionRaw($bRotated['sidHash']);
        $this->assertNotNull($rowAfterB);
        $payloadAfterB = (string) $rowAfterB['payload'];
        $userIdAfterB = (int) $rowAfterB['user_id'];
        $expiresAfterB = (string) $rowAfterB['expires_at'];

        // A gọi model rotate TRỰC TIẾP với expected hash cũ + payload mới
        // (cố set csrf + auth_started_at mới).
        $userSession = new \App\Legacy\Models\UserSession($this->db);
        $aNewPayload = json_encode(['csrf' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'auth_started_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->modify('+2 days')->format('Y-m-d H:i:s.u')]);
        $ok = $userSession->rotate(
            $aContextId,
            $aExpectedSidHash,
            'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            $this->testUserId,
            $aNewPayload,
            new \DateTimeImmutable('2099-01-01 00:00:00')
        );
        $this->assertFalse($ok,
            'model rotate phải trả false khi expected hash không khớp (CAS ở UPDATE)');

        // State B KHÔNG bị ghi đè.
        $rowAfterA = $this->fetchSessionRaw($bRotated['sidHash']);
        $this->assertSame($payloadAfterB, (string) $rowAfterA['payload'],
            'payload B KHÔNG bị A ghi đè (CAS UPDATE)');
        $this->assertSame($userIdAfterB, (int) $rowAfterA['user_id'],
            'user_id B KHÔNG bị A ghi đè');
        $this->assertSame($expiresAfterB, (string) $rowAfterA['expires_at'],
            'expires_at B KHÔNG bị A ghi đè');

        // Context/hash mới vẫn có thể thực hiện thao tác hợp lệ.
        $okNew = $userSession->rotate(
            $aContextId,
            $bRotated['sidHash'],
            'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            $this->testUserId,
            json_encode(['csrf' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
                'auth_started_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                    ->format('Y-m-d H:i:s.u')]),
            new \DateTimeImmutable('2099-01-02 00:00:00')
        );
        $this->assertTrue($okNew,
            'rotate với hash mới phải thành công (CAS cho phép writer hợp lệ)');
    }

    // ---- Bảo toàn auth_started_at + merge payload qua rotate ----

    public function testRotatePreservesAuthStartedAtAgainstFreshReset(): void
    {
        // Auth session bắt đầu 6 ngày trước (absolute còn 1 ngày), idle
        // còn hạn. Caller truyền payload có auth_started_at = now+1d để
        // kéo dài deadline 7 ngày. SessionManager phải giữ mốc cũ, không
        // ghi mốc mới do caller.
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);

        // Set auth_started_at 6 ngày trước + idle còn tương lai.
        $originalMarker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-6 days')->format('Y-m-d H:i:s.u');
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET payload = ? WHERE id = ?'
        )->execute([
            json_encode(['csrf' => 'origincsrf00000000000000origincsrf00',
                'auth_started_at' => $originalMarker]),
            $result['id'],
        ]);
        $future = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+12 hours')->format('Y-m-d H:i:s.u');
        $this->authPdo()->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
            ->execute([$future, $result['id']]);

        // Caller cố set auth_started_at mới = now+1d (kéo dài deadline).
        $fakeMarker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+1 day')->format('Y-m-d H:i:s.u');
        $rotatePayload = json_encode(['csrf' => 'newcsrftoken0x000000newcsrftoken00',
            'auth_started_at' => $fakeMarker]);

        $rotated = $this->manager->rotateSession(
            $result['id'],
            $result['sidHash'],
            $this->testUserId,
            $rotatePayload,
            Request::forTest('GET', '/')
        );

        // Verify state: auth_started_at phải GIỮ MỐC CŨ, không phải fakeMarker.
        $row = $this->fetchSessionRaw($rotated['sidHash']);
        $this->assertNotNull($row);
        $decoded = json_decode((string) $row['payload'], true);
        $this->assertSame($originalMarker, $decoded['auth_started_at'] ?? null,
            'rotate phải giữ auth_started_at gốc của phiên, KHÔNG nhận từ caller');
    }

    public function testRotateCreatesAuthStartedAtWhenCallerOmitsIt(): void
    {
        // Guest → auth: caller truyền payload chỉ có csrf (không có
        // auth_started_at). SessionManager phải tự tạo marker hợp lệ.
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);

        $rotatePayload = json_encode(['csrf' => 'freshcsrffreshcsrffreshcsrffre00']);

        $rotated = $this->manager->rotateSession(
            $result['id'],
            $result['sidHash'],
            $this->testUserId,
            $rotatePayload,
            Request::forTest('GET', '/')
        );

        $row = $this->fetchSessionRaw($rotated['sidHash']);
        $decoded = json_decode((string) $row['payload'], true);
        $this->assertArrayHasKey('auth_started_at', $decoded,
            'guest→auth: SessionManager phải tự tạo auth_started_at');
        $parsed = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u', $decoded['auth_started_at'], new \DateTimeZone('UTC')
        );
        $this->assertNotFalse($parsed,
            'auth_started_at phải là UTC datetime parse được');
    }

    public function testRotatePreservesCsrfAndMetadataFromExistingPayload(): void
    {
        // CSRF token + metadata (cart_id tùy ý) có sẵn phải được giữ
        // qua rotate. Caller truyền payload mới có csrf mới + metadata
        // mới nhưng KHÔNG có csrf cũ — SessionManager phải merge.
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);

        // Set payload gốc với csrf + auth_started_at + metadata.
        $originalMarker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-1 day')->format('Y-m-d H:i:s.u');
        $originalCsrf = '0123456789abcdef0123456789abcdef';
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET payload = ? WHERE id = ?'
        )->execute([
            json_encode([
                'csrf' => $originalCsrf,
                'auth_started_at' => $originalMarker,
                'cart_id' => 'cart-99',
                'flow' => 'checkout',
            ]),
            $result['id'],
        ]);

        // Caller truyền payload mới chỉ có csrf mới + auth_started_at mới.
        // SessionManager KHÔNG được xóa cart_id, flow; phải giữ csrf cũ.
        $newCsrf = 'fedcba9876543210fedcba9876543210';
        $newMarker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+1 day')->format('Y-m-d H:i:s.u');
        $rotatePayload = json_encode([
            'csrf' => $newCsrf,
            'auth_started_at' => $newMarker,
        ]);

        $rotated = $this->manager->rotateSession(
            $result['id'],
            $result['sidHash'],
            $this->testUserId,
            $rotatePayload,
            Request::forTest('GET', '/')
        );

        $row = $this->fetchSessionRaw($rotated['sidHash']);
        $decoded = json_decode((string) $row['payload'], true);
        $this->assertSame($originalCsrf, $decoded['csrf'] ?? null,
            'rotate phải giữ csrf cũ (KHÔNG dùng csrf trong newPayload)');
        $this->assertSame($originalMarker, $decoded['auth_started_at'] ?? null,
            'rotate phải giữ auth_started_at cũ');
        $this->assertSame('cart-99', $decoded['cart_id'] ?? null,
            'rotate phải giữ metadata cart_id');
        $this->assertSame('checkout', $decoded['flow'] ?? null,
            'rotate phải giữ metadata flow');
    }

    // ---- Refresh/rotate guard tuyệt đối ở SQL UPDATE (khoảng hở thật) ----

    public function testRefreshActiveReturnsFalseWhenAbsoluteDeadlineAlreadyPassed(): void
    {
        // Phản ví dụ khoảng hở thực tế (idle deadline trượt theo refresh):
        //   T=0   : auth_started_at, expires_at = T+24h
        //   T=6d12h: refresh → expires_at = T+7d12h (vẫn còn 12h idle)
        //   T=7d−ε: pre-check absolute valid (còn ε > 0)
        //   T=7d+ε: UPDATE. Idle guard expires_at > now VẪN PASS vì idle
        //            còn 12h, dù absolute đã qua. → SQL idle guard không
        //            đủ; phải có predicate so sánh deadline tuyệt đối.
        //
        // Gọi trực tiếp model với absoluteDeadline = -1d (đã qua),
        // mô phỏng SessionManager đã verify marker + tính deadline
        // rồi truyền xuống nhưng UPDATE chạy trễ.
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);

        // expires_at = +12h (idle còn hạn — khoảng hở).
        $future = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+12 hours')->format('Y-m-d H:i:s.u');
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET expires_at = ? WHERE id = ?'
        )->execute([$future, $result['id']]);

        $userSession = new \App\Legacy\Models\UserSession($this->db);
        // absoluteDeadline = now - 1 day (đã qua). SessionManager sẽ
        // tính deadline này từ auth_started_at + ttl_auth_absolute_seconds;
        // test truyền thẳng giá trị đã qua để mô phỏng "request tới
        // UPDATE muộn".
        $pastDeadline = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-1 day');
        $ok = $userSession->refreshActive(
            $result['id'],
            $result['sidHash'],
            86400,
            $pastDeadline
        );
        $this->assertFalse($ok,
            'refreshActive phải từ chối khi absolute deadline đã qua dù idle còn hạn');

        // State không đổi: expires_at giữ nguyên +12h.
        $row = $this->fetchSessionRaw($result['sidHash']);
        $this->assertSame($future, (string) $row['expires_at'],
            'refresh fail: expires_at KHÔNG được ghi đè');
    }

    public function testRotateReturnsFalseWhenAbsoluteDeadlineAlreadyPassed(): void
    {
        // Cùng phản ví dụ nhưng kịch bản rotate. expected hash đúng,
        // idle còn hạn, absolute deadline (truyền xuống model) đã qua
        // → UPDATE trả false, row không đổi.
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);

        $future = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+12 hours')->format('Y-m-d H:i:s.u');
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET expires_at = ? WHERE id = ?'
        )->execute([$future, $result['id']]);

        $userSession = new \App\Legacy\Models\UserSession($this->db);
        $pastDeadline = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-1 day');
        $ok = $userSession->rotate(
            $result['id'],
            $result['sidHash'],
            'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            $this->testUserId,
            json_encode(['csrf' => 'fedcba9876543210fedcba9876543210',
                'auth_started_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                    ->format('Y-m-d H:i:s.u')]),
            new \DateTimeImmutable('2099-01-01 00:00:00'),
            $pastDeadline
        );
        $this->assertFalse($ok,
            'rotate phải từ chối khi absolute deadline đã qua dù idle còn hạn');

        // State không đổi.
        $row = $this->fetchSessionRaw($result['sidHash']);
        // MySQL BINARY(32) trả bytes raw → so sánh qua bin2hex.
        $currentSidHash = bin2hex((string) $row['sid_hash']);
        $this->assertSame($result['sidHash'], $currentSidHash,
            'rotate fail: sid_hash KHÔNG được ghi đè');
        $this->assertSame($future, (string) $row['expires_at'],
            'rotate fail: expires_at KHÔNG được ghi đè');
    }

    public function testRefreshActiveSucceedsWhenAbsoluteDeadlineStillValid(): void
    {
        // Positive case: absolute deadline còn hạn → refresh OK.
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);

        $userSession = new \App\Legacy\Models\UserSession($this->db);
        $futureDeadline = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+6 days');
        $ok = $userSession->refreshActive(
            $result['id'],
            $result['sidHash'],
            86400,
            $futureDeadline
        );
        $this->assertTrue($ok,
            'refresh OK khi absolute deadline còn hạn');
    }

    public function testRotateRefusesAuthSessionWithMissingAuthStartedAtMarker(): void
    {
        // Auth session có user_id != null nhưng payload thiếu hoặc sai
        // auth_started_at (fail-closed theo spec) → rotate phải throw,
        // KHÔNG tự ý tạo mốc mới để "cứu" phiên.
        $result = $this->manager->createSession($this->testUserId, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);

        // Xóa auth_started_at khỏi payload — chỉ giữ csrf.
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET payload = ? WHERE id = ?'
        )->execute([
            json_encode(['csrf' => '0123456789abcdef0123456789abcdef']),
            $result['id'],
        ]);

        // Caller vẫn truyền payload có auth_started_at mới (để test
        // SessionManager KHÔNG dùng marker từ caller).
        $marker = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->format('Y-m-d H:i:s.u');
        try {
            $this->manager->rotateSession(
                $result['id'],
                $result['sidHash'],
                $this->testUserId,
                json_encode(['csrf' => 'fedcbafedcbafedcbafedcbafedcbafe',
                    'auth_started_at' => $marker]),
                Request::forTest('GET', '/')
            );
            $this->fail('rotate auth session thiếu auth_started_at cũ phải throw');
        } catch (\RuntimeException) {
            // OK.
        }

        // State không bị đổi.
        $row = $this->fetchSessionRaw($result['sidHash']);
        $decoded = json_decode((string) $row['payload'], true);
        $this->assertArrayNotHasKey('auth_started_at', $decoded,
            'auth_started_at KHÔNG được tự tạo khi payload gốc thiếu');
    }

    public function testRevokeSessionSetsRevokedAt(): void
    {
        $result = $this->manager->createSession(null, Request::forTest('GET', '/'));
        $this->trackSessionId($result['id']);
        $this->assertTrue($this->manager->revokeSession($result['id']));
        $this->assertNull($this->manager->lookup($result['sidHash']));
    }

    public function testBuildCookieStringOmitsSecureInDev(): void
    {
        $cookie = $this->manager->buildCookieString('mysecret', null, false);
        $this->assertStringContainsString('cinema_session=mysecret', $cookie);
        $this->assertStringContainsString('HttpOnly', $cookie);
        $this->assertStringContainsString('SameSite=Lax', $cookie);
        $this->assertStringContainsString('Path=/', $cookie);
        $this->assertStringNotContainsString('Secure', $cookie);
    }

    public function testBuildCookieStringIncludesSecureInProduction(): void
    {
        $prodConfig = $this->config;
        $prodConfig['app_env'] = 'production';
        $prodManager = new SessionManager($this->db, $prodConfig);
        $cookie = $prodManager->buildCookieString('mysecret', null, true);
        $this->assertStringContainsString('Secure', $cookie);
    }

    public function testBuildCookieStringForEnvAppliesSecureWhenProduction(): void
    {
        $prodConfig = $this->config;
        $prodConfig['app_env'] = 'production';
        $prodManager = new SessionManager($this->db, $prodConfig);
        $cookie = $prodManager->buildCookieStringForEnv('mysecret', null);
        $this->assertStringContainsString('Secure', $cookie,
            'Helper tự check isProduction() → tự set Secure (tránh caller quên)');
    }

    public function testBuildCookieStringForEnvOmitsSecureInDevelopment(): void
    {
        $cookie = $this->manager->buildCookieStringForEnv('mysecret', null);
        $this->assertStringNotContainsString('Secure', $cookie);
    }
}