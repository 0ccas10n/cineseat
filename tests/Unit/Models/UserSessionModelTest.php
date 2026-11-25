<?php

declare(strict_types=1);

namespace App\Tests\Unit\Models;

use App\Core\Database;
use App\Legacy\Models\UserSession;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * UserSession — PDO CRUD cho user_sessions.
 * Chạy trên SQLite in-memory để cô lập test; integration test dùng MySQL
 * sẽ kiểm chứng constraint/schema ở test riêng.
 */
final class UserSessionModelTest extends TestCase
{
    private PDO $pdo;
    private UserSession $model;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // SQLite dùng VARCHAR(64) cho sid_hash (MySQL dùng BINARY(32)).
        // Model phải hash hex 64 char, vẫn lưu được cả 2 phía.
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
        $this->model = new UserSession($db);
    }

    private function makeSidHash(string $marker = 'aa'): string
    {
        // 64 hex chars total; first bytes vary so tests can target rows.
        return str_repeat($marker, 32);
    }

    public function testCreateInsertsGuestRow(): void
    {
        $sid = $this->makeSidHash('11');
        $id = $this->model->create(
            null,
            $sid,
            '{"csrf":"abc123"}',
            new \DateTimeImmutable('2099-01-01 00:00:00')
        );
        $this->assertGreaterThan(0, $id);
        $row = $this->pdo->query("SELECT * FROM user_sessions WHERE id = {$id}")
            ->fetch();
        $this->assertSame($sid, $row['sid_hash']);
        $this->assertNull($row['user_id']);
        $this->assertSame('{"csrf":"abc123"}', $row['payload']);
        $this->assertNull($row['revoked_at']);
        $this->assertNotNull($row['created_at']);
    }

    public function testCreateReturnsUniqueIdForEachInsert(): void
    {
        $a = $this->model->create(null, $this->makeSidHash('22'), '{}',
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $b = $this->model->create(null, $this->makeSidHash('33'), '{}',
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $this->assertNotSame($a, $b);
    }

    public function testFindByHashReturnsRowWhenNotRevoked(): void
    {
        $sid = $this->makeSidHash('44');
        $id = $this->model->create(null, $sid, '{}',
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $row = $this->model->findByHash($sid);
        $this->assertNotNull($row);
        $this->assertSame($id, (int) $row['id']);
    }

    public function testFindByHashReturnsNullAfterRevoke(): void
    {
        $sid = $this->makeSidHash('55');
        $id = $this->model->create(null, $sid, '{}',
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $this->model->revoke($id);
        $this->assertNull($this->model->findByHash($sid));
    }

    public function testRotateKeepsIdAndChangesSidHashAndUserId(): void
    {
        $oldSid = $this->makeSidHash('66');
        $id = $this->model->create(null, $oldSid, '{"csrf":"old"}',
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $newSid = $this->makeSidHash('77');
        $newExpires = new \DateTimeImmutable('2099-01-02 00:00:00');
        $this->model->rotate($id, $oldSid, $newSid, 42, '{"csrf":"new","auth_started_at":"x"}', $newExpires);
        $row = $this->model->findByHash($newSid);
        $this->assertNotNull($row);
        $this->assertSame($id, (int) $row['id'], 'rotate KHÔNG được đổi id');
        $this->assertSame(42, (int) $row['user_id']);
        $this->assertSame('{"csrf":"new","auth_started_at":"x"}', $row['payload']);
        // old secret phải vô hiệu.
        $this->assertNull($this->model->findByHash($oldSid));
    }

    public function testRevokeSetsRevokedAtAndPreservesRow(): void
    {
        $sid = $this->makeSidHash('88');
        $id = $this->model->create(null, $sid, '{}',
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $this->assertTrue($this->model->revoke($id));
        $row = $this->pdo->query("SELECT * FROM user_sessions WHERE id = {$id}")
            ->fetch();
        $this->assertNotNull($row);
        $this->assertNotNull($row['revoked_at']);
    }

    public function testRefreshActiveUpdatesExpiresAtOnly(): void
    {
        $sid = $this->makeSidHash('99');
        $originalExpires = '2099-01-01 00:00:00';
        $id = $this->model->create(
            null,
            $sid,
            '{"csrf":"abc","auth_started_at":"AUTHMARKER"}',
            new \DateTimeImmutable($originalExpires)
        );
        // Lấy rotated_at ban đầu (NULL) + payload ban đầu.
        $before = $this->pdo->query("SELECT payload, rotated_at FROM user_sessions WHERE id = {$id}")
            ->fetch();
        $this->assertSame('{"csrf":"abc","auth_started_at":"AUTHMARKER"}', $before['payload']);

        $ok = $this->model->refreshActive($id, $sid, idleTtlSeconds: 86400);
        $this->assertTrue($ok);

        $after = $this->pdo->query(
            "SELECT payload, rotated_at, expires_at FROM user_sessions WHERE id = {$id}"
        )->fetch();
        $this->assertSame(
            '{"csrf":"abc","auth_started_at":"AUTHMARKER"}',
            $after['payload'],
            'refreshActive KHÔNG được đổi payload (giữ auth_started_at)'
        );
        $this->assertNull($after['rotated_at'], 'refreshActive KHÔNG được đổi rotated_at');
        $this->assertNotSame($originalExpires, $after['expires_at']);
    }

    // ---- Regression: rotate guard (revoked + idle expired) ----

    public function testRotateReturnsFalseWhenSessionRevoked(): void
    {
        // Session đã revoke → rotate phải từ chối (KHÔNG hồi sinh).
        $oldSid = $this->makeSidHash('aa');
        $id = $this->model->create(null, $oldSid, '{"csrf":"old"}',
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $this->model->revoke($id);
        $newSid = $this->makeSidHash('bb');
        $ok = $this->model->rotate(
            $id,
            $oldSid,
            $newSid,
            42,
            '{"csrf":"new","auth_started_at":"x"}',
            new \DateTimeImmutable('2099-01-02 00:00:00')
        );
        $this->assertFalse($ok,
            'rotate phải fail khi session đã revoke (KHÔNG hồi sinh)');
        // Old secret vẫn lookup được? findByHash filter revoked_at IS NULL
        // → null. New secret chưa được ghi → null.
        $this->assertNull($this->model->findByHash($newSid),
            'rotate fail → sid_hash mới KHÔNG được ghi vào DB');
        $this->assertNull($this->model->findByHash($oldSid),
            'rotate fail → sid_hash cũ cũng không tra được (revoked)');
    }

    public function testRotateReturnsFalseWhenSessionIdleExpired(): void
    {
        // Session idle expired → rotate phải từ chối (KHÔNG kéo dài
        // session đã chết với id/sid_hash mới).
        $oldSid = $this->makeSidHash('cc');
        $id = $this->model->create(null, $oldSid, '{}',
            new \DateTimeImmutable('-1 hour'));
        $newSid = $this->makeSidHash('dd');
        $ok = $this->model->rotate(
            $id,
            $oldSid,
            $newSid,
            7,
            '{"csrf":"new"}',
            new \DateTimeImmutable('2099-01-01 00:00:00')
        );
        $this->assertFalse($ok,
            'rotate phải fail khi session idle đã expired');
        $this->assertNull($this->model->findByHash($newSid),
            'rotate fail → sid_hash mới KHÔNG được ghi');
        // Old row vẫn còn với expires_at quá khứ.
        $row = $this->pdo->query("SELECT expires_at FROM user_sessions WHERE id = {$id}")
            ->fetch();
        $this->assertNotSame('', (string) $row['expires_at']);
    }

    public function testRotateReturnsFalseWhenSidHashMismatch(): void
    {
        // Stale writer: caller truyền expectedSidHash không khớp row hiện
        // tại → rotate phải fail (KHÔNG ghi đè state của phiên khác).
        $oldSid = $this->makeSidHash('ee');
        $id = $this->model->create(null, $oldSid, '{"csrf":"old"}',
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $newSid = $this->makeSidHash('ff');
        $staleSid = $this->makeSidHash('00');
        $ok = $this->model->rotate(
            $id,
            $staleSid,
            $newSid,
            42,
            '{"csrf":"new","auth_started_at":"x"}',
            new \DateTimeImmutable('2099-01-02 00:00:00')
        );
        $this->assertFalse($ok,
            'rotate phải fail khi expectedSidHash không khớp (stale writer)');
        // Row giữ nguyên sid_hash cũ + payload cũ.
        $row = $this->model->findByHash($oldSid);
        $this->assertNotNull($row,
            'sid_hash cũ còn (KHÔNG bị rotate ghi đè với newSid)');
        $this->assertSame('{"csrf":"old"}', $row['payload'],
            'payload cũ KHÔNG bị rotate ghi đè');
        $this->assertNull($this->model->findByHash($newSid),
            'newSid KHÔNG được ghi khi rotate fail');
    }

    public function testRefreshActiveReturnsFalseWhenSessionAlreadyExpired(): void
    {
        $sid = $this->makeSidHash('aa');
        $past = (new \DateTimeImmutable())->modify('-1 hour');
        $id = $this->model->create(null, $sid, '{}', $past);
        $ok = $this->model->refreshActive($id, $sid, idleTtlSeconds: 86400);
        $this->assertFalse($ok, 'refreshActive phải từ chối session đã hết hạn idle');
        $row = $this->pdo->query("SELECT expires_at FROM user_sessions WHERE id = {$id}")->fetch();
        // SQLite lưu cùng format PHP ghi (có microseconds); so sánh prefix
        // để tránh phụ thuộc microseconds do round-trip datetime.
        $this->assertStringStartsWith(
            substr($past->format('Y-m-d H:i:s'), 0, 19),
            substr((string) $row['expires_at'], 0, 19)
        );
    }

    public function testRefreshActiveReturnsFalseWhenSidHashMismatch(): void
    {
        // id alone không đủ — phải có sid_hash khớp (compare-and-set).
        $sid = $this->makeSidHash('ab');
        $id = $this->model->create(null, $sid, '{}',
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $ok = $this->model->refreshActive($id, $this->makeSidHash('cd'),
            idleTtlSeconds: 86400);
        $this->assertFalse($ok,
            'refreshActive phải từ chối khi expectedSidHash không khớp');
    }

    public function testGetPayloadReturnsNullForGuestWithoutPayload(): void
    {
        $sid = $this->makeSidHash('bb');
        $id = $this->model->create(null, $sid, null,
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $this->assertNull($this->model->getPayload($id));
    }

    public function testSetPayloadRoundTrip(): void
    {
        $sid = $this->makeSidHash('cc');
        $id = $this->model->create(null, $sid, '{}',
            new \DateTimeImmutable('2099-01-01 00:00:00'));
        $this->model->setPayload($id, '{"csrf":"xyz"}');
        $this->assertSame('{"csrf":"xyz"}', $this->model->getPayload($id));
    }
}
