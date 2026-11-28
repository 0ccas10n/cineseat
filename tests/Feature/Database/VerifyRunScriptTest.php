<?php

declare(strict_types=1);

namespace App\Tests\Feature\Database;

use App\Tests\Support\ProcessRunnerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Chốt của `scripts/verify_run.sh`. `php` giả đứng đầu `PATH` ghi lại rồi nuốt mọi lời gọi `artisan` và PHPUnit,
 * nên không ca nào ghi DB, kể cả ca đi hết các chốt; bước kiểm danh tính vẫn chạy PHP thật (chỉ đọc).
 * Chỉ chạy trên verify stack.
 */
final class VerifyRunScriptTest extends TestCase
{
    use ProcessRunnerTrait;

    private const SCRIPT = 'scripts/verify_run.sh';
    private const OTHER_UUID = '00000000-0000-0000-0000-000000000000';

    private const PHP_SHIM = <<<'SH'
        #!/bin/sh
        case "$1" in
            artisan|*vendor/bin/phpunit)
                echo "$*" >> "$SHIM_LOG"
                if [ "$1 $2" = "artisan migrate" ]; then exit "${SHIM_MIGRATE_EXIT:-0}"; fi
                exit 0
                ;;
        esac
        exec "$SHIM_REAL_PHP" "$@"
        SH;

    private string $shims = '';

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->assertNotEmpty(getenv('CINEMA_VERIFY_SERVER_UUID'));

        $this->shims = sys_get_temp_dir() . '/verify-shim-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($this->shims, 0700));
        $this->shim('php', self::PHP_SHIM);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->shims . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->shims)) {
            rmdir($this->shims);
        }
    }

    public function test_verified_target_migrates_then_seeds_then_tests(): void
    {
        $run = $this->script();

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame([
            'artisan migrate --no-interaction',
            'artisan db:seed --force --no-interaction',
            'vendor/bin/phpunit --display-skipped --filter VerifyRunScriptNeverMatches',
        ], $run['calls']);
    }

    public function test_failed_migrate_stops_before_seed(): void
    {
        $run = $this->script(['SHIM_MIGRATE_EXIT' => '1']);

        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertSame(['artisan migrate --no-interaction'], $run['calls']);
    }

    /** @return iterable<string, array{array<string,string>, list<string>, int, string}> */
    public static function refusals(): iterable
    {
        yield 'thiếu cờ verify' => [[], ['CINEMA_VERIFY_STACK'], 2, 'CINEMA_VERIFY_STACK is not 1'];
        yield 'môi trường production' => [['CINEMA_APP_ENV' => 'production'], [], 2, 'CINEMA_APP_ENV must be'];
        yield 'database dev' => [['CINEMA_DB_NAME' => 'cinema_booking'], [], 2, 'CINEMA_DB_NAME must be'];
        yield 'thiếu UUID' => [[], ['CINEMA_VERIFY_SERVER_UUID'], 2, 'must be explicitly set'];
        yield 'UUID sai dạng' => [['CINEMA_VERIFY_SERVER_UUID' => 'ABC'], [], 2, 'canonical lowercase UUID'];
        yield 'UUID của server khác' => [
            ['CINEMA_VERIFY_SERVER_UUID' => self::OTHER_UUID],
            [],
            2,
            'server UUID does not match',
        ];
        yield 'mật khẩu cần quote' => [['CINEMA_DB_PASSWORD' => 'a b'], [], 2, 'cần quote'];
        yield 'không kết nối được' => [
            ['CINEMA_DB_HOST' => '127.0.0.1', 'CINEMA_DB_PORT' => '1'],
            [],
            3,
            'identity connection/query failed',
        ];
        yield 'sai tài khoản' => [['CINEMA_DB_USER' => 'nobody_here'], [], 3, 'identity connection/query failed'];
    }

    /**
     * @param array<string,string> $env
     * @param list<string> $remove
     */
    #[DataProvider('refusals')]
    public function test_refuses_without_any_write(array $env, array $remove, int $exit, string $message): void
    {
        $this->assertRefused($this->script($env, $remove), $exit, $message);
    }

    /** `artisan migrate` nạp dump bằng client `mysql`: client tới server khác thì phải dừng. */
    public function test_refuses_when_mysql_client_reaches_another_server(): void
    {
        $this->shim('mysql', "#!/bin/sh\necho " . self::OTHER_UUID . "\n");

        $this->assertRefused($this->script(), 2, 'mysql client reaches a different server');
    }

    public function test_refuses_when_mysql_client_cannot_connect(): void
    {
        $this->shim('mysql', "#!/bin/sh\nexit 1\n");

        $this->assertRefused($this->script(), 3, 'mysql client identity query failed');
    }

    public function test_refuses_config_cache_override_before_connecting(): void
    {
        $cache = $this->shims . '/config.php';
        file_put_contents($cache, "<?php return [];\n");

        $run = $this->script(['APP_CONFIG_CACHE' => $cache, 'CINEMA_DB_HOST' => 'invalid.invalid']);

        $this->assertRefused($run, 2, 'config cache');
        $this->assertStringNotContainsString('database identity', $run['output']);
    }

    private function shim(string $name, string $script): void
    {
        $path = $this->shims . '/' . $name;
        $this->assertNotFalse(file_put_contents($path, $script . "\n"));
        $this->assertTrue(chmod($path, 0700));
    }

    /**
     * @param array<string,string> $env
     * @param list<string> $remove
     * @return array{exit: int|null, output: string, calls: list<string>}
     */
    private function script(array $env = [], array $remove = []): array
    {
        $log = $this->shims . '/calls.log';
        file_put_contents($log, '');
        $run = $this->runProcess(
            // `--filter` không khớp ca nào: dù shim hỏng cũng không kéo cả suite chạy lồng.
            ['sh', self::SCRIPT, '--filter', 'VerifyRunScriptNeverMatches'],
            $env + [
                'PATH' => $this->shims . ':' . getenv('PATH'),
                'SHIM_LOG' => $log,
                'SHIM_REAL_PHP' => PHP_BINARY,
            ],
            $remove,
            60
        );
        $this->assertFalse($run['timedOut'], $run['stdout'] . $run['stderr']);

        return [
            'exit' => $run['exit'],
            'output' => $run['stdout'] . $run['stderr'],
            'calls' => file($log, FILE_IGNORE_NEW_LINES) ?: [],
        ];
    }

    /** @param array{exit: int|null, output: string, calls: list<string>} $run */
    private function assertRefused(array $run, int $exit, string $message): void
    {
        $this->assertSame($exit, $run['exit'], $run['output']);
        $this->assertStringContainsString($message, $run['output']);
        $this->assertSame([], $run['calls'], 'Không được gọi artisan hay PHPUnit khi bị từ chối.');
    }
}
