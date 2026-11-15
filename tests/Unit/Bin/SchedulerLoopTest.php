<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bin;

use App\Tests\Support\ProcessRunnerTrait;
use PHPUnit\Framework\TestCase;

/**
 * bin/scheduler.php (F1d S4, D5–D7) chạy qua process thật với job giả
 * tests/Support/scheduler_fake_job.php: tick tuần tự, lỗi/treo một job không chặn job sau,
 * timeout ⇒ SIGKILL + reap, chỉ relay dòng bộ đếm, heartbeat + --health, tham số/config sai ⇒ exit 2.
 * Mỗi test dùng thư mục tạm riêng (config + heartbeat + pid file), dọn trong tearDown.
 */
final class SchedulerLoopTest extends TestCase
{
    use ProcessRunnerTrait;

    private const FAKE = 'tests/Support/scheduler_fake_job.php';

    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/f1d-sched-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($this->tmp, 0700), 'không tạo được thư mục tạm');
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            foreach (scandir($this->tmp) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    unlink($this->tmp . '/' . $entry);
                }
            }
            rmdir($this->tmp);
        }
    }

    public function testOnceRunsEveryJobAndWritesHeartbeat(): void
    {
        $run = $this->runOnceWith(['ok' => [self::FAKE, 'ok']]);

        $this->assertStringContainsString('[scheduler] job=ok exit=0 ms=', $run['stdout'], $this->describe($run));
        $this->assertSame(0, $run['exit']);
        $heartbeat = $this->heartbeat();
        $this->assertSame(['ok' => 0], $heartbeat['jobs']);
        $this->assertIsInt($heartbeat['pid']);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $heartbeat['at']);
        $this->assertFileDoesNotExist($this->heartbeatPath() . '.tmp', 'file tạm phải được rename');
    }

    public function testFailingJobDoesNotStopLaterJobs(): void
    {
        $run = $this->runOnceWith(['fail' => [self::FAKE, 'fail'], 'ok' => [self::FAKE, 'ok']]);

        $this->assertStringContainsString('[scheduler] job=fail exit=3 ms=', $run['stdout'], $this->describe($run));
        $this->assertStringContainsString('[scheduler] job=ok exit=0 ms=', $run['stdout']);
        $this->assertSame(1, $run['exit']);
        $this->assertSame(['fail' => 3, 'ok' => 0], $this->heartbeat()['jobs']);
        // Output thô của job (stdout không phải bộ đếm, stderr) không được relay.
        $this->assertStringNotContainsString('fail-stdout', $run['stdout'] . $run['stderr']);
        $this->assertStringNotContainsString('fail-stderr', $run['stdout'] . $run['stderr']);
    }

    public function testHungJobIsKilledAfterTimeout(): void
    {
        $pidFile = $this->tmp . '/job.pid';
        $run = $this->runOnceWith(['sleep' => [self::FAKE, 'sleep', $pidFile]], 1);

        $this->assertStringContainsString('[scheduler] job=sleep exit=timeout ms=', $run['stdout'], $this->describe($run));
        $this->assertSame(1, $run['exit']);
        $this->assertLessThan(1 + 5 + 3, $run['elapsed']);
        $this->assertSame(['sleep' => 'timeout'], $this->heartbeat()['jobs']);
        $jobPid = (int) trim((string) file_get_contents($pidFile));
        $this->assertGreaterThan(0, $jobPid);
        $this->assertFileDoesNotExist('/proc/' . $jobPid, 'job treo phải bị kill và reap');
    }

    public function testJobOutputIsNotRelayedUnlessCounters(): void
    {
        $run = $this->runOnceWith(['print' => [self::FAKE, 'print']]);

        $this->assertStringContainsString('[scheduler] job=print exit=0 ms=', $run['stdout'], $this->describe($run));
        $this->assertStringContainsString("\nexpired_holds=3 showtimes=1\n", $run['stdout']);
        $this->assertStringNotContainsString('f1dSECRET', $run['stdout'] . $run['stderr']);
    }

    public function testHealthReportsFreshStaleMissingAndCorrupt(): void
    {
        $run = $this->runOnceWith(['ok' => [self::FAKE, 'ok']]);
        $this->assertStringContainsString('[scheduler] job=ok exit=0 ms=', $run['stdout'], $this->describe($run));
        $path = $this->heartbeatPath();

        $fresh = $this->scheduler(['--health', "--heartbeat={$path}"]);
        $this->assertSame(0, $fresh['exit'], $this->describe($fresh));

        $this->assertTrue(touch($path, time() - 600));
        $this->assertSame(1, $this->scheduler(['--health', "--heartbeat={$path}"])['exit'], 'heartbeat cũ (600 s > 90 s)');

        $this->assertTrue(unlink($path));
        $this->assertSame(1, $this->scheduler(['--health', "--heartbeat={$path}"])['exit'], 'heartbeat thiếu');

        $this->assertNotFalse(file_put_contents($path, '{not json'));
        $this->assertSame(1, $this->scheduler(['--health', "--heartbeat={$path}"])['exit'], 'heartbeat JSON hỏng');
    }

    public function testInvalidArgumentsAndConfigExit2(): void
    {
        $bogus = $this->scheduler(['--bogus']);
        $this->assertSame(2, $bogus['exit'], $this->describe($bogus));

        $config = $this->writeConfig(['interval_seconds' => 0, 'job_timeout_seconds' => 1, 'jobs' => ['ok' => [self::FAKE, 'ok']]]);
        $this->assertSame(2, $this->scheduler(['--once', "--config={$config}", '--heartbeat=' . $this->heartbeatPath()])['exit'], 'interval 0');

        $config = $this->writeConfig(['interval_seconds' => 30, 'job_timeout_seconds' => 5, 'jobs' => ['Bad Name' => [self::FAKE, 'f1dCONFIGSECRET']]]);
        $bad = $this->scheduler(['--once', "--config={$config}", '--heartbeat=' . $this->heartbeatPath()]);
        $this->assertSame(2, $bad['exit'], 'tên job không hợp lệ');
        $this->assertStringNotContainsString('f1dCONFIGSECRET', $bad['stdout'] . $bad['stderr'], 'không in nội dung config');
        $this->assertFileDoesNotExist($this->heartbeatPath(), 'config sai thì không chạy tick');
    }

    /**
     * @param array<string, list<string>> $jobs
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function runOnceWith(array $jobs, int $jobTimeout = 5): array
    {
        $config = $this->writeConfig(['interval_seconds' => 30, 'job_timeout_seconds' => $jobTimeout, 'jobs' => $jobs]);
        return $this->scheduler(['--once', "--config={$config}", '--heartbeat=' . $this->heartbeatPath()]);
    }

    /**
     * @param list<string> $args
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function scheduler(array $args): array
    {
        $run = $this->runProcess(array_merge([PHP_BINARY, 'bin/scheduler.php'], $args), [], [], 20);
        $this->assertFalse($run['timedOut'], 'scheduler timeout: ' . $this->describe($run));
        return $run;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function writeConfig(array $config): string
    {
        $path = $this->tmp . '/scheduler.php';
        $this->assertNotFalse(file_put_contents($path, '<?php return ' . var_export($config, true) . ";\n"));
        return $path;
    }

    private function heartbeatPath(): string
    {
        return $this->tmp . '/heartbeat.json';
    }

    /**
     * @return array<string, mixed>
     */
    private function heartbeat(): array
    {
        $this->assertFileExists($this->heartbeatPath());
        $data = json_decode((string) file_get_contents($this->heartbeatPath()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($data);
        return $data;
    }

    /**
     * @param array{exit: int|null, stdout: string, stderr: string} $run
     */
    private function describe(array $run): string
    {
        return 'exit=' . var_export($run['exit'], true) . "\nSTDOUT: {$run['stdout']}\nSTDERR: {$run['stderr']}";
    }
}
