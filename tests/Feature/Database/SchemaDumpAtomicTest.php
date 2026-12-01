<?php

declare(strict_types=1);

namespace App\Tests\Feature\Database;

use App\Tests\TestCase;
use Illuminate\Database\Console\DumpCommand;
use Illuminate\Database\Events\SchemaDumped;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

// Kiểm tra file đích khi listener chạy thành công hoặc ném lỗi sau khi dump.
final class SchemaDumpAtomicTest extends TestCase
{
    private ?string $tempDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();

        $directory = sys_get_temp_dir() . '/p2-dump-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($directory, 0700));
        $this->tempDirectory = $directory;
    }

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

    public function test_dump_keeps_existing_file_when_listener_fails(): void
    {
        $outputPath = $this->tempDirectory . '/out.sql';
        $this->assertNotFalse(file_put_contents($outputPath, '-- OLD'));

        $listenerFailure = new RuntimeException('p2-listener-fail');
        Event::listen(SchemaDumped::class, static fn () => throw $listenerFailure);

        try {
            $this->runDump($outputPath, new BufferedOutput());
            $this->fail('Expected the dump command to propagate the listener exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame($listenerFailure, $exception);
        }

        $this->assertSame('-- OLD', file_get_contents($outputPath));
        $this->assertSame([], glob($outputPath . '.tmp-*'));
    }

    public function test_dump_with_path_writes_final_file_and_no_temp_left(): void
    {
        $outputPath = $this->tempDirectory . '/out.sql';
        $output = new BufferedOutput();

        $exit = $this->runDump($outputPath, $output);

        $this->assertSame(0, $exit, $output->fetch());
        $this->assertFileExists($outputPath);
        $this->assertStringContainsString('CREATE TABLE', file_get_contents($outputPath));
        $this->assertSame([], glob($outputPath . '.tmp-*'));
    }

    private function runDump(string $outputPath, BufferedOutput $output): int
    {
        $command = $this->app->make(DumpCommand::class);
        $command->setLaravel($this->app);

        return $command->run(new ArrayInput(['--path' => $outputPath]), $output);
    }
}
