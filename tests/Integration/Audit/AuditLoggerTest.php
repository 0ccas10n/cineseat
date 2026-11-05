<?php

declare(strict_types=1);

namespace App\Tests\Integration\Audit;

use App\Services\Audit\AuditActor;
use App\Services\Audit\AuditLogger;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * AuditLogger (F1b) trên MySQL verify: ghi trong transaction của caller, rollback ⇒ không còn dòng,
 * lỗi INSERT kéo theo rollback nghiệp vụ, validation không chạy SQL, không lưu secret thô.
 * Dòng audit đã commit được track theo entity_id ngẫu nhiên và xoá ở tearDown (chỉ test mới xoá).
 */
final class AuditLoggerTest extends TestCase
{
    use AuthFixtureTrait;

    private const ENTITY = 'f1b_test_entity';
    private const INSERT_AUDIT = '/INSERT INTO audit_logs/i';

    private FaultInjectingPdo $pdo;
    private AuditLogger $logger;
    private bool $identityVerified = false;

    /** @var array<string,int> */
    private array $baseline = [];

    /** @var list<int> audit_logs.id do chính test commit, đã xác nhận thuộc test */
    private array $auditIds = [];

    /** @var list<string> */
    private array $roleCodes = [];

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();

        $this->pdo = new FaultInjectingPdo($this->dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'));
        $this->logger = new AuditLogger([self::ENTITY => ['title', 'email', 'password', 'meta']]);
        $this->baseline = $this->rowCounts();
        $this->identityVerified = true;
    }

    protected function tearDown(): void
    {
        if (!$this->identityVerified) {
            return;
        }
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        // Chỉ xoá đúng id đã track; mỗi DELETE phải xoá đúng 1 dòng, lệch ⇒ dừng cleanup (fail-closed).
        foreach ($this->auditIds as $auditId) {
            $stmt = $this->authPdo()->prepare('DELETE FROM audit_logs WHERE id = ?');
            $stmt->execute([$auditId]);
            if ($stmt->rowCount() !== 1) {
                $this->fail("Cleanup audit_logs.id={$auditId}: rowCount {$stmt->rowCount()} ≠ 1, dừng cleanup.");
            }
        }
        $this->auditIds = [];
        foreach ($this->roleCodes as $code) {
            $this->authPdo()->prepare('DELETE FROM roles WHERE code = ?')->execute([$code]);
        }
        $this->cleanupTracked();
        $this->assertSame($this->baseline, $this->rowCounts(), 'Cleanup phải giữ nguyên dữ liệu có sẵn.');
    }

    public function testRecordInsideCommittedTxPersistsRedactedRow(): void
    {
        $userId = $this->staffUser();
        $entityId = $this->newEntityId();
        $actor = new AuditActor('staff', $userId, 'req-f1b-commit', '203.0.113.0');

        $clockBefore = $this->dbNow();
        $this->pdo->beginTransaction();
        $this->logger->record(
            $this->pdo,
            $actor,
            'catalog.movie.update',
            self::ENTITY,
            $entityId,
            ['title' => 'Old', 'email' => 'khang@example.com', 'password' => 'p', 'meta' => ['token' => 't', 'note' => 'hi'], 'dropped' => 'x'],
            ['title' => 'New']
        );
        $this->commitAndTrackAudit($entityId);
        $clockAfter = $this->dbNow();

        $rows = $this->auditRows($entityId);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame($userId, (int) $row['actor_user_id']);
        $this->assertSame('staff', $row['actor_kind']);
        $this->assertSame('catalog.movie.update', $row['action']);
        $this->assertSame(self::ENTITY, $row['entity_type']);
        $this->assertSame($entityId, (int) $row['entity_id']);
        $this->assertSame('req-f1b-commit', $row['request_id']);
        $this->assertSame('203.0.113.0', $row['ip_truncated']);
        $this->assertEquals(
            ['title' => 'Old', 'email' => 'k***@example.com', 'password' => '[REDACTED]', 'meta' => ['token' => '[REDACTED]', 'note' => 'hi']],
            json_decode((string) $row['before_safe'], true, 512, JSON_THROW_ON_ERROR)
        );
        $this->assertEquals(['title' => 'New'], json_decode((string) $row['after_safe'], true, 512, JSON_THROW_ON_ERROR));
        $this->assertGreaterThanOrEqual($clockBefore, $row['created_at']);
        $this->assertLessThanOrEqual($clockAfter, $row['created_at']);
    }

    public function testCallerRollbackLeavesNoAuditRow(): void
    {
        $entityId = $this->newEntityId();

        $this->pdo->beginTransaction();
        $this->logger->record($this->pdo, $this->systemActor(), 'test.rollback', self::ENTITY, $entityId, null, ['title' => 'x']);
        $this->pdo->rollBack();

        $this->assertSame([], $this->auditRows($entityId));
    }

    public function testRecordWithoutTransactionThrowsAndWritesNothing(): void
    {
        $entityId = $this->newEntityId();

        try {
            $this->logger->record($this->pdo, $this->systemActor(), 'test.no_tx', self::ENTITY, $entityId, null, null);
            $this->fail('Thiếu transaction phải ném LogicException.');
        } catch (LogicException) {
        }

        $this->assertSame(0, $this->pdo->executeCount(self::INSERT_AUDIT));
        $this->assertSame([], $this->auditRows($entityId));
    }

    public function testValidationFailureRunsNoSql(): void
    {
        $cases = [
            'unknown entity type' => ['test.bad', 'f1b_unlisted_entity', 1, null],
            'zero entity id' => ['test.bad', self::ENTITY, 0, null],
            'bad action' => ['Bad Action', self::ENTITY, 1, null],
            'action too long' => [str_repeat('a', 65), self::ENTITY, 1, null],
            'bad entity type' => ['test.bad', 'Bad-Type', 1, null],
            'unencodable data' => ['test.bad', self::ENTITY, 1, ['title' => "\xB1\x31"]],
        ];

        $this->pdo->beginTransaction();
        foreach ($cases as $name => [$action, $entityType, $entityId, $after]) {
            try {
                $this->logger->record($this->pdo, $this->systemActor(), $action, $entityType, $entityId, null, $after);
                $this->fail("{$name}: phải ném InvalidArgumentException.");
            } catch (InvalidArgumentException) {
            }
            $this->assertTrue($this->pdo->inTransaction(), "{$name}: tx của caller vẫn mở.");
        }
        $this->pdo->rollBack();

        $this->assertSame(0, $this->pdo->executeCount(self::INSERT_AUDIT));
    }

    public function testAuditInsertFailureRollsBackBusinessWrite(): void
    {
        $entityId = $this->newEntityId();
        $code = 'f1b_audit_' . bin2hex(random_bytes(4));
        $this->roleCodes[] = $code;
        $this->pdo->failExecute(self::INSERT_AUDIT, 1, 1205);

        $this->pdo->beginTransaction();
        $this->pdo->prepare(
            'INSERT INTO roles (code, name, created_at, updated_at) VALUES (?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([$code, 'F1b business write']);
        try {
            $this->logger->record($this->pdo, $this->systemActor(), 'test.fail', self::ENTITY, $entityId, null, ['title' => 'x']);
            $this->fail('INSERT audit lỗi phải nổi PDOException lên caller.');
        } catch (PDOException) {
            $this->pdo->rollBack();
        }

        $stmt = $this->authPdo()->prepare('SELECT COUNT(*) FROM roles WHERE code = ?');
        $stmt->execute([$code]);
        $this->assertSame(0, (int) $stmt->fetchColumn(), 'Business write phải rollback cùng audit.');
        $this->assertSame([], $this->auditRows($entityId));
    }

    public function testUncommittedAuditIsInvisibleToOtherConnection(): void
    {
        $entityId = $this->newEntityId();
        $other = new PDO($this->dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $other->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $count = static function () use ($other, $entityId): int {
            $stmt = $other->prepare('SELECT COUNT(*) FROM audit_logs WHERE entity_type = ? AND entity_id = ?');
            $stmt->execute([self::ENTITY, $entityId]);
            return (int) $stmt->fetchColumn();
        };

        $this->pdo->beginTransaction();
        $this->logger->record($this->pdo, $this->systemActor(), 'test.visibility', self::ENTITY, $entityId, null, ['title' => 'x']);
        $this->assertSame(0, $count());
        $this->commitAndTrackAudit($entityId);
        $this->assertSame(1, $count());
    }

    public function testSentinelSecretsNeverStoredRaw(): void
    {
        $entityId = $this->newEntityId();
        $sentinel = 'SENTINEL' . bin2hex(random_bytes(8));

        $this->pdo->beginTransaction();
        $this->logger->record(
            $this->pdo,
            $this->systemActor(),
            'test.sentinel',
            self::ENTITY,
            $entityId,
            ['password' => $sentinel, 'meta' => ['token' => $sentinel, 'signature' => $sentinel]],
            ['meta' => ['vnp_SecureHash' => $sentinel], 'not_allowed' => $sentinel]
        );
        $this->commitAndTrackAudit($entityId);

        $rows = $this->auditRows($entityId);
        $this->assertCount(1, $rows);
        $this->assertStringNotContainsString($sentinel, implode('|', array_map('strval', $rows[0])));
    }

    public function testGuestActorStoresNullUserId(): void
    {
        $entityId = $this->newEntityId();

        $this->pdo->beginTransaction();
        $this->logger->record($this->pdo, new AuditActor('guest', null, null, '198.51.100.0'), 'test.guest', self::ENTITY, $entityId, null, null);
        $this->commitAndTrackAudit($entityId);

        $rows = $this->auditRows($entityId);
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['actor_user_id']);
        $this->assertSame('guest', $rows[0]['actor_kind']);
        $this->assertNull($rows[0]['before_safe']);
        $this->assertNull($rows[0]['after_safe']);
    }

    // ---------------------------------------------------------------- helpers

    private function systemActor(): AuditActor
    {
        return new AuditActor('system', null, null, null);
    }

    private function staffUser(): int
    {
        $userId = $this->seedUserFixture('f1b-audit-' . bin2hex(random_bytes(8)) . '@example.com', roleCode: 'staff');
        $this->trackUserId($userId);
        return $userId;
    }

    /** entity_id ngẫu nhiên lớn để truy vấn kiểm tra không lẫn dữ liệu có sẵn (cleanup theo audit id). */
    private function newEntityId(): int
    {
        return random_int(2_000_000_000, 4_000_000_000);
    }

    /**
     * Lấy audit id của INSERT vừa chạy trên chính connection test (phải gọi ngay sau record()),
     * commit; commit đã xác nhận ⇒ track id NGAY (dòng đó do test tạo, phải được dọn kể cả khi
     * assertion readback phía sau fail), rồi mới đọc lại để kiểm ownership.
     * Commit lỗi hoặc không xác nhận (kết quả không xác định): không track, không đoán cleanup.
     */
    private function commitAndTrackAudit(int $entityId): void
    {
        $auditId = (int) $this->pdo->lastInsertId();
        $this->assertGreaterThan(0, $auditId, 'Không lấy được audit id của INSERT vừa chạy.');
        $this->assertTrue($this->pdo->commit(), 'Commit không xác nhận thành công; không track audit id.');
        $this->auditIds[] = $auditId;

        $stmt = $this->authPdo()->prepare('SELECT entity_type, entity_id FROM audit_logs WHERE id = ?');
        $stmt->execute([$auditId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "audit_logs.id={$auditId} không tồn tại sau commit.");
        $this->assertSame([self::ENTITY, $entityId], [$row['entity_type'], (int) $row['entity_id']], 'Audit id không thuộc test.');
    }

    /** @return list<array<string,mixed>> */
    private function auditRows(int $entityId): array
    {
        $stmt = $this->authPdo()->prepare('SELECT * FROM audit_logs WHERE entity_type = ? AND entity_id = ? ORDER BY id');
        $stmt->execute([self::ENTITY, $entityId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function dbNow(): string
    {
        return (string) $this->authPdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
    }

    private function dsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT')
        );
    }

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['audit_logs', 'roles', 'users', 'user_roles', 'user_sessions'] as $table) {
            $counts[$table] = (int) $this->authPdo()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }
        return $counts;
    }
}
