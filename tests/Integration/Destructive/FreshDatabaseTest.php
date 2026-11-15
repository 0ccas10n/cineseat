<?php

declare(strict_types=1);

namespace App\Tests\Integration\Destructive;

use App\Tests\Support\ProcessRunnerTrait;
use PDO;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

/**
 * @group destructive
 *
 * Hai ca cần database RỖNG (F1d S3, D1–D4): seed từ chối khi chưa migrate, và chu trình
 * migrate up → down → up. Chỉ chạy qua `phpunit.destructive.xml` trên disposable verify
 * stack (MySQL mới); suite mặc định loại cả thư mục lẫn group này.
 *
 * Mỗi test tự sở hữu DB: setUp chạy guard rồi yêu cầu DB rỗng, chỉ khi cả hai đạt mới nhận ownership;
 * tearDown chỉ reset DB đã sở hữu (guard chạy lại trước mọi DDL), kể cả khi test fail giữa chừng —
 * DB bị setUp từ chối không bao giờ bị xoá (D4 r14). Không phụ thuộc thứ tự chạy.
 */
final class FreshDatabaseTest extends TestCase
{
    use ProcessRunnerTrait;

    private const CLI_TIMEOUT_SEC = 120;
    private const MIGRATION_COUNT = 8;

    private ?PDO $pdo = null;
    /** true chỉ sau khi setUp qua guard và thấy DB rỗng; tearDown dựa vào cờ này trước mọi query/DDL. */
    private bool $ownsDatabase = false;

    protected function setUp(): void
    {
        $this->assertDestructiveGuard();
        $this->assertSame([], $this->tables(), 'destructive: DB phải rỗng khi bắt đầu test');
        $this->ownsDatabase = true;
    }

    protected function tearDown(): void
    {
        if (!$this->ownsDatabase) {
            // setUp đã từ chối (guard hoặc DB không rỗng): không query/DDL để giữ nguyên dữ liệu.
            $this->pdo = null;
            return;
        }

        try {
            $this->resetDatabase();
        } catch (AssertionFailedError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->fail('destructive reset lỗi: ' . $e::class . ': ' . $e->getMessage()
                . ($e->getPrevious() !== null ? '; previous: ' . $e->getPrevious()->getMessage() : ''));
        }
        $left = $this->tables();
        $this->assertSame([], $left, 'object còn sót: ' . implode(', ', $left));
        $this->pdo = null;
    }

    public function testSeedRefusesOnUnmigratedDatabase(): void
    {
        $run = $this->cli([PHP_BINARY, 'bin/seed.php', 'seed'], ['CINEMA_APP_ENV' => 'dev']);

        $this->assertNotSame(0, $run['exit'], $this->describe($run));
        $this->assertStringContainsString('migrate', $run['stderr']);
        $this->assertSame([], $this->tables(), 'seed không được tạo object nào trên DB chưa migrate');
    }

    public function testMigrateUpDownUpCycleOnFreshDatabase(): void
    {
        $up = $this->cli([PHP_BINARY, 'bin/migrate.php', 'up'], ['CINEMA_APP_ENV' => 'test']);
        $this->assertSame(0, $up['exit'], $this->describe($up));
        $after1 = $this->tables();
        foreach (['schema_migrations', 'cinemas', 'seat_holds', 'idempotency_keys', 'audit_logs'] as $table) {
            $this->assertContains($table, $after1);
        }
        $this->assertSame(self::MIGRATION_COUNT, $this->countRows('schema_migrations'));

        $down = $this->cli([PHP_BINARY, 'bin/migrate.php', 'down'], ['CINEMA_APP_ENV' => 'test']);
        $this->assertSame(0, $down['exit'], $this->describe($down));
        $afterDown = $this->tables();
        $this->assertSame([], array_values(array_diff($afterDown, ['schema_migrations'])));
        if (in_array('schema_migrations', $afterDown, true)) {
            $this->assertSame(0, $this->countRows('schema_migrations'));
        }

        $upAgain = $this->cli([PHP_BINARY, 'bin/migrate.php', 'up'], ['CINEMA_APP_ENV' => 'test']);
        $this->assertSame(0, $upAgain['exit'], $this->describe($upAgain));
        $this->assertSame($after1, $this->tables());
        $this->assertSame(self::MIGRATION_COUNT, $this->countRows('schema_migrations'));
    }

    /**
     * Regression D4 r14: setUp từ chối DB không rỗng thì tearDown không được xoá dữ liệu đó.
     * Chạy PHPUnit con thật cho test seed khi DB đã có bảng sentinel (filter chỉ nhắm test seed ⇒ không đệ quy).
     */
    public function testRejectedSetUpLeavesExistingDataUntouched(): void
    {
        $this->pdo()->exec('CREATE TABLE f1d_sentinel (id INT PRIMARY KEY)');
        $this->pdo()->exec('INSERT INTO f1d_sentinel (id) VALUES (1)');

        $child = $this->cli([
            PHP_BINARY, 'vendor/bin/phpunit', '-c', 'phpunit.destructive.xml', '--colors=never',
            '--filter', 'testSeedRefusesOnUnmigratedDatabase',
        ], []);

        $this->assertNotSame(0, $child['exit'], $this->describe($child));
        $this->assertStringContainsString('destructive: DB phải rỗng khi bắt đầu test', $child['stdout'], $this->describe($child));
        $this->assertStringContainsString('Failures: 1', $child['stdout'], $this->describe($child));
        $this->assertStringNotContainsString('destructive reset lỗi', $child['stdout'], $this->describe($child));
        $this->assertStringNotContainsString('object còn sót', $child['stdout'], $this->describe($child));
        $this->assertSame(['f1d_sentinel'], $this->tables(), 'dữ liệu bị setUp từ chối phải còn nguyên');
        $this->assertSame(1, $this->countRows('f1d_sentinel'));
    }

    /**
     * Guard D4 (fail, không skip). Env kiểm TRƯỚC khi mở kết nối ⇒ thiếu opt-in thì không chạm DB.
     */
    private function assertDestructiveGuard(): void
    {
        if (getenv('CINEMA_VERIFY_STACK') !== '1') {
            $this->fail('destructive guard: CINEMA_VERIFY_STACK phải = 1');
        }
        if (getenv('CINEMA_DESTRUCTIVE_DB_OK') !== '1') {
            $this->fail('destructive guard: CINEMA_DESTRUCTIVE_DB_OK phải = 1 (chỉ disposable verify stack)');
        }
        $expectedUuid = getenv('CINEMA_VERIFY_SERVER_UUID');
        if (!is_string($expectedUuid) || preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D', $expectedUuid) !== 1) {
            $this->fail('destructive guard: CINEMA_VERIFY_SERVER_UUID thiếu hoặc không phải UUID canonical');
        }

        $identity = $this->pdo()->query('SELECT DATABASE() AS db, @@server_uuid AS uuid')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($identity) || $identity['db'] !== 'cinema_booking_test') {
            $this->fail('destructive guard: DATABASE() phải = cinema_booking_test');
        }
        if ($identity['uuid'] !== $expectedUuid) {
            $this->fail('destructive guard: @@server_uuid khác CINEMA_VERIFY_SERVER_UUID');
        }
    }

    /**
     * Trả DB về rỗng. Guard chạy lại trước mọi DDL; FOREIGN_KEY_CHECKS luôn được bật lại
     * trong inner finally; lỗi DROP là lỗi gốc, lỗi bật lại FK chỉ đính kèm.
     */
    private function resetDatabase(): void
    {
        $this->assertDestructiveGuard();
        $views = $this->objects('VIEW');
        $tables = $this->objects('BASE TABLE');
        $this->pdo()->exec('SET FOREIGN_KEY_CHECKS=0');
        $primary = null;
        try {
            foreach ($views as $view) {
                $this->pdo()->exec("DROP VIEW `{$view}`");
            }
            foreach ($tables as $table) {
                $this->pdo()->exec("DROP TABLE `{$table}`");
            }
        } catch (\Throwable $e) {
            $primary = $e;
            throw $e;
        } finally {
            try {
                $this->pdo()->exec('SET FOREIGN_KEY_CHECKS=1');
            } catch (\Throwable $fk) {
                throw new \RuntimeException(
                    'reset: không bật lại FOREIGN_KEY_CHECKS' . ($primary !== null ? '; lỗi gốc: ' . $primary->getMessage() : ''),
                    0,
                    $primary ?? $fk
                );
            }
        }
    }

    /**
     * Mọi TABLE + VIEW của DB hiện tại (sort). Tên phải khớp ^[A-Za-z0-9_]+$ — khác ⇒ fail trước DROP.
     *
     * @return list<string>
     */
    private function tables(): array
    {
        return array_keys($this->fullTables());
    }

    /**
     * @return list<string>
     */
    private function objects(string $type): array
    {
        return array_keys(array_filter($this->fullTables(), static fn (string $t): bool => $t === $type));
    }

    /**
     * @return array<string, string> tên ⇒ Table_type, sort theo tên
     */
    private function fullTables(): array
    {
        $result = [];
        foreach ($this->pdo()->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $row) {
            $name = (string) $row[0];
            if (preg_match('/\A[A-Za-z0-9_]+\z/D', $name) !== 1) {
                $this->fail('destructive: tên object không hợp lệ: ' . json_encode($name));
            }
            $result[$name] = (string) $row[1];
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    private function countRows(string $table): int
    {
        return (int) $this->pdo()->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    }

    private function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = new PDO(
                sprintf(
                    'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
                    getenv('CINEMA_DB_HOST') ?: 'db',
                    getenv('CINEMA_DB_PORT') ?: '3306'
                ),
                getenv('CINEMA_DB_USER') ?: 'cinema_app',
                getenv('CINEMA_DB_PASSWORD') ?: '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        }
        return $this->pdo;
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $env
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function cli(array $command, array $env): array
    {
        $run = $this->runProcess($command, $env, [], self::CLI_TIMEOUT_SEC);
        if ($run['timedOut']) {
            $this->fail('CLI timeout ' . self::CLI_TIMEOUT_SEC . 's: ' . $this->describe($run));
        }
        return $run;
    }

    /**
     * @param array{exit: int|null, stdout: string, stderr: string} $run
     */
    private function describe(array $run): string
    {
        return 'exit=' . var_export($run['exit'], true) . "\nSTDOUT: {$run['stdout']}\nSTDERR: {$run['stderr']}";
    }
}
