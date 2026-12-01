<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Tests\Support\ProcessRunnerTrait;
use PHPUnit\Framework\TestCase;

/**
 * Self-test cho helper chạy process con dùng chung (F1d S1): exit/output, drain đồng thời
 * stdout+stderr lớn, timeout + SIGKILL + reap có hạn, kế thừa/override/bỏ biến môi trường.
 */
final class ProcessRunnerTraitTest extends TestCase
{
    use ProcessRunnerTrait;

    private const FAKE_JOB = __DIR__ . '/../../Support/scheduler_fake_job.php';

    public function testCapturesExitAndOutput(): void
    {
        $run = $this->runProcess([PHP_BINARY, self::FAKE_JOB, 'fail'], [], [], 10);

        $this->assertFalse($run['timedOut']);
        $this->assertSame(3, $run['exit']);
        $this->assertSame("fail-stdout\n", $run['stdout']);
        $this->assertSame("fail-stderr\n", $run['stderr']);
        $this->assertGreaterThan(0, $run['pid']);
    }

    public function testDrainsLargeStdoutAndStderrWithoutDeadlock(): void
    {
        $run = $this->runProcess([PHP_BINARY, self::FAKE_JOB, 'flood'], [], [], 20);

        $this->assertFalse($run['timedOut']);
        $this->assertSame(0, $run['exit']);
        $this->assertSame(1048576, strlen($run['stdout']));
        $this->assertSame(1048576, strlen($run['stderr']));
        $this->assertLessThan(10, $run['elapsed']);
    }

    public function testTimeoutKillsAndReapsHungChild(): void
    {
        $pidFile = tempnam(sys_get_temp_dir(), 'f1d-runner-');
        $this->assertNotFalse($pidFile, 'tempnam thất bại');
        try {
            $run = $this->runProcess([PHP_BINARY, self::FAKE_JOB, 'sleep', $pidFile], [], [], 1);

            $this->assertTrue($run['timedOut']);
            $this->assertLessThan(1 + 5 + 2, $run['elapsed']);
            $childPid = (int) trim((string) file_get_contents($pidFile));
            $this->assertSame($run['pid'], $childPid, 'pid ghi bởi child phải là pid của process được chạy');
            $this->assertFileDoesNotExist('/proc/' . $childPid, 'child phải bị kill và reap');
        } finally {
            if (is_file($pidFile)) {
                unlink($pidFile);
            }
        }
    }

    public function testEnvOverrideReplacesInheritedValue(): void
    {
        // Snapshot giá trị ban đầu (string|false) để khôi phục đúng trạng thái process cha.
        $original = ['F1D_PARENT' => getenv('F1D_PARENT'), 'F1D_KEEP' => getenv('F1D_KEEP')];
        putenv('F1D_PARENT=parent');
        putenv('F1D_KEEP=keep');
        try {
            $overridden = $this->runProcess([PHP_BINARY, self::FAKE_JOB, 'env', 'F1D_PARENT'], ['F1D_PARENT' => 'child'], [], 10);
            $inherited = $this->runProcess([PHP_BINARY, self::FAKE_JOB, 'env', 'F1D_KEEP'], [], [], 10);
            $removed = $this->runProcess([PHP_BINARY, self::FAKE_JOB, 'env', 'F1D_PARENT'], [], ['F1D_PARENT'], 10);

            $this->assertSame([0, 'child'], [$overridden['exit'], $overridden['stdout']]);
            $this->assertSame([0, 'keep'], [$inherited['exit'], $inherited['stdout']]);
            $this->assertSame([0, ''], [$removed['exit'], $removed['stdout']]);
        } finally {
            foreach ($original as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
        $this->assertSame($original, ['F1D_PARENT' => getenv('F1D_PARENT'), 'F1D_KEEP' => getenv('F1D_KEEP')]);
    }
}
