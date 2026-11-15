<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Helper chạy process con dùng chung cho test (F1d S1; cùng hợp đồng với runFront của
 * FrontControllerBootTest F1c): timeout cứng, drain stdout/stderr đồng thời, SIGKILL +
 * reap có hạn, cleanup trong finally. Không tự fail khi timeout/exit ≠ 0 — test tự quyết.
 *
 * Dùng trong lớp kế thừa PHPUnit\Framework\TestCase.
 */
trait ProcessRunnerTrait
{
    /**
     * @param list<string>          $command
     * @param array<string, string> $envOverrides
     * @param list<string>          $envRemove
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    protected function runProcess(
        array $command,
        array $envOverrides = [],
        array $envRemove = [],
        int $timeoutSec = 30,
        ?string $cwd = null
    ): array {
        $reapLimitNs = 5 * 1_000_000_000;

        $env = getenv();
        $this->assertIsArray($env);
        $env = array_replace($env, $envOverrides);
        foreach ($envRemove as $name) {
            unset($env[$name]);
        }

        $proc = null;
        $procClosed = false;
        $pipes = [];
        $stdout = '';
        $stderr = '';
        $pid = 0;
        $timedOut = false;
        $exit = null;
        $primary = null;
        $t0 = hrtime(true);

        try {
            $proc = proc_open(
                $command,
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes,
                $cwd ?? dirname(__DIR__, 2),
                $env
            );
            $this->assertIsResource($proc, 'proc_open thất bại');
            // Một lần đọc duy nhất: nếu child đã thoát ngay, exitcode chỉ đúng ở lần này (PHP 8.2).
            $status = proc_get_status($proc);
            $pid = (int) $status['pid'];
            if ($status['running'] === false) {
                $exit = (int) $status['exitcode'];
            }
            fclose($pipes[0]);
            unset($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $deadline = $t0 + $timeoutSec * 1_000_000_000;
            while (true) {
                $this->processRunnerDrain($pipes, $stdout, $stderr);
                $this->processRunnerPoll($proc, $exit);
                if ($exit !== null && $pipes === []) {
                    break;
                }
                if (hrtime(true) > $deadline) {
                    $timedOut = true;
                    break;
                }
            }

            if ($timedOut && $exit === null) {
                proc_terminate($proc, 9);
                $reapDeadline = hrtime(true) + $reapLimitNs;
                while ($exit === null && hrtime(true) <= $reapDeadline) {
                    $this->processRunnerDrain($pipes, $stdout, $stderr);
                    $this->processRunnerPoll($proc, $exit);
                }
            }
        } catch (\Throwable $e) {
            $primary = $e;
            throw $e;
        } finally {
            $this->processRunnerCleanup($pipes, $proc, $procClosed, $exit, $pid, $reapLimitNs, $primary);
        }

        return [
            'exit' => $exit,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'timedOut' => $timedOut,
            'pid' => $pid,
            'elapsed' => (hrtime(true) - $t0) / 1e9,
        ];
    }

    /**
     * Cleanup cho MỌI đường thoát: đóng pipe; child còn chạy ⇒ SIGKILL + reap có hạn;
     * proc_close đúng một lần và chỉ khi process đã thoát. Lỗi cleanup giữ lỗi gốc làm previous.
     *
     * @param array<int, resource> $pipes
     * @param resource|false|null  $proc
     */
    private function processRunnerCleanup(
        array &$pipes,
        $proc,
        bool &$procClosed,
        ?int &$exit,
        int $pid,
        int $reapLimitNs,
        ?\Throwable $primary
    ): void {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $pipes = [];

        if (!is_resource($proc) || $procClosed) {
            return;
        }
        $this->processRunnerPoll($proc, $exit);
        if ($exit === null) {
            proc_terminate($proc, 9);
            $deadline = hrtime(true) + $reapLimitNs;
            while ($exit === null && hrtime(true) <= $deadline) {
                usleep(50_000);
                $this->processRunnerPoll($proc, $exit);
            }
        }
        if ($exit === null) {
            $message = "runProcess cleanup failed: child pid={$pid} vẫn chạy sau SIGKILL + 5s";
            if ($primary !== null) {
                $message .= '; lỗi gốc: ' . $primary::class . ': ' . $primary->getMessage();
            }
            throw new \RuntimeException($message, 0, $primary);
        }
        proc_close($proc);
        $procClosed = true;
    }

    /**
     * Đọc không chặn cả stdout và stderr (stream_select 50 ms); pipe EOF thì đóng và bỏ khỏi tập.
     *
     * @param array<int, resource> $pipes
     */
    private function processRunnerDrain(array &$pipes, string &$stdout, string &$stderr): void
    {
        if ($pipes === []) {
            usleep(50_000);
            return;
        }
        $read = array_values($pipes);
        $write = null;
        $except = null;
        if (@stream_select($read, $write, $except, 0, 50_000) === false) {
            usleep(50_000);
        }
        foreach ($pipes as $index => $pipe) {
            $chunk = fread($pipe, 65536);
            if (is_string($chunk) && $chunk !== '') {
                if ($index === 1) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }
            if (feof($pipe)) {
                fclose($pipe);
                unset($pipes[$index]);
            }
        }
    }

    /**
     * exitcode của proc_get_status chỉ đúng ở lần đầu thấy running === false ⇒ chỉ ghi một lần.
     *
     * @param resource $proc
     */
    private function processRunnerPoll($proc, ?int &$exit): void
    {
        if ($exit !== null) {
            return;
        }
        $status = proc_get_status($proc);
        if ($status['running'] === false) {
            $exit = (int) $status['exitcode'];
        }
    }
}
