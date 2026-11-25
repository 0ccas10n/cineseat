<?php

declare(strict_types=1);

namespace App\Tests\Integration\Destructive;

use App\Database\LegacyBaseline;
use App\Tests\Support\DestructiveDatabaseTrait;
use PDO;
use PHPUnit\Framework\TestCase;

/** @group destructive */
final class BaselineTest extends TestCase
{
    use DestructiveDatabaseTrait;

    private const EXPECTED_MIGRATIONS = [
        ['migration' => LegacyBaseline::MARKER, 'batch' => 1],
        ['migration' => '2026_11_24_000001_create_sessions_table', 'batch' => 2],
        ['migration' => '2026_11_24_000002_create_cache_table', 'batch' => 2],
        ['migration' => '2026_11_24_000003_create_jobs_table', 'batch' => 2],
    ];

    public function test_existing_db_marks_baseline_without_rerun(): void
    {
        $this->migrateLegacy();
        $this->insertSentinel();
        $before = $this->tables();
        $legacySchema = $this->legacySnapshot();

        $migrate = $this->artisan('migrate');
        $this->assertNotSame(0, $migrate['exit'], $this->describe($migrate));
        $this->assertStringContainsString('cinema:baseline-mark', $migrate['stdout'] . $migrate['stderr']);
        $after = $this->tables();
        $this->assertNotContains('migrations', $after);
        $this->assertSame($before, $after);
        $this->assertSentinelPresent();

        $mark = $this->artisan('cinema:baseline-mark');
        $this->assertSame(0, $mark['exit'], $this->describe($mark));
        $again = $this->artisan('cinema:baseline-mark');
        $this->assertSame(0, $again['exit'], $this->describe($again));
        $this->assertStringContainsString('already marked', $again['stdout'] . $again['stderr']);
        $rows = $this->pdo()->query('SELECT migration, batch FROM migrations')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([['migration' => LegacyBaseline::MARKER, 'batch' => 1]], $rows);
        $this->assertSentinelPresent();

        $migrateAfterMark = $this->artisan('migrate');
        $this->assertSame(0, $migrateAfterMark['exit'], $this->describe($migrateAfterMark));
        $this->assertEqualsCanonicalizing([...$before, ...self::FRAMEWORK_TABLES], $this->tables());
        $this->assertSame($legacySchema, $this->legacySnapshot());
        $this->assertSentinelPresent();
        $this->assertExpectedMigrationHistory();
    }

    public function test_fresh_migrate_equals_legacy_schema(): void
    {
        $this->migrateLegacy();
        $legacyTables = $this->tables();
        $legacySchema = $this->legacySnapshot();
        $legacyHistory = $this->legacyMigrationHistory();

        $this->resetDatabase();
        $migrate = $this->artisan('migrate');
        $this->assertSame(0, $migrate['exit'], $this->describe($migrate));

        $actual = $this->tables();
        $this->assertSame($legacyTables, array_values(array_diff($actual, self::FRAMEWORK_TABLES)));
        $this->assertSame($legacySchema, $this->legacySnapshot());
        $this->assertSame(self::FRAMEWORK_TABLES, array_values(array_intersect(self::FRAMEWORK_TABLES, $actual)));
        foreach (self::FRAMEWORK_TABLES as $table) {
            $ddl = $this->showCreate($table);
            $this->assertStringContainsString('ENGINE=InnoDB', $ddl, $table);
            $this->assertStringContainsString('COLLATE=utf8mb4_0900_ai_ci', $ddl, $table);
        }

        $this->assertExpectedMigrationHistory();
        $this->assertSame($legacyHistory, $this->legacyMigrationHistory());

        $status = $this->cli([PHP_BINARY, 'bin/migrate.php', 'status'], ['CINEMA_APP_ENV' => 'test']);
        $this->assertSame(0, $status['exit'], $this->describe($status));
        $output = $status['stdout'] . $status['stderr'];
        $this->assertStringContainsString('Total: 9 file(s); 9 applied.', $output);
        $this->assertStringNotContainsString('pending', $output);
        $this->assertStringNotContainsString('MISMATCH', $output);
    }

    public function test_legacy_down_refused_after_baseline_mark(): void
    {
        $this->migrateLegacy();
        $mark = $this->artisan('cinema:baseline-mark');
        $this->assertSame(0, $mark['exit'], $this->describe($mark));
        $legacySchema = $this->legacySnapshot();

        $down = $this->cli([PHP_BINARY, 'bin/migrate.php', 'down'], ['CINEMA_APP_ENV' => 'test']);
        $this->assertSame(15, $down['exit'], $this->describe($down));
        $this->assertStringContainsString(
            "Refusing 'down': Laravel legacy baseline is marked; roll back through a coordinated procedure.",
            $down['stderr']
        );
        $this->assertSame(9, $this->countRows('schema_migrations'));
        $this->assertSame($legacySchema, $this->legacySnapshot());
    }

    public function test_graceful_migrate_still_fails_on_refusal(): void
    {
        $this->migrateLegacy();
        $before = $this->tables();

        $migrate = $this->artisan('migrate', ['--graceful']);
        $this->assertGreaterThan(0, $migrate['exit'], $this->describe($migrate));
        $this->assertStringContainsString('cinema:baseline-mark', $migrate['stdout'] . $migrate['stderr']);
        $this->assertSame($before, $this->tables());
    }

    public function test_pretend_migrate_refused_on_unmarked_legacy_db(): void
    {
        $this->migrateLegacy();
        $this->insertSentinel();
        $before = $this->tables();

        $run = $this->artisan('migrate', ['--pretend']);
        $this->assertNotSame(0, $run['exit'], $this->describe($run));
        $this->assertStringContainsString('Refusing to migrate', $run['stdout'] . $run['stderr']);
        $this->assertSame($before, $this->tables());
        $this->assertSentinelPresent();
    }

    public function test_mark_refuses_incomplete_or_tampered_legacy(): void
    {
        $this->migrateLegacy(['--to=2026_11_04_008_idempotency_lease_token']);
        $incomplete = $this->artisan('cinema:baseline-mark');
        $this->assertSame(1, $incomplete['exit'], $this->describe($incomplete));
        $this->assertStringContainsString('Missing legacy migration', $incomplete['stdout'] . $incomplete['stderr']);
        $this->assertNotContains('migrations', $this->tables());

        $this->resetDatabase();
        $this->migrateLegacy();
        $this->assertSame(1, $this->pdo()->exec("UPDATE schema_migrations SET checksum = REPEAT('0', 64) LIMIT 1"));
        $tampered = $this->artisan('cinema:baseline-mark');
        $this->assertSame(1, $tampered['exit'], $this->describe($tampered));
        $this->assertStringContainsString('checksum mismatch', $tampered['stdout'] . $tampered['stderr']);
        $this->assertNotContains('migrations', $this->tables());
    }

    public function test_destructive_artisan_commands_prohibited_without_opt_in(): void
    {
        $this->migrateLegacy();
        $this->insertSentinel();
        $before = $this->tables();

        foreach (['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe'] as $command) {
            // Bỏ opt-in ở process con, giữ guard của process cha để dọn DB đã sở hữu.
            $run = $this->artisan($command, ['--force'], ['CINEMA_DESTRUCTIVE_DB_OK' => '']);
            $this->assertNotSame(0, $run['exit'], $command . ': ' . $this->describe($run));
            $this->assertStringContainsString(
                'This command is prohibited from running in this environment.',
                $run['stdout'] . $run['stderr'],
                $command . ': ' . $this->describe($run)
            );
            $this->assertSentinelPresent();
            $this->assertSame($before, $this->tables(), $command);
        }
    }

    public function test_nested_migrate_cannot_load_schema_onto_legacy_db(): void
    {
        $this->migrateLegacy();
        $this->insertSentinel();
        $before = $this->tables();
        $path = tempnam(sys_get_temp_dir(), 'p2-evil-schema-');
        $this->assertNotFalse($path);

        try {
            // Mô phỏng dump MySQL có thể xóa cả bảng được tham chiếu bởi khóa ngoại.
            $sql = "SET FOREIGN_KEY_CHECKS=0;\nDROP TABLE IF EXISTS cinemas;\nSET FOREIGN_KEY_CHECKS=1;\n";
            $this->assertSame(strlen($sql), file_put_contents($path, $sql));

            foreach (['migrate:fresh', 'migrate'] as $command) {
                $run = $this->artisan($command, ["--schema-path={$path}", '--force']);
                $this->assertNotSame(0, $run['exit'], $this->describe($run));
                $this->assertStringContainsString('Refusing to migrate', $run['stdout'] . $run['stderr']);
                $this->assertSentinelPresent();
                $this->assertSame($before, $this->tables(), $command);
            }
        } finally {
            unlink($path);
        }
    }

    public function test_migrate_proceeds_when_only_empty_repository_exists(): void
    {
        $install = $this->artisan('migrate:install');
        $this->assertSame(0, $install['exit'], $this->describe($install));
        $this->assertSame(['migrations'], $this->tables());
        $this->assertSame(0, $this->countRows('migrations'));

        $run = $this->artisan('migrate', ['--schema-path=/nonexistent/x.sql']);
        $this->assertNotSame(0, $run['exit'], $this->describe($run));
        $output = $run['stdout'] . $run['stderr'];
        $this->assertStringNotContainsString('Refusing to migrate', $output);
        $this->assertStringContainsString('mysql-schema.sql', $output);
        $this->assertSame(['migrations'], $this->tables());
    }

    private function assertExpectedMigrationHistory(): void
    {
        $rows = $this->pdo()->query('SELECT migration, batch FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(self::EXPECTED_MIGRATIONS, $rows);
    }

    /** @return list<array{version: string, checksum: string}> */
    private function legacyMigrationHistory(): array
    {
        return $this->pdo()->query('SELECT version, checksum FROM schema_migrations ORDER BY version')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<string> $arguments */
    private function migrateLegacy(array $arguments = []): void
    {
        $run = $this->cli([PHP_BINARY, 'bin/migrate.php', 'up', ...$arguments], ['CINEMA_APP_ENV' => 'test']);
        $this->assertSame(0, $run['exit'], $this->describe($run));
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function artisan(string $command, array $arguments = [], array $env = []): array
    {
        return $this->cli([PHP_BINARY, 'artisan', $command, '--no-interaction', ...$arguments], $env);
    }

    private function insertSentinel(): void
    {
        $this->pdo()->exec("INSERT INTO cinemas (code, name, address) VALUES ('P2-SENTINEL', 'Sentinel', 'Test')");
    }

    private function assertSentinelPresent(): void
    {
        $count = $this->pdo()->query("SELECT COUNT(*) FROM cinemas WHERE code = 'P2-SENTINEL'")->fetchColumn();
        $this->assertSame(1, (int) $count);
    }
}
