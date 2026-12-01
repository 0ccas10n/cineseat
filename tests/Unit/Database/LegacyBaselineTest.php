<?php

declare(strict_types=1);

namespace App\Tests\Unit\Database;

use App\Database\LegacyBaseline;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LegacyBaselineTest extends TestCase
{
    public function test_expected_versions_are_nine_with_sha256(): void
    {
        $dir = dirname(__DIR__, 3) . '/database/migrations';
        $first = '2026_10_17_001_init_identity_catalog';

        $versions = LegacyBaseline::expectedVersions($dir);

        $this->assertCount(9, $versions);
        $this->assertSame($first, array_key_first($versions));
        $this->assertSame(hash_file('sha256', "$dir/$first.up.sql"), $versions[$first]);
    }

    public function test_expected_versions_refuses_incomplete_directory(): void
    {
        $source = dirname(__DIR__, 3) . '/database/migrations';
        $files = array_slice(glob($source . '/*.up.sql'), 0, 8);
        $this->assertCount(8, $files);
        $directory = sys_get_temp_dir() . '/p2-versions-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($directory, 0700));
        $copies = [];

        try {
            foreach ($files as $file) {
                $target = $directory . '/' . basename($file);
                $copies[] = $target;
                $this->assertTrue(copy($file, $target));
            }

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('incomplete');
            LegacyBaseline::expectedVersions($directory);
        } finally {
            foreach ($copies as $copy) {
                if (is_file($copy)) {
                    unlink($copy);
                }
            }
            rmdir($directory);
        }
    }

    public function test_mismatch_null_when_equal(): void
    {
        // Metadata chỉ cần cùng tập version, không phụ thuộc thứ tự trả về từ DB.
        $this->assertNull(LegacyBaseline::mismatch(['001' => 'a', '002' => 'b'], ['002' => 'b', '001' => 'a']));
    }

    public function test_mismatch_on_missing_version(): void
    {
        $this->assertNotNull(LegacyBaseline::mismatch(['001' => 'a', '002' => 'b'], ['001' => 'a']));
    }

    public function test_mismatch_on_checksum(): void
    {
        $this->assertNotNull(LegacyBaseline::mismatch(['001' => 'a'], ['001' => 'b']));
    }

    public function test_mismatch_on_extra_version(): void
    {
        $this->assertNotNull(LegacyBaseline::mismatch(['001' => 'a'], ['001' => 'a', '002' => 'b']));
    }
}
