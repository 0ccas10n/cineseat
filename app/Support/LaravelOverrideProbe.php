<?php

declare(strict_types=1);

namespace App\Support;

// Giữ các điều kiện tồn tại giống cách Laravel chọn cache và bootstrap path.
final class LaravelOverrideProbe
{
    /** @return list<string> */
    public static function paths(string $configCache, string $alternateBootstrap): array
    {
        $paths = [];
        if (file_exists($configCache)) {
            $paths[] = $configCache;
        }
        if (is_dir($alternateBootstrap)) {
            $paths[] = $alternateBootstrap;
        }

        return $paths;
    }
}
