<?php

declare(strict_types=1);

namespace App\Tests\Feature\Console;

use App\Services\HoldService;
use App\Tests\Integration\Hold\HoldFixtureTrait;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\ScheduleProcessTrait;
use App\Tests\Support\VerifyDatabaseIdentity;
use App\Tests\TestCase;
use Illuminate\Support\Facades\Cache;
use PDO;

/**
 * Lịch thật chạy trong process thật: mutex giữa hai scheduler, hạn của job, mutex hết hạn, job lỗi và
 * heartbeat. Job được giữ lại bằng khóa hàng suất từ một connection khác.
 */
final class SchedulerOverlapTest extends TestCase
{
    use HoldFixtureTrait;
    use ScheduleProcessTrait;

    private const HOLDS = 'cinema:expire-holds';
    private const FIXTURE_OWNER = 'p10-fixture-owner';

    private HoldService $service;
    private ?PDO $blocker = null;
    private string $directory = '';
    /** Chỉ true sau khi xác nhận không có mutex nào trước test: teardown mới được xóa. */
    private bool $ownsMutexRows = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHoldFixture();
        $this->service = new HoldService(LaravelConnection::on($this->pdo));
        $this->directory = sys_get_temp_dir() . '/p10-schedule-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($this->directory, 0700));
        $this->lockAndSnapshot();
        $this->assertSame([], $this->mutexRows(), 'Fail-closed: đang có mutex của scheduler khác.');
        $this->ownsMutexRows = true;
    }

    protected function tearDown(): void
    {
        $leftover = [];
        try {
            $this->releaseBlocker();
            // Chỉ xóa hàng chính test chèn (đúng key và owner).
            if ($this->ownsMutexRows && $this->cleanupBlocked === null) {
                $this->pdo->prepare('DELETE FROM cache_locks WHERE `key` = ? AND owner = ?')
                    ->execute([$this->mutexKey(self::HOLDS), self::FIXTURE_OWNER]);
                $leftover = $this->mutexRows();
            }
            $this->tearDownHoldFixture('SchedulerOverlapTest');
        } finally {
            // setUp lỗi trước khi tạo thư mục thì `$directory` rỗng: không được quét `/*`.
            if ($this->directory !== '' && is_dir($this->directory)) {
                foreach (glob($this->directory . '/*') ?: [] as $file) {
                    unlink($file);
                }
                rmdir($this->directory);
            }
            parent::tearDown();
        }
        // Mutex còn lại không rõ chủ: không tự xóa, báo để kiểm tay.
        $this->assertSame([], $leftover, 'Còn mutex sau test.');
    }

    public function test_scheduler_no_overlap_two_instances(): void
    {
        [$fixture, $code] = $this->dueHold();
        $this->blockShowtime($fixture['showtimeId']);

        $first = $this->startTick(['--only=' . self::HOLDS]);
        $this->waitForMutex($first);
        $second = $this->runTick(['--only=' . self::HOLDS]);

        $this->assertSame(0, $second['exit'], $second['stdout'] . $second['stderr']);
        $this->assertStringContainsString('skipped ' . self::HOLDS, $second['stdout']);
        $this->assertStringNotContainsString('expired_holds=', $second['stdout']);
        $this->assertSame('active', $this->holdByCode($code)['status']);

        $this->releaseBlocker();
        $done = $this->finishTick($first);

        $this->assertSame(0, $done['exit'], $done['stdout'] . $done['stderr']);
        $this->assertStringContainsString('expired_holds=1 showtimes=1', $done['stdout']);
        $this->assertStringContainsString('ran ' . self::HOLDS . ' exit=0', $done['stdout']);
        $this->assertSame('expired', $this->holdByCode($code)['status']);
        $this->assertSame([], $this->mutexRows(), 'Job xong phải nhả mutex.');
    }

    public function test_command_over_timeout_is_killed_and_lock_released(): void
    {
        [$fixture, $code] = $this->dueHold();
        $this->blockShowtime($fixture['showtimeId']);

        // Hạn đủ cho job khác boot xong; job đầu đứng ở khóa nên bị giết, hai job sau vẫn phải chạy.
        $run = $this->runScheduleProcess([PHP_BINARY, 'artisan', 'schedule:run'], ['CINEMA_SCHEDULER_COMMAND_TIMEOUT' => '40'], 300);

        $output = $run['stdout'] . $run['stderr'];
        $this->assertSame(0, $run['exit'], $output);
        // Mọi lượt lỗi đều là job đầu bị giết (lặp lại trong cùng phút nếu kịp); hai job sau không lỗi.
        preg_match_all('/(cinema:[a-z-]+)\S*\] failed with exit code \[(\d+)\]/', $output, $failures, PREG_SET_ORDER);
        $this->assertNotSame([], $failures, $output);
        foreach ($failures as $failure) {
            $this->assertSame([self::HOLDS, '137'], [$failure[1], $failure[2]], $output);
        }
        $this->assertStringContainsString("expired_bookings=0 showtimes=0\n", $run['stdout']);
        $this->assertStringContainsString("claimed=0 queried=0 resolved=0 deferred=0 failed=0 skipped=0\n", $run['stdout']);
        $this->assertStringNotContainsString('expired_holds=', $run['stdout']);
        $this->assertSame([], $this->processesRunning(self::HOLDS), 'Process của job quá hạn phải biến mất.');
        $this->assertSame('active', $this->holdByCode($code)['status']);
        $this->assertSame([], $this->mutexRows(), 'Job bị giết vẫn phải nhả mutex.');

        $this->releaseBlocker();
        $next = $this->runTick(['--only=' . self::HOLDS]);

        $this->assertSame(0, $next['exit'], $next['stdout'] . $next['stderr']);
        $this->assertStringContainsString('expired_holds=1 showtimes=1', $next['stdout']);
        $this->assertSame('expired', $this->holdByCode($code)['status']);
    }

    public function test_expired_lock_is_taken_over(): void
    {
        [, $code] = $this->dueHold();
        $this->insertMutex(time() + 60);

        $held = $this->runTick(['--only=' . self::HOLDS]);

        $this->assertStringContainsString('skipped ' . self::HOLDS, $held['stdout'], $held['stderr']);
        $this->assertSame('active', $this->holdByCode($code)['status']);

        // Mutex của scheduler bị giết giữa chừng: hết hạn thì lượt sau lấy lại.
        $this->pdo->prepare('UPDATE cache_locks SET expiration = UNIX_TIMESTAMP() - 1 WHERE `key` = ? AND owner = ?')
            ->execute([$this->mutexKey(self::HOLDS), self::FIXTURE_OWNER]);
        $taken = $this->runTick(['--only=' . self::HOLDS]);

        $this->assertStringContainsString('ran ' . self::HOLDS . ' exit=0', $taken['stdout'], $taken['stderr']);
        $this->assertSame('expired', $this->holdByCode($code)['status']);
        $this->assertSame([], $this->mutexRows());
    }

    public function test_failing_job_is_reported_and_others_run(): void
    {
        [, $code] = $this->dueHold();

        $run = $this->runTick([], ['CINEMA_APP_KEYS' => 'k1:p10SECRETkey']);

        $this->assertSame(1, $run['exit'], $run['stdout'] . $run['stderr']);
        $this->assertStringContainsString('ran cinema:expire-holds exit=0', $run['stdout']);
        $this->assertStringContainsString('ran cinema:expire-bookings exit=0', $run['stdout']);
        $this->assertStringContainsString('ran cinema:reconcile-payments exit=1', $run['stdout']);
        $this->assertSame('expired', $this->holdByCode($code)['status']);
        // Stderr của job không ra log; chỉ dòng bộ đếm được chuyển tiếp.
        $this->assertStringNotContainsString('TokenVaultException', $run['stdout'] . $run['stderr']);
        $this->assertStringNotContainsString('p10SECRETkey', $run['stdout'] . $run['stderr']);
        $this->assertSame([], $this->mutexRows());
    }

    public function test_heartbeat_touched_when_configured(): void
    {
        $heartbeat = $this->directory . '/heartbeat';

        $without = $this->runTick(['--only=scheduler-heartbeat']);
        $this->assertSame(0, $without['exit'], $without['stdout'] . $without['stderr']);
        $this->assertFileDoesNotExist($heartbeat);

        $started = time();
        $with = $this->runTick(['--only=scheduler-heartbeat'], ['CINEMA_SCHEDULER_HEARTBEAT' => $heartbeat]);

        $this->assertSame(0, $with['exit'], $with['stdout'] . $with['stderr']);
        $this->assertFileExists($heartbeat);
        clearstatcache(true, $heartbeat);
        $this->assertGreaterThanOrEqual($started, filemtime($heartbeat));
    }

    public function test_unreachable_database_leaves_heartbeat_untouched(): void
    {
        $heartbeat = $this->directory . '/heartbeat';

        // Truyền env trực tiếp: host không tồn tại nên không chạm được DB nào.
        $run = $this->runProcess([PHP_BINARY, 'artisan', 'schedule:run'], [
            'CINEMA_DB_HOST' => 'invalid.invalid',
            'CINEMA_SCHEDULER_HEARTBEAT' => $heartbeat,
            'APP_CONFIG_CACHE' => $this->directory . '/no-config-cache.php',
        ], [], 90);

        $this->assertFalse($run['timedOut'], $run['stdout'] . $run['stderr']);
        $this->assertNotSame(0, $run['exit'], $run['stdout'] . $run['stderr']);
        // Đỏ đúng vì không nối được DB, không phải vì một lỗi boot khác.
        $this->assertStringContainsString('SQLSTATE[HY000] [2002]', $run['stdout'] . $run['stderr']);
        $this->assertFileDoesNotExist($heartbeat);
    }

    /** @return array{0:array{showtimeId:int,roomId:int,seats:list<int>},1:string} */
    private function dueHold(): array
    {
        $fixture = $this->makeFixture();
        $hold = $this->service->create($this->makeSession(), $fixture['showtimeId'], [$fixture['seats'][0]]);
        $this->forceExpired($hold['publicCode']);
        $this->assertNoForeignCandidate();

        return [$fixture, $hold['publicCode']];
    }

    private function blockShowtime(int $showtimeId): void
    {
        $this->blocker = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db',
                getenv('CINEMA_DB_PORT') ?: '3306', getenv('CINEMA_DB_NAME')),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        VerifyDatabaseIdentity::assert($this->blocker);
        $this->blocker->beginTransaction();
        $this->blocker->query('SELECT id FROM showtimes WHERE id = ' . $showtimeId . ' FOR UPDATE')->fetchAll();
    }

    private function releaseBlocker(): void
    {
        if ($this->blocker !== null) {
            if ($this->blocker->inTransaction()) {
                $this->blocker->rollBack();
            }
            $this->blocker = null;
        }
    }

    private function insertMutex(int $expiration): void
    {
        $this->pdo->prepare('INSERT INTO cache_locks (`key`, owner, expiration) VALUES (?, ?, ?)')
            ->execute([$this->mutexKey(self::HOLDS), self::FIXTURE_OWNER, $expiration]);
    }

    private function mutexKey(string $command): string
    {
        return Cache::store()->getStore()->getPrefix() . 'cinema-schedule:' . $command;
    }

    /** @return list<string> dòng lệnh của mọi process còn chứa `$needle` */
    private function processesRunning(string $needle): array
    {
        $found = [];
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            // Process có thể thoát giữa lúc liệt kê và lúc đọc.
            $command = str_replace("\0", ' ', (string) @file_get_contents($file));
            if (str_contains($command, $needle)) {
                $found[] = $command;
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function mutexRows(): array
    {
        return $this->pdo->query("SELECT `key` FROM cache_locks WHERE `key` LIKE '%cinema-schedule:%' ORDER BY `key`")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @param array{process: resource, stdout: string, stderr: string} $tick */
    private function waitForMutex(array $tick): void
    {
        $deadline = microtime(true) + 90;
        while ($this->mutexRows() === []) {
            if (microtime(true) > $deadline || !proc_get_status($tick['process'])['running']) {
                $done = $this->finishTick($tick);
                $this->fail('Lượt đầu không lấy được mutex: ' . $done['stdout'] . $done['stderr']);
            }
            usleep(200_000);
        }
    }
}
