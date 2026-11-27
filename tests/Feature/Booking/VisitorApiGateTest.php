<?php

declare(strict_types=1);

namespace App\Tests\Feature\Booking;

use App\Http\LegacyBridge;
use App\Http\Middleware\AdminExactPath;
use App\Http\Middleware\VisitorApiGate;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\LegacyHttpDispatch;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Route giữ ghế/đặt vé đã chuyển phải đi qua guard visitor của Laravel; path không đúng nguyên văn và
 * HEAD vẫn do Router cũ trả lời. Hành vi HTTP được ghim ở BookingHttpContractTest.
 */
final class VisitorApiGateTest extends TestCase
{
    use AuthFixtureTrait;
    use LegacyHttpDispatch;

    /** Kernel ghi hàng `sessions`: chỉ chạy khi đã xác minh đúng DB test của stack verify. */
    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();
    }

    /** @return iterable<string,array{string,string}> */
    public static function movedRoutes(): iterable
    {
        foreach ([
            ['GET', '/api/holds/current'],
            ['POST', '/api/holds'],
            ['POST', '/api/holds/replace'],
            ['POST', '/api/holds/release'],
            ['GET', '/api/bookings/current'],
            ['POST', '/api/bookings'],
            ['POST', '/api/bookings/cancel'],
        ] as [$method, $path]) {
            yield "$method $path" => [$method, $path];
        }
    }

    #[DataProvider('movedRoutes')]
    public function test_moved_route_runs_laravel_gate(string $method, string $path): void
    {
        $app = $this->bootLegacyApp($this->authPdo());
        $route = $this->match($app, $method, $path);
        $middleware = $app['router']->gatherRouteMiddleware($route);
        $controller = $route->getControllerClass();
        $this->releaseLegacyApp($app);

        $this->assertNotSame(LegacyBridge::class, $controller);
        $this->assertContains(VisitorApiGate::class, $middleware);
        $this->assertContains(AdminExactPath::class, $middleware);
        $this->assertNotContains(PreventRequestForgery::class, $middleware);
        $this->assertLessThan(
            array_search(VisitorApiGate::class, $middleware, true),
            array_search(AdminExactPath::class, $middleware, true),
            'Path không đúng nguyên văn phải rẽ sang Router cũ trước khi guard chạy.'
        );
    }

    public static function servedBy(): iterable
    {
        yield 'exact read' => ['GET', '/api/holds/current?showtime_id=x', false];
        yield 'head read' => ['HEAD', '/api/holds/current?showtime_id=1', true];
        yield 'encoded read' => ['GET', '/api/holds/%63urrent?showtime_id=1', true];
        yield 'anonymous write' => ['POST', '/api/holds', false];
        yield 'encoded write' => ['POST', '/api/holds/%72elease', true];
        yield 'exact booking read' => ['GET', '/api/bookings/current', false];
        yield 'head booking read' => ['HEAD', '/api/bookings/current?code=x', true];
        yield 'anonymous booking write' => ['POST', '/api/bookings/cancel', false];
        yield 'payment is served by laravel' => ['POST', '/api/bookings/pay', false];
    }

    #[DataProvider('servedBy')]
    public function test_response_comes_from_expected_stack(string $method, string $uri, bool $legacy): void
    {
        $app = $this->bootLegacyApp($this->authPdo());
        $request = Request::create($uri, $method);
        $kernel = $app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $this->rememberLegacySession($app['session']->driver()->getId());
        $this->releaseLegacyApp($app);

        $this->assertSame($legacy, $request->attributes->has(LegacyBridge::LEGACY_RESPONSE_ATTRIBUTE));
    }

    private function match(Application $app, string $method, string $path): Route
    {
        return $app['router']->getRoutes()->match(Request::create($path, $method));
    }
}
