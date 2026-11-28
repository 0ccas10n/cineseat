<?php

declare(strict_types=1);

namespace App\Tests\Support;

/** Chạy lệnh artisan như process thật trên verify DB — KHÔNG phải code production. */
trait ArtisanProcessTrait
{
    use ProcessRunnerTrait;

    /** @var array<string,string>|null kiểm danh tính DB tốn một lần boot nên chỉ làm một lần mỗi class */
    private static ?array $artisanEnvironment = null;

    /**
     * @param list<string> $arguments tên lệnh và option
     * @param array<string,string> $env không được đổi database hay đường dẫn cache cấu hình
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function runArtisan(array $arguments, array $env = [], int $timeoutSec = 90): array
    {
        foreach (array_keys($env) as $name) {
            // Đích DB đã kiểm bằng env gốc: ghi đè ở đây là chạy ngoài chốt đó.
            $this->assertFalse(str_starts_with($name, 'CINEMA_DB_') || $name === 'APP_CONFIG_CACHE', $name);
        }
        self::$artisanEnvironment ??= QueueWorkerEnvironment::with([]);

        return $this->artisanProcess($arguments, $env + self::$artisanEnvironment, $timeoutSec);
    }

    /**
     * Lệnh với DB host không tồn tại, cho ca phải dừng trước khi mở DB: không chạm được DB nào.
     *
     * @param list<string> $arguments
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function runArtisanWithoutDatabase(array $arguments): array
    {
        return $this->artisanProcess($arguments, [
            'CINEMA_DB_HOST' => 'invalid.invalid',
            'CINEMA_DB_PASSWORD' => '',
            'APP_CONFIG_CACHE' => sys_get_temp_dir() . '/cinema-no-config-cache-' . bin2hex(random_bytes(16)) . '.php',
        ], 90);
    }

    /**
     * @param list<string> $arguments
     * @param array<string,string> $env
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function artisanProcess(array $arguments, array $env, int $timeoutSec): array
    {
        $run = $this->runProcess([PHP_BINARY, 'artisan', ...$arguments], $env, [], $timeoutSec);
        $this->assertFalse($run['timedOut'], 'artisan quá hạn: ' . $run['stdout'] . $run['stderr']);

        return $run;
    }
}
