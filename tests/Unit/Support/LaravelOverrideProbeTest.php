<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Support\LaravelOverrideProbe;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

// Dùng thư mục tạm để kiểm guard mà không đổi bootstrap path của workspace.
final class LaravelOverrideProbeTest extends TestCase
{
    private ?string $tempDirectory = null;
    private string $configCache;
    private string $alternateBootstrap;

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/p2-laravel-overrides-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($directory, 0700));
        $this->tempDirectory = $directory;
        $this->configCache = $directory . '/config.php';
        $this->alternateBootstrap = $directory . '/.laravel';
    }

    protected function tearDown(): void
    {
        if ($this->tempDirectory !== null) {
            $this->assertTrue((new Filesystem())->deleteDirectory($this->tempDirectory));
        }
    }

    public function test_reports_no_override_when_neither_path_exists(): void
    {
        $this->assertSame([], LaravelOverrideProbe::paths($this->configCache, $this->alternateBootstrap));
    }

    public function test_reports_config_cache_path(): void
    {
        $this->assertTrue(touch($this->configCache));

        $this->assertSame(
            [$this->configCache],
            LaravelOverrideProbe::paths($this->configCache, $this->alternateBootstrap)
        );
    }

    public function test_reports_alternate_bootstrap_directory(): void
    {
        $this->assertTrue(mkdir($this->alternateBootstrap, 0700));

        $this->assertSame(
            [$this->alternateBootstrap],
            LaravelOverrideProbe::paths($this->configCache, $this->alternateBootstrap)
        );
    }
}
