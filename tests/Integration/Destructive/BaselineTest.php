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
        ['migration' => '2026_11_29_000004_payment_provider_payos', 'batch' => 2],
        ['migration' => '2026_12_04_000005_drop_retired_tables', 'batch' => 2],
    ];

    /** Bảng migration 000005 xóa trên đường nâng cấp. */
    private const DROPPED_TABLES = ['auth_rate_limits', 'outbox_messages', 'job_batches'];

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
        $this->assertEqualsCanonicalizing(
            array_values(array_diff([...$before, ...self::FRAMEWORK_TABLES], self::DROPPED_TABLES)),
            $this->tables()
        );
        // Thay đổi schema của đường nâng cấp: hai CHECK provider nhận thêm payos và hai bảng cũ bị xóa.
        unset($legacySchema['auth_rate_limits'], $legacySchema['outbox_messages']);
        foreach (['payment_transactions', 'refunds'] as $table) {
            $legacySchema[$table] = str_replace(
                "_utf8mb4'fake'))",
                "_utf8mb4'fake',_utf8mb4'payos'))",
                $legacySchema[$table],
                $replaced
            );
            $this->assertSame(1, $replaced, "{$table}: fixture DB cũ phải còn CHECK ba provider");
        }
        $this->assertSame($legacySchema, $this->legacySnapshot());
        $this->assertSentinelPresent();
        $this->assertExpectedMigrationHistory();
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
        $this->migrateLegacy();
        $this->assertSame(1, $this->pdo()->exec(
            "DELETE FROM schema_migrations WHERE version = '2026_11_16_009_payment_provider_fake'"
        ));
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

    /**
     * DB cũ chưa đánh dấu: nạp dump (giữ lịch sử 001–009 trong `schema_migrations`), gỡ migration sau baseline có
     * đổi bảng cũ rồi bỏ bảng framework.
     */
    private function migrateLegacy(): void
    {
        $run = $this->artisan('migrate');
        $this->assertSame(0, $run['exit'], $this->describe($run));
        // Gỡ hai migration cuối (xóa bảng cũ, payos) để schema trở lại đúng như sau SQL 009.
        $rollback = $this->artisan('migrate:rollback', ['--step=2', '--force']);
        $this->assertSame(0, $rollback['exit'], $this->describe($rollback));
        foreach (self::FRAMEWORK_TABLES as $table) {
            $this->pdo()->exec("DROP TABLE `{$table}`");
        }
        $this->assertSame(9, $this->countRows('schema_migrations'));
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
