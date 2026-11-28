<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Tests\Support\TestDatabase as Database;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyService;
use App\Tests\Support\LaravelConnection;
use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Race/crash test IdempotencyService trên nhiều connection/process MySQL thật (F1a S3,
 * docs/plans/2026-11-04-f1a-idempotency-lease.md).
 *
 * Coordinator (connection fixture) giữ khóa trên hàng `idempotency_keys`, mở barrier cho worker
 * (`tests/Support/idempotency_worker.php`) rồi đọc `performance_schema.data_lock_waits` để thấy
 * worker thật sự chờ đúng khóa đó trước khi nhả. Cleanup fail-closed: chỉ DELETE fixture khi mọi
 * worker đã thoát VÀ connection của nó đã biến mất khỏi server (tx đã kết thúc).
 *
 * @group integration
 */
final class IdempotencyRaceTest extends TestCase
{
    use HoldFixtureTrait;

    private const ROUTE = 'POST /api/holds';

    private IdempotencyService $service;
    private Connection $db;
    private ?string $tmpDir = null;
    /** @var array<string,array{proc:resource,pipes:array,ready:string,result:string,exitCode:?int,connectionId:?int}> */
    private array $procs = [];

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->db = LaravelConnection::on($this->pdo);
        $this->service = new IdempotencyService($this->db);
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->finishWorkers();
        $this->tearDownHoldFixture('IdempotencyRaceTest');
    }

    /**
     * Hai worker claim cùng key khi coordinator đang giữ hàng chèn chưa commit; coordinator rollback ⇒
     * đúng một `claimed`; bên kia `in_progress` hoặc deadlock 1213 ném lên (D7 r3: không retry).
     */
    public function testTwoConcurrentClaimsSameKeyOneWins(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $key = 'race-claim-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', 'race', true);

        $this->pdo->beginTransaction();
        $this->pdo->prepare(
            "INSERT INTO idempotency_keys (actor_scope_hash, route, key_hash, request_hash, status,
                                           lease_until, lease_token, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'processing', UTC_TIMESTAMP(6) + INTERVAL 30 SECOND, ?,
                     UTC_TIMESTAMP(6) + INTERVAL 1 DAY, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)"
        )->execute([hash('sha256', $scope, true), self::ROUTE, hash('sha256', $key, true), $hash, random_bytes(16)]);
        $coordinator = $this->connectionId();

        $this->spawn('a', 'claim', $scope, $key, $hash);
        $this->spawn('b', 'claim', $scope, $key, $hash);
        $ids = $this->waitForReady();
        $this->openBarrier();
        $this->assertTrue(
            $this->waitForKeyWaits($ids, $coordinator),
            'Chưa thấy đủ 2 worker chờ khóa idempotency_keys của coordinator; không suy diễn race khi chưa có tranh chấp thật.'
        );
        $this->assertTrue($this->pdo->rollBack());

        $outcomes = $this->collect();
        $claimed = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === IdempotencyClaim::CLAIMED));
        $others = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] !== IdempotencyClaim::CLAIMED));
        $this->assertCount(1, $claimed, 'Đúng một worker claim được: ' . json_encode($outcomes));
        $this->assertCount(1, $others);
        $loser = $others[0];
        $this->assertTrue(
            $loser['outcome'] === IdempotencyClaim::IN_PROGRESS
                || ($loser['outcome'] === 'exception' && $loser['driverCode'] === 1213),
            'Bên thua phải là in_progress hoặc deadlock 1213: ' . json_encode($loser)
        );
        fwrite(STDERR, '[IdempotencyRaceTest] nhánh bên thua: ' . $loser['outcome']
            . ($loser['outcome'] === 'exception' ? ' ' . $loser['driverCode'] : '') . "\n");

        $statement = $this->pdo->prepare('SELECT id, status, lease_token FROM idempotency_keys WHERE actor_scope_hash = ?');
        $statement->execute([hash('sha256', $scope, true)]);
        $rows = $statement->fetchAll();
        $this->assertCount(1, $rows, 'DB đúng một hàng key.');
        $this->assertSame('processing', $rows[0]['status']);
        $this->assertSame($claimed[0]['id'], (int) $rows[0]['id']);
        $this->assertSame($claimed[0]['leaseTokenHex'], bin2hex((string) $rows[0]['lease_token']));
    }

    /**
     * Chủ cũ A đang complete (giữ X-lock hàng key, chưa commit) khi B tiếp quản key đã hết lease:
     * B phải chờ khóa, rồi thấy `completed` ⇒ replay, không tạo claim thứ hai.
     */
    public function testTakeoverBlocksOnInFlightCompletionThenReplays(): void
    {
        $scope = IdempotencyService::sessionScope($this->makeSession());
        $key = 'race-takeover-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', 'takeover', true);
        $claim = $this->service->claim($scope, self::ROUTE, $key, $hash);
        $this->forceLeaseExpired((int) $claim->id);

        $this->pdo->beginTransaction();
        $this->service->complete($this->db, (int) $claim->id, (string) $claim->leaseToken, 'seat_hold', 55, 201);
        $holder = $this->connectionId();

        $this->spawn('b', 'claim', $scope, $key, $hash);
        $ids = $this->waitForReady();
        $this->openBarrier();
        $this->assertTrue($this->waitForKeyWaits($ids, $holder), 'Chưa thấy B chờ khóa hàng key của A.');
        $this->assertTrue($this->pdo->commit());

        $outcome = $this->collect()['b'];
        $this->assertSame(IdempotencyClaim::REPLAY, $outcome['outcome'], json_encode($outcome));
        $this->assertSame('seat_hold', $outcome['resourceType']);
        $this->assertSame(55, $outcome['resourceId']);
        $this->assertSame(201, $outcome['httpStatus']);
        $statement = $this->pdo->prepare('SELECT status, lease_token, resource_id FROM idempotency_keys WHERE id = ?');
        $statement->execute([$claim->id]);
        $row = $statement->fetch();
        $this->assertSame('completed', $row['status']);
        $this->assertNull($row['lease_token']);
        $this->assertSame(55, (int) $row['resource_id']);
    }

    /**
     * Process chết giữa business tx (hold + ghế + complete chưa commit) ⇒ inventory và key như trước
     * business; claim ngay ⇒ in_progress; sau hạn lease ⇒ takeover với token khác.
     */
    public function testProcessCrashMidBusinessLeavesInventoryAndKeyUnchanged(): void
    {
        $fx = $this->makeFixture();
        $sessionId = $this->makeSession();
        $scope = IdempotencyService::sessionScope($sessionId);
        $key = 'race-crash-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', 'crash', true);
        $before = $this->inventorySnapshot($fx['showtimeId']);

        $this->spawn('c', 'crash-mid-business', $scope, $key, $hash, $sessionId, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        [$connectionId] = $this->waitForReady();
        $this->openBarrier();
        $result = $this->waitForResult('c');
        $this->assertSame('completed_uncommitted', $result['outcome'], json_encode($result));
        $this->assertGreaterThan(0, (int) $result['holdId'], 'Worker phải đã tạo hold trong tx trước khi chết.');

        touch($this->tmpDir . '/barrier.die');
        $this->assertSame(9, $this->waitExit('c'), 'Worker phải thoát mã 9 (không commit).');
        $this->assertTrue($this->waitConnectionGone($connectionId), 'Connection của worker chưa đóng ⇒ chưa xác nhận rollback.');

        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']), 'Inventory phải như trước business.');
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM seat_holds WHERE id = ?');
        $statement->execute([$result['holdId']]);
        $this->assertSame(0, (int) $statement->fetchColumn(), 'Hold của worker không được tồn tại.');
        $statement = $this->pdo->prepare('SELECT * FROM idempotency_keys WHERE id = ?');
        $statement->execute([$result['id']]);
        $row = $statement->fetch();
        $this->assertSame('processing', $row['status']);
        $this->assertSame($result['leaseTokenHex'], bin2hex((string) $row['lease_token']));
        $this->assertNull($row['resource_id']);
        $this->assertNull($row['http_status']);

        $this->assertSame(IdempotencyClaim::IN_PROGRESS, $this->service->claim($scope, self::ROUTE, $key, $hash)->outcome);
        $this->forceLeaseExpired((int) $result['id']);
        $takeover = $this->service->claim($scope, self::ROUTE, $key, $hash);
        $this->assertSame(IdempotencyClaim::CLAIMED, $takeover->outcome);
        $this->assertSame($result['id'], $takeover->id);
        $this->assertNotSame($result['leaseTokenHex'], bin2hex((string) $takeover->leaseToken));
        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
    }

    // ==============================================================
    // Điều phối worker
    // ==============================================================

    /** @param list<int> $seats */
    private function spawn(
        string $role,
        string $op,
        string $scope,
        string $key,
        string $hash,
        ?int $sessionId = null,
        ?int $showtimeId = null,
        array $seats = []
    ): void {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/idemrace-' . bin2hex(random_bytes(6));
            mkdir($this->tmpDir, 0700, true);
        }
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT'));
        $ready = "{$this->tmpDir}/ready_{$role}.json";
        $result = "{$this->tmpDir}/result_{$role}.json";
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Support/idempotency_worker.php', $dsn, (string) getenv('CINEMA_DB_USER'),
                $role, $op, $scope, self::ROUTE, $key, bin2hex($hash),
                $sessionId === null ? '-' : (string) $sessionId,
                $showtimeId === null ? '-' : (string) $showtimeId,
                $seats === [] ? '-' : implode(',', $seats),
                "{$this->tmpDir}/barrier", $ready, $result],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            null,
            [
                'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                'HOME' => getenv('HOME') ?: '/tmp',
                'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
            ]
        );
        $this->assertIsResource($proc, "Không fork được worker {$role}.");
        $this->procs[$role] = ['proc' => $proc, 'pipes' => $pipes, 'ready' => $ready, 'result' => $result, 'exitCode' => null, 'connectionId' => null];
    }

    private function openBarrier(): void
    {
        file_put_contents($this->tmpDir . '/barrier', 'go');
    }

    /** Chờ mọi worker báo connection id. @return list<int> theo thứ tự spawn */
    private function waitForReady(): array
    {
        $deadline = microtime(true) + 60.0;
        foreach (array_keys($this->procs) as $role) {
            while ($this->procs[$role]['connectionId'] === null) {
                $decoded = is_file($this->procs[$role]['ready']) ? json_decode((string) file_get_contents($this->procs[$role]['ready']), true) : null;
                if (is_array($decoded)) {
                    $this->procs[$role]['connectionId'] = (int) $decoded['connection_id'];
                    break;
                }
                if (microtime(true) > $deadline) {
                    $this->fail("Barrier timeout: worker {$role} chưa báo connection id.");
                }
                usleep(2000);
            }
        }
        return array_values(array_map(static fn (array $p): int => (int) $p['connectionId'], $this->procs));
    }

    /**
     * Đủ mọi worker chờ khóa record của bảng `idempotency_keys` mà transaction của `$blocker` đang giữ.
     * So blocker theo ENGINE_TRANSACTION_ID, không theo thread: khóa implicit của hàng chèn chưa commit
     * được InnoDB chuyển thành explicit bởi chính thread đang chờ, nên `data_locks.THREAD_ID` của khóa
     * đó là thread worker chứ không phải coordinator.
     *
     * @param list<int> $workerIds
     */
    private function waitForKeyWaits(array $workerIds, int $blocker): bool
    {
        $blockerTrx = $this->pdo->prepare(
            "SELECT DISTINCT dl.ENGINE_TRANSACTION_ID
             FROM performance_schema.data_locks dl
             JOIN performance_schema.threads t ON t.THREAD_ID = dl.THREAD_ID
             WHERE t.PROCESSLIST_ID = ? AND dl.OBJECT_SCHEMA = DATABASE() AND dl.OBJECT_NAME = 'idempotency_keys'"
        );
        $blockerTrx->execute([$blocker]);
        $trxIds = $blockerTrx->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $trxIds, 'Blocker phải đang giữ khóa idempotency_keys trong đúng một transaction.');

        $in = implode(', ', array_fill(0, count($workerIds), '?'));
        $statement = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT requester_thread.PROCESSLIST_ID)
             FROM performance_schema.data_lock_waits waits
             JOIN performance_schema.data_locks requested ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
             JOIN performance_schema.threads requester_thread ON requester_thread.THREAD_ID = requested.THREAD_ID
             JOIN performance_schema.data_locks blocking ON blocking.ENGINE_LOCK_ID = waits.BLOCKING_ENGINE_LOCK_ID
             WHERE requested.OBJECT_SCHEMA = DATABASE()
               AND requested.OBJECT_NAME = 'idempotency_keys'
               AND requested.LOCK_TYPE = 'RECORD'
               AND requester_thread.PROCESSLIST_ID IN ({$in})
               AND blocking.LOCK_STATUS = 'GRANTED'
               AND blocking.ENGINE_TRANSACTION_ID = ?"
        );
        $deadline = microtime(true) + 30.0;
        while (true) {
            $statement->execute([...$workerIds, $trxIds[0]]);
            if ((int) $statement->fetchColumn() === count($workerIds)) {
                return true;
            }
            if (microtime(true) > $deadline) {
                fwrite(STDERR, '[IdempotencyRaceTest] lock waits lúc timeout: ' . json_encode($this->lockWaitsDump()) . "\n");
                return false;
            }
            usleep(5000);
        }
    }

    /** Chẩn đoán: mọi cặp chờ khóa trên `idempotency_keys` (requester, blocker, index, mode). @return list<array<string,mixed>> */
    private function lockWaitsDump(): array
    {
        return $this->pdo->query(
            "SELECT requester_thread.PROCESSLIST_ID AS requester, blocker_thread.PROCESSLIST_ID AS blocker,
                    requested.INDEX_NAME AS idx, requested.LOCK_MODE AS req_mode, blocking.LOCK_MODE AS blk_mode,
                    blocking.LOCK_STATUS AS blk_status
             FROM performance_schema.data_lock_waits waits
             JOIN performance_schema.data_locks requested ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
             JOIN performance_schema.threads requester_thread ON requester_thread.THREAD_ID = requested.THREAD_ID
             JOIN performance_schema.data_locks blocking ON blocking.ENGINE_LOCK_ID = waits.BLOCKING_ENGINE_LOCK_ID
             JOIN performance_schema.threads blocker_thread ON blocker_thread.THREAD_ID = blocking.THREAD_ID
             WHERE requested.OBJECT_SCHEMA = DATABASE() AND requested.OBJECT_NAME = 'idempotency_keys'"
        )->fetchAll();
    }

    /** Chờ mọi worker thoát rồi đọc kết quả. @return array<string,array<string,mixed>> theo role */
    private function collect(): array
    {
        $outcomes = [];
        foreach (array_keys($this->procs) as $role) {
            $this->waitExit($role);
            $outcomes[$role] = $this->waitForResult($role);
            $this->assertNotSame('worker_error', $outcomes[$role]['outcome'], json_encode($outcomes[$role]));
        }
        return $outcomes;
    }

    /** @return array<string,mixed> */
    private function waitForResult(string $role): array
    {
        $file = $this->procs[$role]['result'];
        $deadline = microtime(true) + 90.0;
        while (true) {
            clearstatcache(true, $file);
            $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
            if (microtime(true) > $deadline) {
                $this->fail("Worker {$role} chưa ghi kết quả.");
            }
            usleep(2000);
        }
    }

    /** Mã thoát (proc_get_status chỉ trả exitcode đúng ở lần đầu thấy process đã dừng, nên ghi lại ngay). */
    private function waitExit(string $role): int
    {
        $deadline = microtime(true) + 90.0;
        while ($this->procs[$role]['exitCode'] === null) {
            $status = proc_get_status($this->procs[$role]['proc']);
            if (!$status['running']) {
                $this->procs[$role]['exitCode'] = $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                $this->fail("Worker {$role} timeout.");
            }
            usleep(2000);
        }
        return $this->procs[$role]['exitCode'];
    }

    /** Server không còn thread của connection ⇒ tx của nó đã kết thúc. */
    private function waitConnectionGone(int $connectionId): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM performance_schema.threads WHERE PROCESSLIST_ID = ?');
        $deadline = microtime(true) + 30.0;
        while (true) {
            $statement->execute([$connectionId]);
            if ((int) $statement->fetchColumn() === 0) {
                return true;
            }
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(5000);
        }
    }

    /**
     * Dừng mọi worker còn chạy (TERM rồi KILL), xác nhận process đã thoát và connection đã đóng.
     * Không xác nhận được ⇒ chặn cleanup DB (fail-closed), giữ thư mục tạm để điều tra.
     */
    private function finishWorkers(): void
    {
        $alive = fn (string $role): bool => $this->procs[$role]['exitCode'] === null
            && proc_get_status($this->procs[$role]['proc'])['running'];
        foreach ([15, 9] as $signal) {
            foreach (array_keys($this->procs) as $role) {
                if ($alive($role)) {
                    proc_terminate($this->procs[$role]['proc'], $signal);
                }
            }
            $deadline = microtime(true) + 5.0;
            while (array_filter(array_keys($this->procs), $alive) !== [] && microtime(true) < $deadline) {
                usleep(5000);
            }
        }

        $problems = [];
        foreach (array_keys($this->procs) as $role) {
            foreach ($this->procs[$role]['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if ($alive($role)) {
                $problems[] = "worker {$role} chưa thoát";
                continue;
            }
            proc_close($this->procs[$role]['proc']);
            $connectionId = $this->procs[$role]['connectionId'];
            if ($connectionId !== null && !$this->waitConnectionGone($connectionId)) {
                $problems[] = "connection {$connectionId} của worker {$role} chưa đóng";
            }
        }
        $this->procs = [];

        if ($problems !== []) {
            $this->cleanupBlocked = implode('; ', $problems) . "; giữ thư mục {$this->tmpDir}";
            return;
        }
        if ($this->tmpDir !== null) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->tmpDir);
            $this->tmpDir = null;
        }
    }

    // ==============================================================
    // Đọc/ghi fixture
    // ==============================================================

    private function connectionId(): int
    {
        return (int) $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    }

}
