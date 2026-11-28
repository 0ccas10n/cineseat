<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Code cũ đã xóa ở P11: không file nào còn gọi tới nó. */
final class NoLegacyReferenceTest extends TestCase
{
    // Chấp nhận cả dấu `\` đơn lẫn đã escape trong chuỗi.
    private const PATTERN = '#App\\\\{1,2}(Core|Legacy)\b|LegacyBridge|routes/legacy#';

    public function test_pattern_matches_old_references(): void
    {
        foreach (['use App\Core\View;', "'App\\\\Legacy\\\\X'", 'new LegacyBridge()', "'/routes/legacy.php'"] as $line) {
            $this->assertMatchesRegularExpression(self::PATTERN, $line);
        }
    }

    public function test_no_reference_to_removed_code(): void
    {
        $root = dirname(__DIR__, 2);
        $matches = [];

        foreach (['app', 'tests', 'routes', 'bootstrap', 'config', 'public', 'database'] as $directory) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                $path = $file->getPathname();
                // Bỏ qua file này vì chính biểu thức kiểm tra chứa tên cũ; `bootstrap/cache` do Laravel sinh.
                if (!$file->isFile() || $path === __FILE__ || str_contains($path, '/bootstrap/cache/')) {
                    continue;
                }

                $lines = file($path, FILE_IGNORE_NEW_LINES);
                if ($lines === false) {
                    $this->fail('Không đọc được file: ' . $path);
                }

                foreach ($lines as $index => $line) {
                    if (preg_match(self::PATTERN, $line) === 1) {
                        $matches[] = substr($path, strlen($root) + 1) . ':' . ($index + 1) . ': ' . trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $matches, "Còn tham chiếu code cũ:\n" . implode("\n", $matches));
        $this->assertDirectoryDoesNotExist($root . '/app/Core');
        $this->assertDirectoryDoesNotExist($root . '/app/Legacy');
        $this->assertDirectoryDoesNotExist($root . '/app/Views');
    }
}
