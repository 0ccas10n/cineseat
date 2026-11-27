<?php

declare(strict_types=1);

namespace App\Tests\Support;

use RuntimeException;

/** Môi trường cho process `artisan queue:work` của test — KHÔNG phải code production. */
final class QueueWorkerEnvironment
{
    /**
     * Env của process cha cộng cấu hình của ca. Cache cấu hình trong thư mục dùng chung (có thể trỏ DB khác)
     * bị vô hiệu bằng một đường dẫn mới chưa có file, rồi một process nhận đúng env trả về dựng app và kiểm
     * danh tính DB trên connection của hàng đợi.
     *
     * @param array<string,string> $overrides không được đổi database hay đường dẫn cache cấu hình
     * @return array<string,string>
     */
    public static function with(array $overrides): array
    {
        foreach (array_keys($overrides) as $name) {
            if (str_starts_with($name, 'CINEMA_DB_') || $name === 'APP_CONFIG_CACHE') {
                throw new RuntimeException('Test không được đổi database của worker.');
            }
        }
        $noCache = sys_get_temp_dir() . '/cinema-no-config-cache-' . bin2hex(random_bytes(16)) . '.php';
        $environment = $overrides + ['APP_CONFIG_CACHE' => $noCache] + getenv();
        self::assertQueueDatabase($environment);

        return $environment;
    }

    /** @param array<string,string> $environment */
    private static function assertQueueDatabase(array $environment): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/queue_database_check.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $environment
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Không chạy được bước kiểm database của worker.');
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Worker của test không trỏ tới DB verify: ' . $output);
        }
    }
}
