<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Foundation\Application;
use Illuminate\Support\Env;

// Phát hiện cấu hình Laravel có thể đổi DB đích trước khi chạy verify hoặc test destructive.
final class LaravelOverrideProbe
{
    /** @return list<string> */
    public static function paths(
        string $configCache,
        string $alternateBootstrap,
        string $envFile,
        ?string $appEnv
    ): array {
        $paths = [];
        if (file_exists($configCache)) {
            $paths[] = $configCache;
        }
        if (is_dir($alternateBootstrap)) {
            $paths[] = $alternateBootstrap;
        }

        // shortcut: glob chỉ dò biến thể cùng thư mục, kiểm thêm argv khi harness cho phép Artisan --env.
        $candidates = array_merge([$envFile], glob($envFile . '.*') ?: []);
        // Laravel nối nguyên APP_ENV, kể cả khi giá trị chứa '/'.
        if ($appEnv !== null && $appEnv !== '') {
            $candidates[] = $envFile . '.' . $appEnv;
        }
        foreach (array_unique($candidates) as $candidate) {
            if (file_exists($candidate)) {
                $paths[] = $candidate;
            }
        }

        return $paths;
    }

    /** @return list<string> */
    public static function forApplication(Application $app): array
    {
        $appEnv = Env::get('APP_ENV');

        // shortcut: kiểm theo trạng thái lúc gọi, cần cô lập workspace nếu có tiến trình khác ghi override trong lúc verify.
        return self::paths(
            $app->getCachedConfigPath(),
            $app->basePath('.laravel'),
            $app->environmentFilePath(),
            is_string($appEnv) ? $appEnv : null
        );
    }
}
