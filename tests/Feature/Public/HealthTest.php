<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Http\Controllers\Public\HealthController;
use App\Tests\TestCase;
use Error;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;

/** `GET /health`: 200 khi đọc được DB, 503 che mọi chi tiết khi không. */
final class HealthTest extends TestCase
{
    public function test_health_is_served_by_laravel(): void
    {
        $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/health'));

        $this->assertSame(HealthController::class, $route->getControllerClass());
    }

    public function test_head_is_405_with_allow(): void
    {
        $this->call('HEAD', '/health')->assertStatus(405)->assertHeader('Allow', 'GET')
            ->assertHeaderMissing('Set-Cookie');
    }

    public function test_returns_200_with_database_time(): void
    {
        $response = $this->get('/health')->assertOk();

        $response->assertSee('OK')->assertSee('Health');
        $this->assertMatchesRegularExpression(
            '#<code>\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}</code>#',
            (string) $response->getContent()
        );
    }

    public function test_health_creates_no_session_and_no_visitor(): void
    {
        $statements = [];
        DB::listen(static function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->get('/health')->assertOk()->assertHeaderMissing('Set-Cookie');

        $this->assertSame([], array_values(preg_grep('/`(user_)?sessions`/', $statements)));
    }

    public function test_unreachable_database_returns_503_without_details(): void
    {
        config([
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => 1,
            'database.connections.mysql.database' => 'secret-db',
            'database.connections.mysql.password' => 'super-secret-password-XYZ',
            'database.connections.mysql.options' => [PDO::ATTR_TIMEOUT => 1],
        ]);
        DB::purge('mysql');

        $body = (string) $this->get('/health')->assertStatus(503)->getContent();

        $this->assertStringContainsString('503', $body);
        $this->assertStringContainsString('Service Unavailable', $body);
        foreach (['super-secret-password-XYZ', 'password', 'SQLSTATE', 'PDOException', 'secret-db',
            '127.0.0.1', 'localhost', 'Trace'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_other_throwable_returns_503_without_details(): void
    {
        // `Error` không bị Laravel bọc thành QueryException như `Exception`.
        DB::connection()->setPdo(new class extends PDO {
            public function __construct()
            {
                parent::__construct('sqlite::memory:');
            }

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                throw new Error('some-secret-12345');
            }
        })->setReadPdo(null);
        $file = (string) tempnam(sys_get_temp_dir(), 'health-other-');
        $previous = ini_set('error_log', $file);

        try {
            $body = (string) $this->get('/health')->assertStatus(503)->getContent();
            $log = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }

        $this->assertStringNotContainsString('some-secret-12345', $body);
        $this->assertStringContainsString('[health] unexpected failure: class=Error', $log);
        $this->assertStringNotContainsString('some-secret-12345', $log);
    }

    /** F1c D11: message của exception (PII/token) không được vào log, chỉ có `ExceptionSummary`. */
    public function test_database_failure_log_has_summary_not_message(): void
    {
        DB::connection()->setPdo(new class extends PDO {
            public function __construct()
            {
                parent::__construct('sqlite::memory:');
            }

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                throw new PDOException(
                    "SQLSTATE[23000]: Duplicate entry 'f1c.sentinel@example.test' token=f1cHEALTHSENT"
                );
            }
        })->setReadPdo(null);
        $file = (string) tempnam(sys_get_temp_dir(), 'f1c-health-');
        $previous = ini_set('error_log', $file);

        try {
            $this->get('/health')->assertStatus(503);
            $log = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }

        $this->assertStringContainsString('[health] DB failure: class=Illuminate\\Database\\QueryException', $log);
        $this->assertStringNotContainsString('f1c.sentinel@example.test', $log);
        $this->assertStringNotContainsString('f1cHEALTHSENT', $log);
    }
}
