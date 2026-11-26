<?php

declare(strict_types=1);

namespace App\Tests\Feature\Laravel;

use App\Tests\TestCase;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Symfony\Component\Process\Process;

final class BootTest extends TestCase
{
    public function test_app_boots_and_reads_cinema_env(): void
    {
        $this->assertSame('test', app()->environment());
        $this->assertSame('Asia/Ho_Chi_Minh', config('app.timezone'));
        $this->assertSame('+00:00', config('database.connections.mysql.timezone'));
    }

    public function test_debug_false_when_cinema_env_production(): void
    {
        // Boot trong tiến trình con để giữ nguyên môi trường của PHPUnit.
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            echo var_export(config('app.debug'), true);
            PHP;

        $process = new Process(
            [PHP_BINARY, '-r', $code],
            dirname(__DIR__, 3),
            ['CINEMA_APP_ENV' => 'production']
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode());
        $this->assertSame('false', $process->getOutput());
    }

    public function test_debug_off_in_production_no_trace(): void
    {
        config(['app.debug' => false]);
        Route::get('/__p1-boom', static fn () => throw new RuntimeException('p1-boom-secret'));

        $this->get('/__p1-boom')
            ->assertStatus(500)
            ->assertDontSee('p1-boom-secret', false)
            ->assertDontSee('#0 ', false)
            ->assertDontSee('RuntimeException', false);
    }

    public function test_global_middleware_excludes_mutating_and_cors(): void
    {
        $middleware = app(HttpKernel::class)->getGlobalMiddleware();

        $this->assertNotContains(TrimStrings::class, $middleware);
        $this->assertNotContains(ConvertEmptyStringsToNull::class, $middleware);
        $this->assertNotContains(HandleCors::class, $middleware);
        $this->assertNotContains(TrustProxies::class, $middleware);
    }

    public function test_session_and_cache_drivers_are_database(): void
    {
        $this->assertSame('database', config('session.driver'));
        $this->assertSame('cinema_session', config('session.cookie'));
        $this->assertSame('database', config('cache.default'));
    }

    public function test_domain_config_still_loadable(): void
    {
        $this->assertSame('cinema_session', config('cinema.app.session.cookie_name'));
    }

    public function test_up_route_not_registered(): void
    {
        $uris = array_map(static fn (RoutingRoute $route): string => $route->uri(), Route::getRoutes()->getRoutes());
        $this->assertNotContains('up', $uris);
    }

    public function test_storage_serve_routes_not_registered(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $this->assertStringStartsNotWith('storage.', (string) $route->getName());
            $this->assertStringStartsNotWith('storage/', $route->uri());
        }
    }

    public function test_dotenv_file_is_not_loaded(): void
    {
        $this->assertSame('.laravel-dotenv-disabled', app()->environmentFile());
        $this->assertFileDoesNotExist(app()->environmentFilePath());
    }
}
