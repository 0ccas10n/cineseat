<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Core\Database;
use App\Database\PdoConnection;
use App\Legacy\Models\SeatHold;
use App\Legacy\Models\Showtime;
use App\Legacy\Models\ShowtimeSeat;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyException;
use App\Services\IdempotencyService;
use App\Services\StaleIdempotencyLease;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\LegacyHttpDispatch;
use Illuminate\Database\Connection;
use Illuminate\Database\LostConnectionException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Integration test cho IdempotencyService (F1a S2, docs/plans/2026-11-04-f1a-idempotency-lease.md)
 * trên MySQL verify cô lập, một connection. Fixture/cleanup: HoldFixtureTrait — key thuộc
 * actor scope `session:<id>` của session do test tạo nên được dọn theo session đó.
 *
 * @group integration
 */
final class IdempotencyServiceTest extends TestCase
{
    use HoldFixtureTrait;
    use LegacyHttpDispatch;

    private const ROUTE = 'POST /api/holds';
    /** Câu IODKU của claim(). */
    private const IODKU = '/ON DUPLICATE KEY UPDATE/';
    /** Câu UPDATE của fail(). */
    private const FAIL_SQL = "/SET\\s+status\\s*=\\s*'failed'/";

    /** Câu UPDATE của complete(). */
    private const COMPLETE_SQL = "/SET\\s+status\\s*=\\s*'completed'/";

    private IdempotencyService $service;
    private Connection $db;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->db = LaravelConnection::on($this->pdo);
        $this->service = new IdempotencyService($this->db);
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('IdempotencyServiceTest');
    }

    public function testFirstClaimCreatesProcessingRowWithLease(): void
    {
        $sessionId = $this->makeSession();
        $key = 'claim-first-' . bin2hex(random_bytes(4));
        $requestHash = hash('sha256', 'payload-first', true);

        $claim = $this->service->claim(IdempotencyService::sessionScope($sessionId), self::ROUTE, $key, $requestHash);

        $this->assertSame(IdempotencyClaim::CLAIMED, $claim->outcome);
        $this->assertGreaterThan(0, $claim->id);
        $this->assertSame(16, strlen((string) $claim->leaseToken));

        $row = $this->keyRow((int) $claim->id);
        $this->assertSame('processing', $row['status']);
        $this->assertSame($claim->leaseToken, $row['lease_token']);
        $this->assertSame(hash('sha256', 'session:' . $sessionId, true), $row['actor_scope_hash']);
        $this->assertSame(self::ROUTE, $row['route']);
        $this->assertSame(hash('sha256', $key, true), $row['key_hash']);
        $this->assertSame($requestHash, $row['request_hash']);
        $this->assertNull($row['resource_type']);
        $this->assertNull($row['resource_id']);
        $this->assertNull($row['http_status']);
        // lease = DB now + 30 s, TTL = DB now + 24 h (đo bằng đồng hồ DB, cho lệch tới 1 s).
        $this->assertGreaterThanOrEqual(29_000_000, (int) $row['lease_us']);
        $this->assertLessThanOrEqual(31_000_000, (int) $row['lease_us']);
        $this->assertGreaterThanOrEqual(86_399_000_000, (int) $row['ttl_us']);
        $this->assertLessThanOrEqual(86_401_000_000, (int) $row['ttl_us']);
    }

    /** D7 r3: deadlock trong claim tx không retry, rollback đúng một lần, không để tx mở, không tạo hàng. */
    public function testClaimDeadlockIsNotRetried(): void
    {
        $sessionId = $this->makeSession();
        $scope = IdempotencyService::sessionScope($sessionId);
        $fault = $this->faultPdo();
        $service = new IdempotencyService(LaravelConnection::on($fault));
        $fault->failExecute(self::IODKU, 1, 1213);

        try {
            $service->claim($scope, self::ROUTE, 'claim-deadlock-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
            $this->fail('claim phải ném lại PDOException 1213.');
        } catch (PDOException $e) {
            $this->assertSame(1213, $e->errorInfo[1] ?? null, 'Phải là đúng lỗi deadlock đã tiêm.');
        }

        $this->assertSame(1, $fault->executeCount(self::IODKU), 'IODKU chỉ được execute đúng một lần (không retry).');
        $this->assertSame(1, $fault->rollbackCallCount(), 'claim phải rollback đúng một lần khi work ném lỗi.');
        $this->assertFalse($fault->inTransaction(), 'Connection không được còn transaction mở.');
        $this->assertSame(0, $this->keyCountForScope($scope), 'Không được tạo hàng idempotency.');
    }

    /** D7 r3: lock wait timeout (1205) cũng không retry, rollback đúng một lần, không để tx mở, không tạo hàng. */
    public function testClaimLockWaitTimeoutIsNotRetried(): void
    {
        $sessionId = $this->makeSession();
        $scope = IdempotencyService::sessionScope($sessionId);
        $fault = $this->faultPdo();
        $service = new IdempotencyService(LaravelConnection::on($fault));
        $fault->failExecute(self::IODKU, 1, 1205);

        try {
            $service->claim($scope, self::ROUTE, 'claim-lockwait-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
            $this->fail('claim phải ném lại PDOException 1205.');
        } catch (PDOException $e) {
            $this->assertSame(1205, $e->errorInfo[1] ?? null, 'Phải là đúng lỗi lock wait timeout đã tiêm.');
        }

        $this->assertSame(1, $fault->executeCount(self::IODKU), 'IODKU chỉ được execute đúng một lần (không retry).');
        $this->assertSame(1, $fault->rollbackCallCount(), 'claim phải rollback đúng một lần khi work ném lỗi.');
        $this->assertFalse($fault->inTransaction(), 'Connection không được còn transaction mở.');
        $this->assertSame(0, $this->keyCountForScope($scope), 'Không được tạo hàng idempotency.');
    }

    /**
     * D7 r3: deadlock mà server đã tự rollback (connection không còn tx) ⇒ claim KHÔNG gọi rollBack()
     * (tránh "There is no active transaction" che lỗi gốc), ném lại đúng lỗi 1213.
     */
    public function testClaimDeadlockAfterServerRollbackDoesNotCallRollback(): void
    {
        $sessionId = $this->makeSession();
        $scope = IdempotencyService::sessionScope($sessionId);
        $fault = $this->faultPdo();
        $connection = LaravelConnection::on($fault);
        $service = new IdempotencyService($connection);
        $fault->failExecute(self::IODKU, 1, 1213, serverRollback: true);

        try {
            $service->claim($scope, self::ROUTE, 'claim-srvrb-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
            $this->fail('claim phải ném lại PDOException 1213.');
        } catch (PDOException $e) {
            $this->assertSame(1213, $e->errorInfo[1] ?? null, 'Phải là đúng lỗi deadlock gốc, không phải lỗi rollback.');
        }

        $this->assertSame(1, $fault->executeCount(self::IODKU), 'IODKU chỉ được execute đúng một lần (không retry).');
        $this->assertSame(0, $fault->rollbackCallCount(), 'Không được gọi rollBack() khi connection đã hết transaction.');
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull($connection->getRawPdo(), 'Connection DB đã tự rollback phải bị bỏ.');
        $this->assertFalse($fault->inTransaction(), 'Connection không được còn transaction mở.');
        $this->assertSame(0, $this->keyCountForScope($scope), 'Không được tạo hàng idempotency.');
    }

    /**
     * Helper claim: work ném 1213, rollback cũng lỗi ⇒ IdempotencyException::ROLLBACK_FAILED, previous là lỗi
     * rollback, context giữ lỗi work gốc. Không retry, không nuốt lỗi, không để tx mở, không tạo key.
     */
    public function testRollbackFailureIsReportedNotSwallowed(): void
    {
        $sessionId = $this->makeSession();
        $scope = IdempotencyService::sessionScope($sessionId);
        $fault = $this->faultPdo();
        $service = new IdempotencyService(LaravelConnection::on($fault));
        $fault->failExecute(self::IODKU, 1, 1213);
        $fault->failNextRollback();

        $error = null;
        try {
            $service->claim($scope, self::ROUTE, 'claim-rbfail-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
        } catch (Throwable $caught) {
            $error = $caught;
        }

        $this->assertNotNull($error, 'claim phải ném lỗi khi rollback thất bại.');
        // So tên class dạng chuỗi: không autoload, nên khi class chưa tồn tại đây là failure, không phải error.
        $this->assertSame(
            IdempotencyException::class,
            $error::class,
            'Lỗi rollback phải được báo bằng IdempotencyException, không để lỗi rollback thay lỗi gốc.'
        );
        $this->assertSame(IdempotencyException::ROLLBACK_FAILED, $error->reason());
        $previous = $error->getPrevious();
        $this->assertInstanceOf(PDOException::class, $previous, 'previous phải là lỗi rollback.');
        $this->assertSame(2013, $previous->errorInfo[1] ?? null, 'previous phải đúng lỗi rollback đã tiêm.');
        $context = $error->context();
        $this->assertSame(PDOException::class, $context['original_class'] ?? null, 'context phải giữ class lỗi work gốc.');
        $this->assertSame(1213, $context['original_error_info'][1] ?? null, 'context phải giữ errorInfo lỗi work gốc.');

        $this->assertSame(1, $fault->executeCount(self::IODKU), 'IODKU chỉ được execute đúng một lần (không retry).');
        $this->assertSame(1, $fault->rollbackCallCount(), 'claim phải gọi rollBack() đúng một lần.');
        $this->assertFalse($fault->inTransaction(), 'Connection không được còn transaction mở.');
        $this->assertSame(0, $this->keyCountForScope($scope), 'Không được tạo hàng idempotency.');
    }

    /**
     * Helper claim: commit ném lỗi ⇒ IdempotencyException::COMMIT_OUTCOME_UNKNOWN (không phải
     * ROLLBACK_FAILED), không rollback thêm, không retry. Seam đã rollback thật nên không có hàng.
     */
    public function testClaimCommitFailureIsOutcomeUnknown(): void
    {
        foreach (['rollback_then_throw'] as $mode) {
            $sessionId = $this->makeSession();
            $scope = IdempotencyService::sessionScope($sessionId);
            $fault = $this->faultPdo();
            $service = new IdempotencyService(LaravelConnection::on($fault));
            $fault->failNextCommit($mode);

            $error = $this->caught(fn () => $service->claim($scope, self::ROUTE, 'claim-cmt-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true)));

            $this->assertNotNull($error, "[{$mode}] claim phải báo lỗi khi commit không xác nhận được.");
            $this->assertSame(IdempotencyException::class, $error::class, "[{$mode}] " . $error->getMessage());
            $this->assertSame(IdempotencyException::COMMIT_OUTCOME_UNKNOWN, $error->reason(), "[{$mode}]");
            $this->assertSame(1, $fault->executeCount(self::IODKU), "[{$mode}] IODKU đúng một lần (không retry).");
            $this->assertSame(0, $fault->rollbackCallCount(), "[{$mode}] Không rollback thêm sau khi đã gửi commit.");
            $this->assertFalse($fault->inTransaction(), "[{$mode}]");
            $this->assertSame(0, $this->keyCountForScope($scope), "[{$mode}] Commit chưa ghi ⇒ không có hàng.");
        }
    }

    /**
     * Mất ACK commit của claim: báo COMMIT_OUTCOME_UNKNOWN dù hàng đã ghi; claim lại (connection thường) trước
     * hạn lease ⇒ in_progress, token trong DB vẫn là token của lần claim đã mất ACK.
     */
    public function testClaimLostCommitAckLeavesClaimedRow(): void
    {
        $sessionId = $this->makeSession();
        $scope = IdempotencyService::sessionScope($sessionId);
        $key = 'claim-lostack-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', 'p', true);
        $fault = $this->faultPdo();
        $faultService = new IdempotencyService(LaravelConnection::on($fault));
        $fault->failNextCommit('commit_then_throw');

        $error = $this->caught(fn () => $faultService->claim($scope, self::ROUTE, $key, $hash));

        $this->assertInstanceOf(IdempotencyException::class, $error);
        $this->assertSame(IdempotencyException::COMMIT_OUTCOME_UNKNOWN, $error->reason());
        $this->assertSame(0, $fault->rollbackCallCount());
        $this->assertFalse($fault->inTransaction());
        $rows = $this->keyRowsForScope($scope);
        $this->assertCount(1, $rows, 'Commit thật đã ghi hàng claim.');
        $this->assertSame('processing', $rows[0]['status']);
        $this->assertSame(16, strlen((string) $rows[0]['lease_token']));
        $this->assertGreaterThan(0, (int) $rows[0]['lease_live'], 'Lease còn hạn.');

        $again = $this->service->claim($scope, self::ROUTE, $key, $hash);

        $this->assertSame(IdempotencyClaim::IN_PROGRESS, $again->outcome);
        $this->assertNull($again->leaseToken);
        $this->assertSame($rows[0], $this->keyRowsForScope($scope)[0], 'in_progress không ghi hàng.');
    }

    /** claim tự sở hữu transaction ngắn: caller đang mở tx ⇒ LogicException trước khi chạm DB, tx caller giữ nguyên. */
    public function testClaimInsideCallerTransactionIsRejected(): void
    {
        $sessionId = $this->makeSession();
        $scope = IdempotencyService::sessionScope($sessionId);
        $fault = $this->faultPdo();
        $service = new IdempotencyService(LaravelConnection::on($fault));
        $fault->beginTransaction();

        $error = $this->caught(fn () => $service->claim($scope, self::ROUTE, 'claim-callertx-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true)));

        $this->assertNotNull($error);
        $this->assertSame(\LogicException::class, $error::class, $error->getMessage());
        $this->assertSame(0, $fault->executeCount(self::IODKU), 'Không được chạy IODKU trong tx của caller.');
        $this->assertSame(0, $fault->rollbackCallCount(), 'Không được đụng tx của caller.');
        $this->assertTrue($fault->inTransaction(), 'Tx của caller vẫn mở.');
        $this->assertTrue($fault->rollBack());
        $this->assertSame(0, $this->keyCountForScope($scope));
    }

    /** Cùng key, khác request hash ⇒ conflict; hàng không đổi. */
    public function testSameKeyDifferentHashIsConflict(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $key = 'claim-conflict-' . bin2hex(random_bytes(4));
        $first = $this->service->claim($scope, self::ROUTE, $key, hash('sha256', 'A', true));
        $before = $this->idempotencyRow((int) $first->id);

        $second = $this->service->claim($scope, self::ROUTE, $key, hash('sha256', 'B', true));

        $this->assertSame(IdempotencyClaim::CONFLICT, $second->outcome);
        $this->assertNull($second->id);
        $this->assertNull($second->leaseToken);
        $this->assertSame($before, $this->idempotencyRow((int) $first->id), 'conflict không ghi hàng.');
    }

    /** Cùng key + cùng hash khi lease còn hạn ⇒ in_progress; token trong DB vẫn là token đầu. */
    public function testInProgressBeforeLeaseExpiryIs409(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $key = 'claim-inprog-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', 'same', true);
        $first = $this->service->claim($scope, self::ROUTE, $key, $hash);
        $before = $this->idempotencyRow((int) $first->id);

        $second = $this->service->claim($scope, self::ROUTE, $key, $hash);

        $this->assertSame(IdempotencyClaim::IN_PROGRESS, $second->outcome);
        $this->assertNull($second->leaseToken);
        $this->assertSame($first->leaseToken, $this->idempotencyRow((int) $first->id)['lease_token']);
        $this->assertSame($before, $this->idempotencyRow((int) $first->id), 'in_progress không ghi hàng.');
    }

    /** complete trong tx rồi commit ⇒ claim lại cùng hash là replay; replay không ghi (updated_at không đổi). */
    public function testCompletedSameHashReplays(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $key = 'claim-replay-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', 'same', true);
        $claim = $this->service->claim($scope, self::ROUTE, $key, $hash);

        $this->pdo->beginTransaction();
        $this->service->complete($this->db, (int) $claim->id, (string) $claim->leaseToken, 'seat_hold', 77, 201);
        $this->assertTrue($this->pdo->commit());
        $completed = $this->idempotencyRow((int) $claim->id);
        $this->assertSame('completed', $completed['status']);
        $this->assertNull($completed['lease_token']);
        $this->assertSame('seat_hold', $completed['resource_type']);
        $this->assertSame(77, (int) $completed['resource_id']);
        $this->assertSame(201, (int) $completed['http_status']);

        $replay = $this->service->claim($scope, self::ROUTE, $key, $hash);

        $this->assertSame(IdempotencyClaim::REPLAY, $replay->outcome);
        $this->assertSame('seat_hold', $replay->resourceType);
        $this->assertSame(77, $replay->resourceId);
        $this->assertSame(201, $replay->httpStatus);
        $this->assertNull($replay->leaseToken);
        $this->assertSame($completed, $this->idempotencyRow((int) $claim->id), 'replay không ghi hàng (updated_at giữ nguyên).');
    }

    /** complete chỉ chạy trong tx đang mở của đúng connection service; sai ⇒ LogicException, hàng không đổi. */
    public function testCompleteRequiresOpenTransactionOnSameConnection(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $claim = $this->service->claim($scope, self::ROUTE, 'complete-guard-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
        $before = $this->idempotencyRow((int) $claim->id);

        $noTx = $this->caught(fn () => $this->service->complete($this->db, (int) $claim->id, (string) $claim->leaseToken, 'seat_hold', 1, 201));
        $this->assertNotNull($noTx, 'complete ngoài transaction phải bị từ chối.');
        $this->assertSame(\LogicException::class, $noTx::class, $noTx->getMessage());
        $this->assertSame($before, $this->idempotencyRow((int) $claim->id));

        $other = $this->faultPdo();
        $other->beginTransaction();
        $otherDb = LaravelConnection::on($other);
        $wrongConnection = $this->caught(fn () => $this->service->complete($otherDb, (int) $claim->id, (string) $claim->leaseToken, 'seat_hold', 1, 201));
        $this->assertTrue($other->rollBack());
        $this->assertNotNull($wrongConnection, 'complete với connection khác phải bị từ chối.');
        $this->assertSame(\LogicException::class, $wrongConnection::class, $wrongConnection->getMessage());
        $this->assertSame($before, $this->idempotencyRow((int) $claim->id));
    }

    /**
     * Crash trước business commit: hold + ghế thật + complete trong tx rồi rollback ⇒ inventory như cũ, key
     * vẫn processing với token1; claim trước hạn ⇒ in_progress; sau hạn ⇒ takeover cùng id, token2 ≠ token1.
     */
    public function testCrashBeforeBusinessCommitAllowsTakeoverOnlyAfterLease(): void
    {
        $fx = $this->makeFixture();
        $sessionId = $this->makeSession();
        $scope = IdempotencyService::sessionScope($sessionId);
        $key = 'crash-takeover-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', 'p', true);
        $before = $this->inventorySnapshot($fx['showtimeId']);
        $claim = $this->service->claim($scope, self::ROUTE, $key, $hash);

        $this->pdo->beginTransaction();
        $holdId = $this->businessWriteWithRealHold($claim, $sessionId, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']), 'Hold tồn tại trong tx.');
        $this->assertSame('held', $this->seat($fx['showtimeId'], $fx['seats'][1])['status']);
        $this->assertSame((string) $holdId, (string) $this->seat($fx['showtimeId'], $fx['seats'][0])['hold_id']);
        $this->assertTrue($this->pdo->rollBack(), 'Crash trước commit.');

        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
        $row = $this->idempotencyRow((int) $claim->id);
        $this->assertSame('processing', $row['status']);
        $this->assertSame($claim->leaseToken, $row['lease_token']);
        $this->assertNull($row['resource_id']);
        $this->assertNull($row['http_status']);

        $this->assertSame(IdempotencyClaim::IN_PROGRESS, $this->service->claim($scope, self::ROUTE, $key, $hash)->outcome);

        $this->forceLeaseExpired((int) $claim->id);
        $takeover = $this->service->claim($scope, self::ROUTE, $key, $hash);

        $this->assertSame(IdempotencyClaim::CLAIMED, $takeover->outcome);
        $this->assertSame($claim->id, $takeover->id);
        $this->assertSame(16, strlen((string) $takeover->leaseToken));
        $this->assertNotSame($claim->leaseToken, $takeover->leaseToken);
        $after = $this->keyRow((int) $claim->id);
        $this->assertSame('processing', $after['status']);
        $this->assertSame($takeover->leaseToken, $after['lease_token']);
        $this->assertGreaterThanOrEqual(29_000_000, (int) $after['lease_us'], 'Takeover cấp lease mới 30 s.');
        $this->assertSame($row['expires_at'], $after['expires_at'], 'Takeover không đổi TTL 24 h.');
        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
    }

    /** Lỗi xảy ra SAU complete trong cùng business tx ⇒ rollback cả resource lẫn completion. */
    public function testCompletionRollsBackWithBusinessTx(): void
    {
        $fx = $this->makeFixture();
        $sessionId = $this->makeSession();
        $scope = IdempotencyService::sessionScope($sessionId);
        $before = $this->inventorySnapshot($fx['showtimeId']);
        $claim = $this->service->claim($scope, self::ROUTE, 'complete-rb-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));

        $this->pdo->beginTransaction();
        $error = $this->caught(function () use ($claim, $sessionId, $fx): void {
            $this->businessWriteWithRealHold($claim, $sessionId, $fx['showtimeId'], [$fx['seats'][2], $fx['seats'][3]]);
            $this->assertSame('completed', $this->idempotencyRow((int) $claim->id)['status'], 'Trong tx đã thấy completed.');
            throw new \RuntimeException('after complete');
        });
        $this->assertSame('after complete', $error?->getMessage());
        $this->assertTrue($this->pdo->rollBack());

        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
        $row = $this->idempotencyRow((int) $claim->id);
        $this->assertSame('processing', $row['status']);
        $this->assertSame($claim->leaseToken, $row['lease_token']);
        $this->assertNull($row['resource_id']);
        $this->assertNull($row['resource_type']);
        $this->assertNull($row['http_status']);
    }

    /** D3: key đã qua expires_at ⇒ reset thành claim mới (hash mới, resource/http NULL, token + lease + TTL mới). */
    public function testExpiredKeyIsResetAsNewClaim(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $key = 'expired-reset-' . bin2hex(random_bytes(4));
        $claim = $this->service->claim($scope, self::ROUTE, $key, hash('sha256', 'A', true));
        $this->pdo->beginTransaction();
        $this->service->complete($this->db, (int) $claim->id, (string) $claim->leaseToken, 'seat_hold', 5, 201);
        $this->assertTrue($this->pdo->commit());
        $this->forceKeyExpired((int) $claim->id);
        $newHash = hash('sha256', 'B', true);

        $reset = $this->service->claim($scope, self::ROUTE, $key, $newHash);

        $this->assertSame(IdempotencyClaim::CLAIMED, $reset->outcome);
        $this->assertSame($claim->id, $reset->id);
        $this->assertSame(16, strlen((string) $reset->leaseToken));
        $row = $this->keyRow((int) $claim->id);
        $this->assertSame('processing', $row['status']);
        $this->assertSame($newHash, $row['request_hash']);
        $this->assertSame($reset->leaseToken, $row['lease_token']);
        $this->assertNull($row['resource_type']);
        $this->assertNull($row['resource_id']);
        $this->assertNull($row['http_status']);
        $this->assertGreaterThanOrEqual(29_000_000, (int) $row['lease_us']);
        $this->assertGreaterThanOrEqual(86_399_000_000, (int) $row['ttl_us']);
    }

    /** Key sai dạng hoặc request hash không phải 32 byte ⇒ InvalidArgumentException trước khi chạm DB. */
    public function testInvalidKeyRejectedBeforeDb(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $fault = $this->faultPdo();
        $service = new IdempotencyService(LaravelConnection::on($fault));
        $total = fn (): int => (int) $this->pdo->query('SELECT COUNT(*) FROM idempotency_keys')->fetchColumn();
        $before = $total();
        $cases = [
            ['short', hash('sha256', 'p', true)],
            [str_repeat('a', 129), hash('sha256', 'p', true)],
            ['bad key!', hash('sha256', 'p', true)],
            ["valid-key-1\n", hash('sha256', 'p', true)],
            ['valid-key-ok', 'not-32-bytes'],
        ];

        foreach ($cases as [$key, $hash]) {
            $error = $this->caught(fn () => $service->claim($scope, self::ROUTE, $key, $hash));
            $this->assertNotNull($error, 'Phải từ chối: ' . json_encode($key));
            $this->assertSame(\InvalidArgumentException::class, $error::class, $error->getMessage());
        }

        $this->assertSame(0, $fault->executeCount('/./'), 'Không câu lệnh nào được gửi tới DB.');
        $this->assertSame($before, $total());
        // Biên hợp lệ 8 và 128 ký tự vẫn claim được.
        foreach (['abcd-_89', str_repeat('Z', 128)] as $key) {
            $this->assertSame(IdempotencyClaim::CLAIMED, $this->service->claim($scope, self::ROUTE, $key, hash('sha256', 'p', true))->outcome);
        }
    }

    /** D2: fail(4xx) ⇒ failed + nhả lease; claim lại cùng hash ⇒ claimed cùng id, token mới; khác hash ⇒ conflict. */
    public function testFailReleasesKeyForReclaim(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $key = 'fail-reclaim-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', 'p', true);
        $claim = $this->service->claim($scope, self::ROUTE, $key, $hash);

        $this->service->fail((int) $claim->id, (string) $claim->leaseToken, 409);

        $this->assertFalse($this->pdo->inTransaction());
        $failed = $this->idempotencyRow((int) $claim->id);
        $this->assertSame('failed', $failed['status']);
        $this->assertSame(409, (int) $failed['http_status']);
        $this->assertNull($failed['lease_token']);
        $this->assertNull($failed['resource_id']);

        $this->assertSame(IdempotencyClaim::CONFLICT, $this->service->claim($scope, self::ROUTE, $key, hash('sha256', 'other', true))->outcome);
        $this->assertSame($failed, $this->idempotencyRow((int) $claim->id), 'conflict trên hàng failed không ghi.');

        $again = $this->service->claim($scope, self::ROUTE, $key, $hash);

        $this->assertSame(IdempotencyClaim::CLAIMED, $again->outcome);
        $this->assertSame($claim->id, $again->id);
        $this->assertNotSame($claim->leaseToken, $again->leaseToken);
        $row = $this->keyRow((int) $claim->id);
        $this->assertSame('processing', $row['status']);
        $this->assertSame($again->leaseToken, $row['lease_token']);
        $this->assertNull($row['http_status']);
        $this->assertGreaterThanOrEqual(29_000_000, (int) $row['lease_us']);
        $this->assertSame($failed['expires_at'], $row['expires_at'], 'Claim lại không đổi TTL.');
    }

    /** fail chỉ nhận 400–499: 5xx/2xx ⇒ InvalidArgumentException trước khi chạm DB, hàng không đổi. */
    public function testFailRejectsNonClientStatus(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $claim = $this->service->claim($scope, self::ROUTE, 'fail-5xx-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
        $before = $this->idempotencyRow((int) $claim->id);

        foreach ([503, 500, 399, 201] as $status) {
            $error = $this->caught(fn () => $this->service->fail((int) $claim->id, (string) $claim->leaseToken, $status));
            $this->assertNotNull($error, "fail({$status}) phải bị từ chối.");
            $this->assertSame(\InvalidArgumentException::class, $error::class, $error->getMessage());
            $this->assertSame($before, $this->idempotencyRow((int) $claim->id));
        }
    }

    /** Fencing: chủ cũ (token1) sau khi bị tiếp quản không complete/fail được; hàng vẫn processing/token2. */
    public function testStaleTokenCannotCompleteOrFail(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $key = 'stale-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', 'p', true);
        $first = $this->service->claim($scope, self::ROUTE, $key, $hash);
        $this->forceLeaseExpired((int) $first->id);
        $second = $this->service->claim($scope, self::ROUTE, $key, $hash);
        $this->assertSame(IdempotencyClaim::CLAIMED, $second->outcome);
        $before = $this->idempotencyRow((int) $first->id);

        $this->pdo->beginTransaction();
        $completeError = $this->caught(fn () => $this->service->complete($this->db, (int) $first->id, (string) $first->leaseToken, 'seat_hold', 9, 201));
        $this->assertTrue($this->pdo->rollBack());
        $this->assertInstanceOf(StaleIdempotencyLease::class, $completeError);

        $failError = $this->caught(fn () => $this->service->fail((int) $first->id, (string) $first->leaseToken, 409));
        $this->assertNotNull($failError, 'fail bằng token cũ phải bị từ chối.');
        $this->assertSame(StaleIdempotencyLease::class, $failError::class, $failError->getMessage());
        $this->assertFalse($this->pdo->inTransaction());

        $this->assertSame($before, $this->idempotencyRow((int) $first->id));
        $this->assertSame('processing', $before['status']);
        $this->assertSame($second->leaseToken, $before['lease_token']);
    }

    /** D7 r3: deadlock trong fail tx không retry, rollback đúng một lần; hàng vẫn processing với token cũ. */
    public function testFailDeadlockIsNotRetried(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $claim = $this->service->claim($scope, self::ROUTE, 'fail-deadlock-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
        $before = $this->idempotencyRow((int) $claim->id);
        $fault = $this->faultPdo();
        $faultService = new IdempotencyService(LaravelConnection::on($fault));
        $fault->failExecute(self::FAIL_SQL, 1, 1213);

        $error = $this->caught(fn () => $faultService->fail((int) $claim->id, (string) $claim->leaseToken, 409));

        $this->assertInstanceOf(PDOException::class, $error);
        $this->assertSame(1213, $error->errorInfo[1] ?? null);
        $this->assertSame(1, $fault->executeCount(self::FAIL_SQL), 'UPDATE failed đúng một lần (không retry).');
        $this->assertSame(1, $fault->rollbackCallCount());
        $this->assertFalse($fault->inTransaction());
        $this->assertSame($before, $this->idempotencyRow((int) $claim->id));
        $this->assertSame($claim->leaseToken, $before['lease_token']);
        $this->assertNull($before['http_status']);
    }

    /** Helper fail: commit không xác nhận ⇒ COMMIT_OUTCOME_UNKNOWN; seam đã rollback ⇒ hàng vẫn processing, token cũ. */
    public function testFailCommitFailureIsOutcomeUnknown(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $claim = $this->service->claim($scope, self::ROUTE, 'fail-commit-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
        $before = $this->idempotencyRow((int) $claim->id);
        $fault = $this->faultPdo();
        $faultService = new IdempotencyService(LaravelConnection::on($fault));
        $fault->failNextCommit('rollback_then_throw');

        $error = $this->caught(fn () => $faultService->fail((int) $claim->id, (string) $claim->leaseToken, 409));

        $this->assertInstanceOf(IdempotencyException::class, $error);
        $this->assertSame(IdempotencyException::COMMIT_OUTCOME_UNKNOWN, $error->reason());
        $this->assertSame(1, $fault->executeCount(self::FAIL_SQL));
        $this->assertSame(0, $fault->rollbackCallCount());
        $this->assertFalse($fault->inTransaction());
        $this->assertSame($before, $this->idempotencyRow((int) $claim->id));
        $this->assertSame('processing', $before['status']);
    }

    /** A5: lease đã hết hạn nhưng chưa ai tiếp quản ⇒ chủ cũ vẫn hoàn tất được. */
    public function testExpiredLeaseNotTakenOverCanStillComplete(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $claim = $this->service->claim($scope, self::ROUTE, 'late-complete-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
        $this->forceLeaseExpired((int) $claim->id);

        $this->pdo->beginTransaction();
        $this->service->complete($this->db, (int) $claim->id, (string) $claim->leaseToken, 'seat_hold', 3, 201);
        $this->assertTrue($this->pdo->commit());

        $this->assertSame('completed', $this->idempotencyRow((int) $claim->id)['status']);
    }

    /** B5: commit ném khi transaction còn mở ⇒ không còn hàng chưa commit, connection bị bỏ, level 0. */
    public function testCommitFailureWithOpenTransactionDropsConnection(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $fault = $this->faultPdo();
        $connection = LaravelConnection::on($fault);
        $service = new IdempotencyService($connection);
        $fault->failNextCommit('throw_keep_open');

        $error = $this->caught(fn () => $service->claim($scope, self::ROUTE, 'claim-keepopen-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true)));

        $this->assertInstanceOf(IdempotencyException::class, $error);
        $this->assertSame(IdempotencyException::COMMIT_OUTCOME_UNKNOWN, $error->reason());
        $this->assertFalse($fault->inTransaction());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull($connection->getRawPdo(), 'Connection hỏng phải bị bỏ.');
        $this->assertSame(0, $this->keyCountForScope($scope));
    }

    /** BEGIN gặp mất kết nối ⇒ Laravel nối PDO khác (không có READ COMMITTED) ⇒ lỗi, không chạy câu ghi. */
    public function testBeginReconnectingToAnotherPdoIsRejected(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $fault = $this->faultPdo();
        $connection = LaravelConnection::on($fault);
        $service = new IdempotencyService($connection);
        $fault->failNextBegin('MySQL server has gone away', 2006);

        $error = $this->caught(fn () => $service->claim($scope, self::ROUTE, 'claim-begin-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true)));

        $this->assertNotNull($error);
        $this->assertStringContainsString('BEGIN không mở đúng một transaction', $error->getMessage());
        $this->assertSame(0, $fault->executeCount(self::IODKU));
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame(0, $this->keyCountForScope($scope));
    }

    /** Transaction mở qua Laravel của caller cũng bị từ chối trước khi chạm DB. */
    public function testClaimInsideLaravelTransactionIsRejected(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $this->db->beginTransaction();
        try {
            $error = $this->caught(fn () => $this->service->claim($scope, self::ROUTE, 'claim-lvtx-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true)));
            $this->assertSame(1, $this->db->transactionLevel(), 'Tx của caller giữ nguyên.');
        } finally {
            $this->db->rollBack();
        }

        $this->assertNotNull($error);
        $this->assertSame(\LogicException::class, $error::class, $error->getMessage());
        $this->assertSame(0, $this->keyCountForScope($scope));
    }

    /** A6/B3: connection mượn mất kết nối đúng tại DML ⇒ ném, không chạy lại câu ghi trên PDO khác. */
    public function testBorrowedConnectionDoesNotReplayWriteAfterLostConnection(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $claim = $this->service->claim($scope, self::ROUTE, 'borrow-lost-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
        $before = $this->idempotencyRow((int) $claim->id);
        $fault = $this->faultPdo();
        $borrowed = PdoConnection::borrow($fault);
        $service = new IdempotencyService($borrowed);
        $fault->failExecute(self::COMPLETE_SQL, 1, 2006, message: 'MySQL server has gone away');
        $fault->beginTransaction();

        $error = $this->caught(fn () => $service->complete($borrowed, (int) $claim->id, (string) $claim->leaseToken, 'seat_hold', 4, 201));

        $this->assertInstanceOf(LostConnectionException::class, $error);
        $this->assertSame(1, $fault->executeCount(self::COMPLETE_SQL), 'Câu ghi chỉ chạy một lần.');
        $this->assertSame($fault, $borrowed->getRawPdo(), 'Không được đổi sang PDO khác.');
        $this->assertTrue($fault->rollBack());
        $this->assertSame($before, $this->idempotencyRow((int) $claim->id));
    }

    /** Lỗi truy vấn ra khỏi service là lỗi driver: message không mang SQL và binding (token, hash). */
    public function testQueryFailuresSurfaceAsDriverExceptions(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $claim = $this->service->claim($scope, self::ROUTE, 'driver-err-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true));
        $fault = $this->faultPdo();
        $connection = LaravelConnection::on($fault);
        $service = new IdempotencyService($connection);
        $fault->failExecute(self::COMPLETE_SQL, 1, 1205);
        $fault->failExecute(self::IODKU, 1, 1205);

        $fault->beginTransaction();
        $complete = $this->caught(fn () => $service->complete($connection, (int) $claim->id, (string) $claim->leaseToken, 'seat_hold', 8, 201));
        $this->assertTrue($fault->rollBack());
        $claimError = $this->caught(fn () => $service->claim($scope, self::ROUTE, 'driver-err-' . bin2hex(random_bytes(4)), hash('sha256', 'p', true)));

        foreach (['complete' => $complete, 'claim' => $claimError] as $operation => $error) {
            $this->assertNotNull($error, $operation);
            $this->assertSame(PDOException::class, $error::class, $operation);
            $this->assertSame(1205, $error->errorInfo[1] ?? null, $operation);
            $this->assertStringNotContainsString('idempotency_keys', $error->getMessage(), $operation);
        }
    }

    /** Byte khó (NUL, nháy, gạch chéo, UTF-8 sai) đi nguyên qua native prepare của app và PDO cũ giả lập. */
    public function testBinaryBindingsRoundTripOnAppAndLegacyPdo(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $key = 'binary-' . bin2hex(random_bytes(4));
        $hash = str_repeat("\x00'\\\"\x1a\xff\xc3\x28", 4);
        $token = str_repeat("\x00'\\\"", 4);
        $this->assertSame([32, 16], [strlen($hash), strlen($token)]);
        $app = $this->bootLegacyApp(null);
        try {
            $connection = $app['db']->connection('mysql');
            $this->assertSame('cinema_booking_test', $connection->selectOne('SELECT DATABASE() AS name')->name);
            $this->assertFalse((bool) $connection->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES));
            $native = new IdempotencyService($connection);
            $claim = $native->claim($scope, self::ROUTE, $key, $hash);
            $this->assertSame($hash, $this->idempotencyRow((int) $claim->id)['request_hash']);
            $this->pdo->prepare('UPDATE idempotency_keys SET lease_token = ? WHERE id = ?')->execute([$token, $claim->id]);

            $legacy = (new Database())->pdo();
            $this->assertSame('cinema_booking_test', (string) $legacy->query('SELECT DATABASE()')->fetchColumn());
            $this->assertTrue((bool) $legacy->getAttribute(PDO::ATTR_EMULATE_PREPARES));
            $borrowed = PdoConnection::borrow($legacy);
            $legacy->beginTransaction();
            (new IdempotencyService($borrowed))->complete($borrowed, (int) $claim->id, $token, 'seat_hold', 6, 201);
            $this->assertTrue($legacy->commit());

            $replay = $native->claim($scope, self::ROUTE, $key, $hash);
        } finally {
            $this->releaseLegacyApp($app);
        }

        $this->assertSame(IdempotencyClaim::REPLAY, $replay->outcome);
        $this->assertSame(6, $replay->resourceId);
    }

    /**
     * Business write thật trong tx đang mở: khóa suất → hold active → gán ghế → complete (câu ghi cuối).
     *
     * @param list<int> $seats
     */
    private function businessWriteWithRealHold(IdempotencyClaim $claim, int $sessionId, int $showtimeId, array $seats): int
    {
        $database = new Database(null, $this->pdo);
        $this->assertNotNull((new Showtime($database))->lockById($showtimeId));
        $now = (string) $this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        $expires = (string) $this->pdo->query('SELECT UTC_TIMESTAMP(6) + INTERVAL 300 SECOND')->fetchColumn();
        $holdId = (new SeatHold($database))->insertActive([
            'publicCode' => bin2hex(random_bytes(24)),
            'sessionId' => $sessionId,
            'showtimeId' => $showtimeId,
            'expiresAt' => $expires,
            'hardExpiresAt' => $expires,
            'now' => $now,
        ]);
        $this->assertGreaterThan(0, $holdId);
        $this->assertSame(count($seats), (new ShowtimeSeat($database))->assignHeld($showtimeId, $seats, $holdId, $expires, $now));
        $this->service->complete($this->db, (int) $claim->id, (string) $claim->leaseToken, 'seat_hold', $holdId, 201);
        return $holdId;
    }

    private function forceKeyExpired(int $id): void
    {
        $this->pdo->prepare('UPDATE idempotency_keys SET expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE id = ?')
            ->execute([$id]);
    }

    private function caught(callable $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $e) {
            return $e;
        }
        return null;
    }

    /** Connection riêng tới cinema_booking_test có tiêm lỗi; cùng credential với connection fixture. */
    private function faultPdo(): FaultInjectingPdo
    {
        $pdo = new FaultInjectingPdo(
            sprintf(
                'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
                getenv('CINEMA_DB_HOST') ?: 'db',
                getenv('CINEMA_DB_PORT') ?: '3306'
            ),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        return $pdo;
    }

    private function keyCountForScope(string $actorScope): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM idempotency_keys WHERE actor_scope_hash = ?');
        $statement->execute([hash('sha256', $actorScope, true)]);
        return (int) $statement->fetchColumn();
    }

    /** @return list<array<string,mixed>> hàng thô của scope + cờ `lease_live` (lease còn hạn theo DB now) */
    private function keyRowsForScope(string $actorScope): array
    {
        $statement = $this->pdo->prepare(
            'SELECT *, TIMESTAMPDIFF(MICROSECOND, UTC_TIMESTAMP(6), lease_until) > 0 AS lease_live
             FROM idempotency_keys WHERE actor_scope_hash = ? ORDER BY id'
        );
        $statement->execute([hash('sha256', $actorScope, true)]);
        return $statement->fetchAll();
    }

    /** Hàng `idempotency_keys` thô + khoảng cách lease/TTL tới DB now (micro giây). */
    private function keyRow(int $id): array
    {
        $statement = $this->pdo->prepare(
            'SELECT *,
                    TIMESTAMPDIFF(MICROSECOND, UTC_TIMESTAMP(6), lease_until) AS lease_us,
                    TIMESTAMPDIFF(MICROSECOND, UTC_TIMESTAMP(6), expires_at) AS ttl_us
             FROM idempotency_keys WHERE id = ?'
        );
        $statement->execute([$id]);
        $row = $statement->fetch();
        $this->assertIsArray($row, "Không thấy idempotency_keys id {$id}.");
        return $row;
    }
}
