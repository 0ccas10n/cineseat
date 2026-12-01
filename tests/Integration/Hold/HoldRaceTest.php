<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Services\HoldException;
use App\Services\HoldService;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Race test HoldService trên nhiều connection MySQL thật (Task 4, ca H01/H02/H10).
 *
 * Coordinator (connection fixture) khóa hàng `showtimes` của suất, mở barrier cho các
 * worker (`tests/Support/hold_worker.php`), rồi đọc `performance_schema` để thấy ĐỦ mọi
 * worker đang chờ đúng record khóa đó trước khi nhả. Như vậy kết quả là kết quả của
 * tranh chấp thật, không phải các lời gọi tuần tự. Cần quyền SELECT trên
 * `performance_schema.data_locks`, `data_lock_waits`, `threads` cho `cinema_app`.
 *
 * @group integration
 */
final class HoldRaceTest extends TestCase
{
    use HoldFixtureTrait;

    private HoldService $service;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->service = new HoldService(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('HoldRaceTest');
    }

    /** Roadmap P7: hai process cùng giữ một ghế ⇒ đúng một bên thắng, chỉ một hold active. */
    public function test_two_processes_same_seat_exactly_one_wins(): void
    {
        $fx = $this->makeFixture();
        $seat = $fx['seats'][6];

        $outcomes = $this->runRace($fx['showtimeId'], [
            ['role' => 'a', 'op' => 'create', 'session' => $this->makeSession(), 'seats' => [$seat], 'code' => '-'],
            ['role' => 'b', 'op' => 'create', 'session' => $this->makeSession(), 'seats' => [$seat], 'code' => '-'],
        ]);

        $results = array_map(static fn (array $o): string => $o['reason'] ?? $o['outcome'], array_values($outcomes));
        sort($results);
        $this->assertSame([HoldException::SEATS_UNAVAILABLE, 'created'], $results, json_encode($outcomes));
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));
        $winner = $outcomes['a']['outcome'] === 'created' ? 'a' : 'b';
        $hold = $this->holdByCode($outcomes[$winner]['publicCode']);
        $this->assertSame('active', $hold['status']);
        $this->assertSame((string) $hold['id'], (string) $this->seat($fx['showtimeId'], $seat)['hold_id']);
    }

    /** H01: 20 session khác nhau cùng giữ một ghế ⇒ đúng một chủ. */
    public function testTwentySessionsRaceForOneSeat(): void
    {
        $fx = $this->makeFixture();
        $seat = $fx['seats'][4];
        $specs = [];
        for ($i = 0; $i < 20; $i++) {
            $specs[] = ['role' => "s{$i}", 'op' => 'create', 'session' => $this->makeSession(), 'seats' => [$seat], 'code' => '-'];
        }

        $outcomes = $this->runRace($fx['showtimeId'], $specs);

        $winners = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === 'created'));
        $losers = array_filter($outcomes, static fn (array $o): bool => ($o['reason'] ?? null) === HoldException::SEATS_UNAVAILABLE);
        $this->assertCount(1, $winners, 'Đúng một worker giữ được ghế: ' . json_encode($outcomes));
        $this->assertCount(19, $losers, 'Mọi worker còn lại bị từ chối vì ghế bận.');
        foreach ($losers as $loser) {
            $this->assertSame([$seat], $loser['seatIds']);
        }

        // Đọc DB, không chỉ tin kết quả worker.
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));
        $hold = $this->holdByCode($winners[0]['publicCode']);
        $this->assertSame('active', $hold['status']);
        $row = $this->seat($fx['showtimeId'], $seat);
        $this->assertSame('held', $row['status']);
        $this->assertSame((string) $hold['id'], (string) $row['hold_id']);
    }

    /** H02: A giữ {s0,s1}, B giữ {s1,s2} đồng thời ⇒ một bên thắng trọn tập, bên kia không giữ ghế nào. */
    public function testOverlappingSetsOneWinsCompletely(): void
    {
        $fx = $this->makeFixture();
        [$s0, $s1, $s2] = [$fx['seats'][0], $fx['seats'][1], $fx['seats'][2]];
        $sets = ['a' => [$s0, $s1], 'b' => [$s1, $s2]];

        $outcomes = $this->runRace($fx['showtimeId'], [
            ['role' => 'a', 'op' => 'create', 'session' => $this->makeSession(), 'seats' => $sets['a'], 'code' => '-'],
            ['role' => 'b', 'op' => 'create', 'session' => $this->makeSession(), 'seats' => $sets['b'], 'code' => '-'],
        ]);

        $winner = $outcomes['a']['outcome'] === 'created' ? 'a' : 'b';
        $loser = $winner === 'a' ? 'b' : 'a';
        $this->assertSame('created', $outcomes[$winner]['outcome'], json_encode($outcomes));
        $this->assertSame(HoldException::SEATS_UNAVAILABLE, $outcomes[$loser]['reason'] ?? null, json_encode($outcomes));
        $this->assertSame([$s1], $outcomes[$loser]['seatIds']);

        $winnerHoldId = (string) $this->holdByCode($outcomes[$winner]['publicCode'])['id'];
        foreach ($sets[$winner] as $seatId) {
            $this->assertSame($winnerHoldId, (string) $this->seat($fx['showtimeId'], $seatId)['hold_id']);
        }
        $onlyLoser = array_values(array_diff($sets[$loser], $sets[$winner]));
        $this->assertSame('available', $this->seat($fx['showtimeId'], $onlyLoser[0])['status'], 'Bên thua không giữ nửa tập.');
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));
    }

    /** H10: hai replace đồng thời trên cùng hold ⇒ chạy tuần tự, tập cuối là một trong hai, hạn không đổi. */
    public function testConcurrentReplacesSerialize(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        $sets = ['x' => [$fx['seats'][0], $fx['seats'][2]], 'y' => [$fx['seats'][3], $fx['seats'][4]]];

        $outcomes = $this->runRace($fx['showtimeId'], [
            ['role' => 'x', 'op' => 'replace', 'session' => $session, 'seats' => $sets['x'], 'code' => $hold['publicCode']],
            ['role' => 'y', 'op' => 'replace', 'session' => $session, 'seats' => $sets['y'], 'code' => $hold['publicCode']],
        ]);

        foreach ($outcomes as $outcome) {
            $this->assertSame('replaced', $outcome['outcome'], json_encode($outcomes));
            $this->assertSame($hold['expiresAt'], $outcome['expiresAt'], 'Đổi tập không gia hạn.');
        }

        $holdId = (string) $this->holdByCode($hold['publicCode'])['id'];
        $held = [];
        foreach ($fx['seats'] as $seatId) {
            $row = $this->seat($fx['showtimeId'], $seatId);
            if ($row['status'] === 'held') {
                $this->assertSame($holdId, (string) $row['hold_id']);
                $this->assertSame($hold['expiresAt'], $row['expires_at']);
                $held[] = $seatId;
            } else {
                $this->assertSame('available', $row['status']);
            }
        }
        $this->assertContains($held, array_values($sets), 'Tập cuối phải đúng bằng một trong hai tập.');
        $this->assertSame($hold['expiresAt'], $this->holdByCode($hold['publicCode'])['expires_at']);
    }

    // ==============================================================
    // Điều phối worker
    // ==============================================================

    /**
     * @param list<array{role:string,op:string,session:int,seats:list<int>,code:string}> $specs
     * @return array<string,array<string,mixed>> kết quả theo role
     */
    private function runRace(int $showtimeId, array $specs): array
    {
        $script = dirname(__DIR__, 2) . '/Support/hold_worker.php';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT'));
        $tmpDir = sys_get_temp_dir() . '/holdrace-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $barrier = $tmpDir . '/barrier';
        $procs = [];
        $primary = null;
        $outcomes = [];

        try {
            // Coordinator giữ đúng mutex mà HoldService khóa đầu tiên.
            $this->pdo->beginTransaction();
            $this->pdo->prepare('SELECT id FROM showtimes WHERE id = ? FOR UPDATE')->execute([$showtimeId]);
            $coordinator = (int) $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

            foreach ($specs as $spec) {
                $ready = "{$tmpDir}/ready_{$spec['role']}.json";
                $result = "{$tmpDir}/result_{$spec['role']}.json";
                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, $script, $dsn, (string) getenv('CINEMA_DB_USER'), $spec['role'], $spec['op'],
                        (string) $spec['session'], (string) $showtimeId, implode(',', $spec['seats']), $spec['code'],
                        $barrier, $ready, $result],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    null,
                    [
                        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                        'HOME' => getenv('HOME') ?: '/tmp',
                        'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
                    ]
                );
                $this->assertIsResource($proc, "Không fork được worker {$spec['role']}.");
                $procs[] = ['proc' => $proc, 'pipes' => $pipes, 'ready' => $ready, 'result' => $result, 'role' => $spec['role']];
            }

            $connectionIds = $this->waitForReady($procs);
            file_put_contents($barrier, 'go');
            $this->assertTrue(
                $this->waitForShowtimeWaits($connectionIds, $coordinator, $showtimeId),
                'Chưa thấy đủ ' . count($connectionIds) . ' worker chờ khóa hàng showtimes; không suy diễn race khi chưa có tranh chấp thật.'
            );
            if ($this->pdo->commit() !== true) {
                throw new RuntimeException('Coordinator commit() trả về false.');
            }

            $outcomes = $this->collect($procs);
        } catch (Throwable $e) {
            $primary = $e;
        }

        $exited = $this->stopWorkers($procs);
        if (!$exited) {
            $this->cleanupBlocked = "worker chưa xác nhận thoát; giữ thư mục {$tmpDir}";
        } else {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach (glob($tmpDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($tmpDir);
        }

        if ($primary !== null) {
            throw $primary;
        }
        if ($this->cleanupBlocked !== null) {
            throw new RuntimeException($this->cleanupBlocked);
        }
        return $outcomes;
    }

    /** @param list<array<string,mixed>> $procs @return list<int> */
    private function waitForReady(array $procs): array
    {
        $deadline = microtime(true) + 60.0;
        while (true) {
            $ids = [];
            foreach ($procs as $entry) {
                $decoded = is_file($entry['ready']) ? json_decode((string) file_get_contents($entry['ready']), true) : null;
                if (!is_array($decoded)) {
                    break;
                }
                $ids[] = (int) $decoded['connection_id'];
            }
            if (count($ids) === count($procs)) {
                return $ids;
            }
            if (microtime(true) > $deadline) {
                $this->fail('Barrier timeout: không đủ worker báo connection id.');
            }
            usleep(2000);
        }
    }

    /** @param list<int> $workerIds */
    private function waitForShowtimeWaits(array $workerIds, int $coordinator, int $showtimeId): bool
    {
        $in = implode(', ', array_fill(0, count($workerIds), '?'));
        $statement = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT requester_thread.PROCESSLIST_ID)
             FROM performance_schema.data_lock_waits waits
             JOIN performance_schema.data_locks requested ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
             JOIN performance_schema.threads requester_thread ON requester_thread.THREAD_ID = requested.THREAD_ID
             JOIN performance_schema.data_locks blocking ON blocking.ENGINE_LOCK_ID = waits.BLOCKING_ENGINE_LOCK_ID
             JOIN performance_schema.threads blocker_thread ON blocker_thread.THREAD_ID = blocking.THREAD_ID
             WHERE requested.OBJECT_SCHEMA = DATABASE()
               AND requested.OBJECT_NAME = 'showtimes'
               AND requested.INDEX_NAME = 'PRIMARY'
               AND requested.LOCK_TYPE = 'RECORD'
               AND requested.LOCK_DATA = ?
               AND requester_thread.PROCESSLIST_ID IN ({$in})
               AND blocker_thread.PROCESSLIST_ID = ?"
        );
        $deadline = microtime(true) + 30.0;
        while (true) {
            $statement->execute([(string) $showtimeId, ...$workerIds, $coordinator]);
            if ((int) $statement->fetchColumn() === count($workerIds)) {
                return true;
            }
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(5000);
        }
    }

    /** @param list<array<string,mixed>> $procs @return array<string,array<string,mixed>> */
    private function collect(array $procs): array
    {
        $deadline = microtime(true) + 90.0;
        foreach ($procs as $entry) {
            while (proc_get_status($entry['proc'])['running']) {
                if (microtime(true) > $deadline) {
                    $this->fail('Worker timeout.');
                }
                usleep(2000);
            }
        }

        $outcomes = [];
        foreach ($procs as $entry) {
            $decoded = json_decode((string) @file_get_contents($entry['result']), true);
            $this->assertIsArray($decoded, "Worker {$entry['role']} phải ghi JSON hợp lệ.");
            $this->assertNotSame('worker_error', $decoded['outcome'], json_encode($decoded));
            $outcomes[$entry['role']] = $decoded;
        }
        return $outcomes;
    }

    /** Dừng mọi worker còn chạy (TERM rồi KILL), đóng pipe; true khi mọi process đã thoát. */
    private function stopWorkers(array $procs): bool
    {
        foreach ([15, 9] as $signal) {
            foreach ($procs as $entry) {
                if (proc_get_status($entry['proc'])['running']) {
                    proc_terminate($entry['proc'], $signal);
                }
            }
            $deadline = microtime(true) + 5.0;
            do {
                $running = array_filter($procs, static fn (array $e): bool => proc_get_status($e['proc'])['running']);
                if ($running === []) {
                    break 2;
                }
                usleep(5000);
            } while (microtime(true) < $deadline);
        }

        $allExited = true;
        foreach ($procs as $entry) {
            foreach ($entry['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (proc_get_status($entry['proc'])['running']) {
                $allExited = false;
            } else {
                proc_close($entry['proc']);
            }
        }
        return $allExited;
    }
}
