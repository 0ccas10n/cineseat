<?php

declare(strict_types=1);

namespace App\Tests\Feature\Console;

use PHPUnit\Framework\TestCase;

/** Khai báo compose của `scheduler`; đọc file, không chạy Docker. */
final class SchedulerComposeTest extends TestCase
{
    private const HEARTBEAT = '/tmp/cinema-scheduler.heartbeat';

    #[\PHPUnit\Framework\Attributes\DataProvider('composeFiles')]
    public function test_scheduler_runs_schedule_work_with_a_heartbeat(string $file): void
    {
        $scheduler = $this->service($file, 'scheduler');

        $this->assertStringContainsString('command: ["php", "artisan", "schedule:work"]', $scheduler);
        $this->assertStringContainsString('CINEMA_SCHEDULER_HEARTBEAT: ' . self::HEARTBEAT, $scheduler);
        $this->assertStringContainsString('start_period: 90s', $scheduler);
        $this->assertStringNotContainsString('bin/scheduler.php', $this->compose($file));
    }

    /** Chạy đúng lệnh healthcheck khai trong compose trên file thiếu, cũ và mới. */
    #[\PHPUnit\Framework\Attributes\DataProvider('composeFiles')]
    public function test_healthcheck_reads_the_heartbeat_age(string $file): void
    {
        $this->assertSame(1, preg_match(
            "/^\s+- '(f=\/tmp\/cinema-scheduler\.heartbeat;.*)'$/m",
            $this->service($file, 'scheduler'),
            $matches
        ));
        $heartbeat = sys_get_temp_dir() . '/p10-heartbeat-' . bin2hex(random_bytes(8));
        $command = str_replace(['$$', self::HEARTBEAT], ['$', $heartbeat], $matches[1]);
        $probe = static function () use ($command): int {
            exec('sh -c ' . escapeshellarg($command) . ' 2>/dev/null', $output, $exit);

            return $exit;
        };
        try {
            $this->assertSame(1, $probe(), 'thiếu file');
            $this->assertTrue(touch($heartbeat, time() - 151));
            $this->assertSame(1, $probe(), 'file cũ');
            $this->assertTrue(touch($heartbeat, time() - 100));
            clearstatcache(true, $heartbeat);
            $this->assertSame(0, $probe(), 'file mới');
        } finally {
            if (is_file($heartbeat)) {
                unlink($heartbeat);
            }
        }
    }

    /** @return array<string,array{0:string}> */
    public static function composeFiles(): array
    {
        return ['dev' => ['compose.yaml'], 'verify' => ['compose.verify.yaml']];
    }

    /**
     * Ba service chạy PHP của stack dev mỗi cái giữ cache cấu hình trong `/tmp` của container, để
     * `config:cache` ở một service không áp env của nó lên service khác qua bind mount.
     */
    public function test_dev_php_services_keep_their_own_config_cache(): void
    {
        foreach (['app', 'scheduler', 'worker'] as $name) {
            $this->assertStringContainsString(
                'APP_CONFIG_CACHE: /tmp/cinema-config.php',
                $this->service('compose.yaml', $name),
                $name
            );
        }
        $this->assertStringContainsString('APP_KEY: ${APP_KEY:-}', $this->service('compose.yaml', 'scheduler'));
    }

    /** Verify không đổi đường dẫn cache (`verify_run.sh` kiểm riêng) và vẫn không publish cổng. */
    public function test_verify_stack_stays_isolated(): void
    {
        $compose = $this->compose('compose.verify.yaml');

        $this->assertDoesNotMatchRegularExpression('/^\s+APP_CONFIG_CACHE:/m', $compose);
        $this->assertDoesNotMatchRegularExpression('/^\s+ports:/m', $compose);
        $this->assertStringContainsString('profiles: ["scheduler"]', $this->service('compose.verify.yaml', 'scheduler'));
    }

    private function compose(string $file): string
    {
        $content = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        $this->assertIsString($content);

        return str_replace("\r\n", "\n", $content);
    }

    /** Khối khai báo của một service: từ dòng tên tới service hoặc khóa cấp cao kế tiếp. */
    private function service(string $file, string $name): string
    {
        $this->assertSame(1, preg_match(
            '/^  ' . $name . ":\n(.*?)(?=^  [a-z]+:\n|^[a-z]+:\n|\z)/ms",
            $this->compose($file),
            $matches
        ), "{$file}: thiếu service {$name}");

        return $matches[1];
    }
}
