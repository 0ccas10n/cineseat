<?php

declare(strict_types=1);

namespace App\Tests\Integration\Security;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

/**
 * Wiring boot của public/index.php (F1c, plan D8/D4/D10): chạy index.php thật trong
 * child process (pattern proc_open + PHP_BINARY như ExpireHoldsCliTest::runCli).
 *
 * - zend.exception_ignore_args bật ngay câu lệnh đầu ⇒ trace không giữ tham số.
 * - Production thiếu/sai CINEMA_APP_KEYS ⇒ 503 trước khi dựng AppContext/Request/Router/Database.
 * - Môi trường khác ⇒ cảnh báo [boot] và tiếp tục.
 *
 * Child có timeout cứng + reap có hạn + cleanup file tạm trong finally.
 */
final class FrontControllerBootTest extends TestCase
{
    use \App\Tests\Support\LegacyHttpDispatch;

    private const REAP_LIMIT_SEC = 5;
    // 16 byte ⇒ sai độ dài khóa; dùng để kiểm không lộ vật liệu khóa.
    private const B16 = 'QUJDREVGR0hJSktMTU5PUA==';

    public function testBootFailsWhenProductionConfigListsFake(): void
    {
        foreach (['/', '/health'] as $path) {
            $run = $this->runFront('front', $this->productionEnv($this->validSpec()) + ['CINEMA_PAYMENT_PROVIDERS' => 'fake'], [], $path);
            $this->assertSame(503, $run['json']['status']);
            $this->assertStringContainsString('<h1>503</h1>', $run['json']['body']);
            $this->assertStringContainsString('[boot] payment configuration invalid:', $run['log']);
            $this->assertStringNotContainsString('Stack trace', $run['json']['body'] . $run['log']);
            $this->assertStringNotContainsString('fake-dev-secret', $run['json']['body'] . $run['log']);
        }
    }

    private string $sentinel = '';

    /** Seam chỉ cho test: gọi ngay sau proc_open (nhận pid) để ép lỗi giữa chừng. */
    private ?\Closure $afterSpawnHook = null;

    protected function setUp(): void
    {
        // 15 ký tự: khớp giới hạn exception_string_param_max_len mặc định.
        $this->sentinel = 'f1c' . bin2hex(random_bytes(6));
        $this->afterSpawnHook = null;
    }

    public function testRunFrontCleansUpWhenFailingAfterSpawn(): void
    {
        $before = glob(sys_get_temp_dir() . '/f1c-boot-*') ?: [];
        $pid = 0;
        $this->afterSpawnHook = static function (int $childPid) use (&$pid): void {
            $pid = $childPid;
            throw new \RuntimeException('f1c injected failure after proc_open');
        };
        $t0 = hrtime(true);
        $caught = null;
        try {
            $this->runFront('sleep', [], [], '/', 15);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }
        $elapsed = (hrtime(true) - $t0) / 1e9;

        $this->assertNotNull($caught, 'lỗi tiêm phải nổi lên');
        $this->assertSame('f1c injected failure after proc_open', $caught->getMessage(), 'lỗi gốc phải được giữ nguyên');
        $this->assertGreaterThan(0, $pid);
        $this->assertLessThan(self::REAP_LIMIT_SEC + 2, $elapsed, 'cleanup phải có hạn, không đợi child ngủ 30 s');
        $this->assertFileDoesNotExist('/proc/' . $pid, 'child phải bị kill và reap');
        $this->assertSame($before, glob(sys_get_temp_dir() . '/f1c-boot-*') ?: [], 'không rò file tạm');
    }

    public function testRunFrontReportsTimeoutAndCleansUp(): void
    {
        $before = glob(sys_get_temp_dir() . '/f1c-boot-*') ?: [];
        $t0 = hrtime(true);
        $message = null;
        try {
            $this->runFront('sleep', [], [], '/', 2);
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();
        }
        $elapsed = (hrtime(true) - $t0) / 1e9;

        $this->assertNotNull($message, 'runFront phải báo timeout');
        $this->assertStringStartsWith('runner timeout 2s pid=', (string) $message);
        $this->assertSame(1, preg_match('/pid=(\d+)/', (string) $message, $m));
        $this->assertLessThan(2 + self::REAP_LIMIT_SEC + 1, $elapsed);
        $this->assertFileDoesNotExist('/proc/' . $m[1], 'child phải bị kill và reap');
        $this->assertSame($before, glob(sys_get_temp_dir() . '/f1c-boot-*') ?: [], 'không rò file tạm');
    }

    public function testIgnoreArgsIsFirstStatement(): void
    {
        $significant = '';
        foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php')) as $token) {
            if (is_array($token) && in_array($token[0], [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $significant .= is_array($token) ? $token[1] : $token;
        }

        $this->assertStringStartsWith(
            "declare(strict_types=1);ini_set('zend.exception_ignore_args','1');",
            $significant
        );
    }

    public function testControlTraceContainsSentinelWithoutFrontController(): void
    {
        $run = $this->runFront('control', []);

        $this->assertSame('0', $run['json']['ignoreArgs']);
        $this->assertStringContainsString($this->sentinel, $run['json']['trace']);
    }

    public function testFrontControllerEnablesIgnoreArgs(): void
    {
        $run = $this->runFront('front', $this->productionEnv($this->validSpec()));

        $this->assertSame('1', $run['json']['ignoreArgs']);
        $this->assertStringNotContainsString($this->sentinel, $run['json']['trace']);
    }

    public function testProductionMissingKeyReturns503BeforeAppBoot(): void
    {
        $run = $this->runFront('front', ['CINEMA_APP_ENV' => 'production'], ['CINEMA_APP_KEYS']);

        $this->assertBootRefused($run);
        $this->assertStringContainsString('[boot] app keys invalid: CINEMA_APP_KEYS is empty', $run['log']);
    }

    public function testProductionInvalidKeyReturns503WithoutLeakingKey(): void
    {
        $run = $this->runFront('front', $this->productionEnv('k1:' . self::B16));

        $this->assertBootRefused($run);
        $this->assertStringContainsString(
            '[boot] app keys invalid: CINEMA_APP_KEYS entry #1: wrong key length',
            $run['log']
        );
        foreach (['body' => $run['json']['body'], 'log' => $run['log'], 'stdout' => $run['stdout'], 'stderr' => $run['stderr']] as $where => $text) {
            $this->assertStringNotContainsString(self::B16, $text, "khóa lộ trong {$where}");
        }
    }

    public function testProductionValidKeyContinuesToRouter(): void
    {
        $run = $this->runFront('front', $this->productionEnv($this->validSpec()));

        $this->assertSame(404, $run['json']['status']);
        $this->assertTrue($run['json']['loaded']['AppContext']);
        $this->assertStringNotContainsString('[boot]', $run['log']);
    }

    public function testNonProductionMissingKeyWarnsAndContinues(): void
    {
        $run = $this->runFront('front', ['CINEMA_APP_ENV' => 'development', 'CINEMA_APP_KEYS' => 'k1:' . self::B16]);

        $this->assertSame(404, $run['json']['status']);
        $this->assertTrue($run['json']['loaded']['AppContext']);
        $this->assertStringContainsString(
            '[boot] warning: CINEMA_APP_KEYS missing or invalid (CINEMA_APP_KEYS entry #1: wrong key length)',
            $run['log']
        );
        $this->assertStringNotContainsString(self::B16, $run['log']);
    }

    /**
     * @param array{json: array<string, mixed>, log: string} $run
     */
    private function assertBootRefused(array $run): void
    {
        $this->assertSame(503, $run['json']['status']);
        $this->assertStringContainsString('<h1>503</h1>', $run['json']['body']);
        $this->assertStringNotContainsString('CINEMA_APP_KEYS', $run['json']['body']);
        foreach (['AppContext', 'Request', 'Router', 'Database'] as $class) {
            $this->assertFalse($run['json']['loaded'][$class], "{$class} không được load trước khi guard từ chối");
        }
        foreach ($run['json']['headers'] as $header) {
            $this->assertStringStartsNotWith('set-cookie', strtolower((string) $header));
        }
    }

    /**
     * @return array<string, string>
     */
    private function productionEnv(string $spec): array
    {
        // APP_KEY kế thừa từ phpunit.xml là khóa toàn 0, production từ chối (A-04): dùng khóa ngẫu nhiên.
        return [
            'CINEMA_APP_ENV' => 'production',
            'CINEMA_APP_KEYS' => $spec,
            'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
        ];
    }

    private function validSpec(): string
    {
        return 'k1:' . base64_encode(random_bytes(32));
    }

    /**
     * Chạy runner trong child process; timeout + reap có hạn + cleanup trong finally.
     *
     * @param array<string, string> $envOverrides
     * @param list<string>          $envRemove
     * @return array{exit: int, json: array<string, mixed>, log: string, stdout: string, stderr: string}
     */
    private function runFront(
        string $mode,
        array $envOverrides,
        array $envRemove = [],
        string $uri = '/__f1c-boot-probe',
        int $timeoutSec = 15
    ): array {
        $log = tempnam(sys_get_temp_dir(), 'f1c-boot-');
        $this->assertNotFalse($log, 'tempnam thất bại');

        $env = getenv();
        foreach ($envRemove as $name) {
            unset($env[$name]);
        }
        foreach ($envOverrides as $name => $value) {
            $env[$name] = $value;
        }

        $proc = null;
        $procClosed = false;
        $pipes = [];
        $stdout = '';
        $stderr = '';
        $logContent = '';
        $pid = 0;
        $timedOut = false;
        $reapFailed = false;
        $exitCode = null;
        $termSig = null;
        $lastStatus = [];
        $primary = null;

        try {
            $proc = proc_open(
                [PHP_BINARY, '-d', 'zend.exception_ignore_args=0', dirname(__DIR__, 2) . '/Support/front_controller_runner.php', $mode, $uri, $log, $this->sentinel],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
                $env
            );
            $this->assertIsResource($proc, 'proc_open thất bại');
            $pid = (int) proc_get_status($proc)['pid'];
            if ($this->afterSpawnHook !== null) {
                ($this->afterSpawnHook)($pid);
            }
            fclose($pipes[0]);
            unset($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $deadline = hrtime(true) + $timeoutSec * 1_000_000_000;
            while (true) {
                $this->drain($pipes, $stdout, $stderr);
                $this->pollStatus($proc, $exitCode, $termSig, $lastStatus);
                if ($exitCode !== null && $pipes === []) {
                    break;
                }
                if (hrtime(true) > $deadline) {
                    $timedOut = true;
                    break;
                }
            }

            if ($timedOut) {
                proc_terminate($proc, 9);
                $reapDeadline = hrtime(true) + self::REAP_LIMIT_SEC * 1_000_000_000;
                while ($exitCode === null) {
                    if (hrtime(true) > $reapDeadline) {
                        $reapFailed = true;
                        break;
                    }
                    $this->drain($pipes, $stdout, $stderr);
                    $this->pollStatus($proc, $exitCode, $termSig, $lastStatus);
                }
            }

            // Đóng hết pipe trước; chỉ proc_close khi process đã thoát (không chặn).
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $pipes = [];
            if (!$reapFailed) {
                proc_close($proc);
                $procClosed = true;
            }
            $logContent = (string) file_get_contents($log);
        } catch (\Throwable $e) {
            $primary = $e;
            throw $e;
        } finally {
            $this->cleanupChild($pipes, $proc, $procClosed, $pid, $log, $primary);
        }

        // Route nhóm web của child ghi một hàng `sessions` (Q-P4-5): ghi nhận ID trước mọi fail để
        // tearDown dọn cả khi ca đỏ (runner báo ID qua stderr vì CLI không có headers_list()).
        if (preg_match_all('/^F1C_SESSION_ID=([A-Za-z0-9]+)$/m', $stderr, $ids) > 0) {
            foreach ($ids[1] as $id) {
                $this->rememberLegacySession($id);
            }
        }

        $detail = "stdout={$stdout}; stderr={$stderr}";
        if ($reapFailed) {
            $this->fail("runner not reaped after SIGKILL pid={$pid}; status=" . json_encode($lastStatus) . "; {$detail}");
        }
        if ($timedOut) {
            $this->fail("runner timeout {$timeoutSec}s pid={$pid} termsig=" . var_export($termSig, true) . "; {$detail}");
        }
        if ($exitCode !== 0) {
            $this->fail('runner exit=' . var_export($exitCode, true) . "; {$detail}");
        }
        try {
            $json = json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->fail("runner JSON invalid: {$e->getMessage()}; {$detail}");
        }
        $this->assertIsArray($json);

        return ['exit' => $exitCode, 'json' => $json, 'log' => $logContent, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * Cleanup fail-safe cho MỌI đường thoát của runFront: đóng pipe, nếu child còn chạy thì
     * SIGKILL + reap có hạn, proc_close đúng một lần khi process đã thoát, xoá file tạm.
     * Lỗi cleanup được báo kèm lỗi gốc (lỗi gốc làm previous, không bị che mất).
     *
     * @param array<int, resource> $pipes
     * @param resource|false|null  $proc
     */
    private function cleanupChild(array &$pipes, $proc, bool &$procClosed, int $pid, string|false $log, ?\Throwable $primary): void
    {
        $errors = [];
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $pipes = [];

        if (is_resource($proc) && !$procClosed) {
            $status = proc_get_status($proc);
            if ($status['running']) {
                proc_terminate($proc, 9);
                $deadline = hrtime(true) + self::REAP_LIMIT_SEC * 1_000_000_000;
                while ($status['running'] && hrtime(true) <= $deadline) {
                    usleep(50_000);
                    $status = proc_get_status($proc);
                }
            }
            if ($status['running']) {
                $errors[] = "child pid={$pid} vẫn chạy sau SIGKILL + " . self::REAP_LIMIT_SEC . 's';
            } else {
                proc_close($proc);
                $procClosed = true;
            }
        }

        if (is_string($log) && is_file($log) && !unlink($log)) {
            $errors[] = "không xoá được {$log}";
        }

        if ($errors !== []) {
            $message = 'runFront cleanup failed: ' . implode('; ', $errors);
            if ($primary !== null) {
                $message .= '; lỗi gốc: ' . $primary::class . ': ' . $primary->getMessage();
            }
            throw new \RuntimeException($message, 0, $primary);
        }
    }

    /**
     * @param array<int, resource> $pipes
     */
    private function drain(array &$pipes, string &$stdout, string &$stderr): void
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
            $chunk = fread($pipe, 8192);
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
     * @param resource                $proc
     * @param array<string, mixed>    $lastStatus
     */
    private function pollStatus($proc, ?int &$exitCode, ?int &$termSig, array &$lastStatus): void
    {
        $status = proc_get_status($proc);
        $lastStatus = $status;
        // exitcode chỉ đúng ở lần đầu thấy process đã thoát.
        if ($exitCode === null && $status['running'] === false) {
            $exitCode = (int) $status['exitcode'];
            $termSig = $status['signaled'] ? (int) $status['termsig'] : null;
        }
    }
}
