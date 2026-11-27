<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use Closure;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class ConfigPathTest extends TestCase
{
    public function test_domain_config_lives_under_config_cinema(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (['app', 'database', 'mail', 'payment', 'permissions', 'scheduler'] as $name) {
            $this->assertFileExists($root . '/config/cinema/' . $name . '.php');
        }

        // app.php, database.php và mail.php ở thư mục config gốc là cấu hình của Laravel.
        foreach (['payment', 'permissions', 'scheduler'] as $name) {
            $this->assertFileDoesNotExist($root . '/config/' . $name . '.php');
        }
    }

    public function test_legacy_routes_file_returns_closure(): void
    {
        $path = dirname(__DIR__, 3) . '/routes/legacy.php';

        $this->assertFileExists($path);
        $this->assertInstanceOf(Closure::class, require $path);
    }

    public function test_no_reference_to_old_paths(): void
    {
        $root = dirname(__DIR__, 3);
        $matches = [];

        foreach (['app', 'bin', 'public', 'routes', 'tests', 'scripts'] as $directory) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                $path = $file->getPathname();

                // Bỏ qua file này vì chính biểu thức kiểm tra có chứa đường dẫn cũ.
                if (!$file->isFile() || $path === __FILE__) {
                    continue;
                }

                $lines = file($path, FILE_IGNORE_NEW_LINES);
                if ($lines === false) {
                    $this->fail('Không đọc được file: ' . $path);
                }

                foreach ($lines as $index => $line) {
                    if (
                        preg_match('#/config/(app|database|mail|payment|permissions|scheduler)\.php#', $line)
                        || preg_match('#routes/web\.php#', $line)
                    ) {
                        $relativePath = substr($path, strlen($root) + 1);
                        $matches[] = $relativePath . ':' . ($index + 1) . ': ' . trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $matches, "Còn tham chiếu đường dẫn cũ:\n" . implode("\n", $matches));
    }
}
