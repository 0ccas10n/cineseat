<?php

declare(strict_types=1);

namespace App\Tests\Feature\Database;

use App\Console\Commands\GuardedDumpCommand;
use App\Console\Commands\GuardedMigrateCommand;
use App\Providers\AppServiceProvider;
use App\Tests\TestCase;
use Illuminate\Database\Console\DumpCommand;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class MigrationWiringTest extends TestCase
{
    private ?string $tempDirectory = null;

    protected function tearDown(): void
    {
        try {
            if ($this->tempDirectory !== null) {
                $this->assertTrue((new Filesystem())->deleteDirectory($this->tempDirectory));
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_migrate_and_dump_commands_are_guarded(): void
    {
        $this->assertInstanceOf(GuardedMigrateCommand::class, $this->app->make(MigrateCommand::class));
        $this->assertInstanceOf(GuardedDumpCommand::class, $this->app->make(DumpCommand::class));
    }

    public function test_app_service_provider_registered_explicitly(): void
    {
        // TestCase đã nạp bootstrap/app.php. Danh sách merge giữ guard kể cả khi .laravel/ không có providers.php.
        $providers = new ReflectionProperty(RegisterProviders::class, 'merge');

        $this->assertContains(AppServiceProvider::class, $providers->getValue());
    }

    public function test_dump_prune_refused_on_direct_run(): void
    {
        $directory = sys_get_temp_dir() . '/p2-dump-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($directory, 0700));
        $this->tempDirectory = $directory;
        $databasePath = $directory . '/database';
        $this->assertTrue(mkdir($databasePath . '/migrations', 0700, true));
        $keep = $databasePath . '/migrations/keep.sql';
        $this->assertNotFalse(file_put_contents($keep, '-- p2'));
        $this->app->useDatabasePath($databasePath);
        $this->assertSame($databasePath . '/migrations', database_path('migrations'));

        $command = $this->app->make(DumpCommand::class);
        $command->setLaravel($this->app);
        $outputPath = $directory . '/out.sql';
        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput(['--prune' => true, '--path' => $outputPath]), $output);

        $this->assertSame(1, $exit, $output->fetch());
        $this->assertFileExists($keep);
        $this->assertFileDoesNotExist($outputPath);
    }
}
