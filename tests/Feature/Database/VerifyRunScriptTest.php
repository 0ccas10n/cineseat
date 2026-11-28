<?php

declare(strict_types=1);

namespace App\Tests\Feature\Database;

use App\Tests\Support\ProcessRunnerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `scripts/verify_run.sh` phải từ chối trước khi migrate hay seed. Mọi ca ở đây dừng trước bước ghi; tham số
 * `--filter` không khớp ca nào để một lỗi chốt không kéo cả suite chạy lồng. Chỉ chạy trên verify stack.
 */
final class VerifyRunScriptTest extends TestCase
{
    use ProcessRunnerTrait;

    private const SCRIPT = 'scripts/verify_run.sh';

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->assertNotEmpty(getenv('CINEMA_VERIFY_SERVER_UUID'));
    }

    /** @return iterable<string, array{array<string,string>, list<string>, int, string}> */
    public static function refusals(): iterable
    {
        yield 'thiếu cờ verify' => [[], ['CINEMA_VERIFY_STACK'], 2, 'CINEMA_VERIFY_STACK is not 1'];
        yield 'môi trường production' => [['CINEMA_APP_ENV' => 'production'], [], 2, "CINEMA_APP_ENV must be"];
        yield 'database dev' => [['CINEMA_DB_NAME' => 'cinema_booking'], [], 2, 'CINEMA_DB_NAME must be'];
        yield 'thiếu UUID' => [[], ['CINEMA_VERIFY_SERVER_UUID'], 2, 'must be explicitly set'];
        yield 'UUID sai dạng' => [['CINEMA_VERIFY_SERVER_UUID' => 'ABC'], [], 2, 'canonical lowercase UUID'];
        yield 'UUID của server khác' => [
            ['CINEMA_VERIFY_SERVER_UUID' => '00000000-0000-0000-0000-000000000000'],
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
    public function test_refuses_before_migrating(array $env, array $remove, int $exit, string $message): void
    {
        $this->assertRefused($this->script($env, $remove), $exit, $message);
    }

    public function test_refuses_config_cache_override_before_connecting(): void
    {
        $cache = (string) tempnam(sys_get_temp_dir(), 'verify-config-');
        file_put_contents($cache, "<?php return [];\n");

        try {
            $run = $this->script(['APP_CONFIG_CACHE' => $cache, 'CINEMA_DB_HOST' => 'invalid.invalid'], []);
        } finally {
            unlink($cache);
        }

        $this->assertRefused($run, 2, 'config cache');
        $this->assertStringNotContainsString('database identity', $run['stdout'] . $run['stderr']);
    }

    public function test_writes_only_through_artisan_after_identity_check(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::SCRIPT);
        $identity = strpos($script, 'VerifyTarget::mismatch');
        $migrate = strpos($script, "php artisan migrate --no-interaction\n");
        $seed = strpos($script, "php artisan db:seed --force --no-interaction\n");

        $this->assertStringNotContainsString('php bin/', $script);
        $this->assertIsInt($identity);
        $this->assertIsInt($migrate);
        $this->assertIsInt($seed);
        $this->assertLessThan($migrate, $identity);
        $this->assertLessThan($seed, $migrate);
    }

    /**
     * @param array<string,string> $env
     * @param list<string> $remove
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function script(array $env, array $remove): array
    {
        return $this->runProcess(
            ['sh', self::SCRIPT, '--filter', 'VerifyRunScriptNeverMatches'],
            $env,
            $remove,
            60
        );
    }

    /** @param array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float} $run */
    private function assertRefused(array $run, int $exit, string $message): void
    {
        $output = $run['stdout'] . $run['stderr'];
        $this->assertFalse($run['timedOut'], $output);
        $this->assertSame($exit, $run['exit'], $output);
        $this->assertStringContainsString($message, $output);
        foreach (['=== migrate', '=== seed', '=== phpunit'] as $step) {
            $this->assertStringNotContainsString($step, $output);
        }
    }
}
