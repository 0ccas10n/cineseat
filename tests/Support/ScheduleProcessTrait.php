<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Một lượt lịch thật (`tests/Support/schedule_tick.php`) trong process riêng — KHÔNG phải code production.
 * Class dùng trait phải có HoldFixtureTrait: process chưa xác nhận đã kết thúc thì chặn dọn fixture.
 */
trait ScheduleProcessTrait
{
    use ProcessRunnerTrait;
    use ForeignCandidateGuard;

    private const TICK_TIMEOUT_SECONDS = 150;
    private const TICK_CLEAN_EXITS = [0, 1, 2];

    /** @var array<string,string>|null */
    private static ?array $scheduleEnvironment = null;

    /**
     * @param list<string> $arguments
     * @param array<string,string> $env không được đổi database
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function runTick(array $arguments = [], array $env = []): array
    {
        return $this->runScheduleProcess([PHP_BINARY, 'tests/Support/schedule_tick.php', ...$arguments], $env);
    }

    /**
     * @param list<string> $command
     * @param array<string,string> $env
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function runScheduleProcess(array $command, array $env = [], int $timeoutSec = self::TICK_TIMEOUT_SECONDS): array
    {
        $this->assertNoForeignCandidate();
        foreach (array_keys($env) as $name) {
            // Đích DB đã kiểm bằng env gốc: ghi đè ở đây là chạy ngoài chốt đó.
            $this->assertFalse(str_starts_with($name, 'CINEMA_DB_') || $name === 'APP_CONFIG_CACHE', $name);
        }
        try {
            $run = $this->runProcess($command, $env + $this->scheduleEnvironment(), [], $timeoutSec);
        } catch (\Throwable $e) {
            $this->cleanupBlocked = 'scheduler subprocess chưa xác nhận kết thúc: ' . $e->getMessage();
            throw $e;
        }
        // Process cha bị giết hoặc chết bất thường có thể bỏ lại job con đang ghi DB.
        if ($run['timedOut'] || !in_array($run['exit'], self::TICK_CLEAN_EXITS, true)) {
            $this->cleanupBlocked = 'scheduler timeout/không reap; job con có thể còn chạy';
            $this->fail('scheduler không kết thúc bình thường: ' . $run['stdout'] . $run['stderr']);
        }

        return $run;
    }

    /**
     * Chạy lượt lịch ở nền, output ra file tạm.
     *
     * @param list<string> $arguments
     * @return array{process: resource, stdout: string, stderr: string}
     */
    private function startTick(array $arguments): array
    {
        $this->assertNoForeignCandidate();
        $base = sys_get_temp_dir() . '/p10-tick-' . bin2hex(random_bytes(8));
        $tick = ['stdout' => $base . '.out', 'stderr' => $base . '.err'];
        $process = proc_open(
            [PHP_BINARY, 'tests/Support/schedule_tick.php', ...$arguments],
            [1 => ['file', $tick['stdout'], 'w'], 2 => ['file', $tick['stderr'], 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $this->scheduleEnvironment()
        );
        $this->assertIsResource($process);
        // Từ đây có process ghi DB: chỉ gỡ chặn khi `finishTick()` thấy nó thoát.
        $this->cleanupBlocked = 'lượt lịch ở nền chưa xác nhận kết thúc';

        return ['process' => $process] + $tick;
    }

    /**
     * @param array{process: resource, stdout: string, stderr: string} $tick
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function finishTick(array $tick): array
    {
        $deadline = microtime(true) + self::TICK_TIMEOUT_SECONDS;
        do {
            $status = proc_get_status($tick['process']);
            if (!$status['running']) {
                break;
            }
            usleep(200_000);
        } while (microtime(true) <= $deadline);
        if ($status['running']) {
            $this->fail('Lượt lịch ở nền không kết thúc.');
        }
        proc_close($tick['process']);
        if (!in_array((int) $status['exitcode'], self::TICK_CLEAN_EXITS, true)) {
            $this->fail('Lượt lịch ở nền chết bất thường; giữ chốt cleanup.');
        }
        $this->cleanupBlocked = null;
        $result = [
            'exit' => (int) $status['exitcode'],
            'stdout' => (string) file_get_contents($tick['stdout']),
            'stderr' => (string) file_get_contents($tick['stderr']),
        ];
        unlink($tick['stdout']);
        unlink($tick['stderr']);

        return $result;
    }

    /** @return array<string,string> */
    private function scheduleEnvironment(): array
    {
        return self::$scheduleEnvironment ??= QueueWorkerEnvironment::with([
            'APP_KEY' => '',
            'CINEMA_APP_KEYS' => 'k1:' . base64_encode(str_repeat('a', 32)),
        ]);
    }
}
