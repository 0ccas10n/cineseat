<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\LaravelOverrideProbe;
use PDO;
use PHPUnit\Framework\AssertionFailedError;

trait DestructiveDatabaseTrait
{
    use ProcessRunnerTrait;

    private const CLI_TIMEOUT_SEC = 120;
    private const FRAMEWORK_TABLES = ['cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'sessions'];

    private ?PDO $pdo = null;
    /** true chỉ sau khi setUp qua guard và thấy DB rỗng; tearDown dựa vào cờ này trước mọi query/DDL. */
    private bool $ownsDatabase = false;

    protected function setUp(): void
    {
        $this->assertDestructiveGuard();
        $this->assertSchemaClientTarget();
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

    /**
     * Guard D4 (fail, không skip). Kiểm env và đường dẫn override trước khi mở kết nối.
     */
    private function assertDestructiveGuard(): void
    {
        if (getenv('CINEMA_VERIFY_STACK') !== '1') {
            $this->fail('destructive guard: CINEMA_VERIFY_STACK phải = 1');
        }
        if (getenv('CINEMA_DESTRUCTIVE_DB_OK') !== '1') {
            $this->fail('destructive guard: CINEMA_DESTRUCTIVE_DB_OK phải = 1 (chỉ disposable verify stack)');
        }
        if (getenv('CINEMA_DB_NAME') !== 'cinema_booking_test') {
            $this->fail('destructive guard: CINEMA_DB_NAME phải = cinema_booking_test');
        }
        $expectedUuid = getenv('CINEMA_VERIFY_SERVER_UUID');
        if (!is_string($expectedUuid) || preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D', $expectedUuid) !== 1) {
            $this->fail('destructive guard: CINEMA_VERIFY_SERVER_UUID thiếu hoặc không phải UUID canonical');
        }

        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $overrides = LaravelOverrideProbe::forApplication($app);
        if ($overrides !== []) {
            $this->fail('destructive guard: Laravel override không được phép: ' . implode(', ', $overrides));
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
     * `artisan migrate` nạp dump bằng client `mysql`: client phải tới đúng đích vừa kiểm. Chỉ kiểm trước khi
     * test ghi; dọn DB đi qua PDO nên không phụ thuộc client.
     */
    private function assertSchemaClientTarget(): void
    {
        $select = 'SELECT CONCAT_WS(0x7c, DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid)';
        $client = $this->runProcess([
            'mysql',
            '--user=' . (string) getenv('CINEMA_DB_USER'),
            '--host=' . (getenv('CINEMA_DB_HOST') ?: 'db'),
            '--port=' . (getenv('CINEMA_DB_PORT') ?: '3306'),
            '--ssl=off',
            '--batch',
            '--skip-column-names',
            '--database=cinema_booking_test',
            '--execute=' . $select,
        ], ['MYSQL_PWD' => (string) getenv('CINEMA_DB_PASSWORD')]);
        if ($client['exit'] !== 0 || trim($client['stdout']) !== $this->pdo()->query($select)->fetchColumn()) {
            $this->fail('destructive guard: client mysql không tới đúng đích đã kiểm');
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

    private function showCreate(string $table): string
    {
        $quoted = str_replace('`', '``', $table);
        $row = $this->pdo()->query("SHOW CREATE TABLE `{$quoted}`")->fetch(PDO::FETCH_NUM);
        $this->assertIsArray($row, "Thiếu DDL cho bảng {$table}");

        // Bộ đếm thay đổi khi chèn sentinel, không phải khi schema thay đổi.
        return preg_replace('/ AUTO_INCREMENT=\d+/', '', $row[1]);
    }

    /** @return array<string, string> */
    private function legacySnapshot(): array
    {
        $snapshot = [];
        foreach ($this->objects('BASE TABLE') as $table) {
            if (!in_array($table, self::FRAMEWORK_TABLES, true)) {
                $snapshot[$table] = $this->showCreate($table);
            }
        }

        return $snapshot;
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
        // Process con phải trỏ cùng DB mà PDO đã xác minh, kể cả khi caller truyền env riêng.
        $env['CINEMA_DB_HOST'] = getenv('CINEMA_DB_HOST') ?: 'db';
        $env['CINEMA_DB_PORT'] = getenv('CINEMA_DB_PORT') ?: '3306';
        $env['CINEMA_DB_NAME'] = 'cinema_booking_test';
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
