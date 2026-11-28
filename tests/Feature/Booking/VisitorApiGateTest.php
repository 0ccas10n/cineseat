<?php

declare(strict_types=1);

namespace App\Tests\Feature\Booking;

use App\Http\Controllers\UnmatchedController;
use App\Http\Middleware\ExactPath;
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
 * Route giữ ghế/đặt vé phải đi qua guard visitor; path không đúng nguyên văn và `HEAD` bị từ chối như path
 * không có route. Hành vi HTTP được ghim ở BookingHttpContractTest.
 */
final class VisitorApiGateTest extends TestCase
{
    use AuthFixtureTrait;
    use LegacyHttpDispatch;

    private bool $identityVerified = false;

    /** Kernel ghi hàng `sessions`: chỉ chạy khi đã xác minh đúng DB test của stack verify. */
    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();
        $this->identityVerified = true;
    }

    protected function tearDown(): void
    {
        if ($this->identityVerified) {
            $this->cleanupTracked();
        }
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

        $this->assertNotSame(UnmatchedController::class, $controller);
        $this->assertContains(VisitorApiGate::class, $middleware);
        $this->assertContains(ExactPath::class, $middleware);
        $this->assertNotContains(PreventRequestForgery::class, $middleware);
        $this->assertLessThan(
            array_search(VisitorApiGate::class, $middleware, true),
            array_search(ExactPath::class, $middleware, true),
            'Path không đúng nguyên văn phải bị từ chối trước khi guard chạy.'
        );
    }

    /** Status phân biệt controller thật (422/401) với việc bị từ chối như path không có route (404/405). */
    public static function servedBy(): iterable
    {
        yield 'exact read' => ['GET', '/api/holds/current?showtime_id=x', 422];
        yield 'head read' => ['HEAD', '/api/holds/current?showtime_id=1', 405];
        yield 'encoded read' => ['GET', '/api/holds/%63urrent?showtime_id=1', 404];
        yield 'anonymous write' => ['POST', '/api/holds', 401];
        // Khách có phiên và token: path đúng sẽ vào controller, path mã hóa phải 404.
        yield 'encoded write' => ['POST', '/api/holds/%72elease', 404, true];
        yield 'exact booking read' => ['GET', '/api/bookings/current', 422];
        yield 'head booking read' => ['HEAD', '/api/bookings/current?code=x', 405];
        yield 'anonymous booking write' => ['POST', '/api/bookings/cancel', 401];
        yield 'payment has its own controller' => ['POST', '/api/bookings/pay', 401];
    }

    #[DataProvider('servedBy')]
    public function test_response_comes_from_expected_handler(
        string $method,
        string $uri,
        int $status,
        bool $guest = false
    ): void {
        $session = $guest ? $this->guestCookie($this->authPdo()) : null;
        $app = $this->bootLegacyApp($this->authPdo());
        $request = Request::create(
            $uri,
            $method,
            cookies: $session === null ? [] : ['cinema_session' => $session['cookie']],
            server: $session === null ? [] : ['HTTP_X_CSRF_TOKEN' => $session['token']]
        );
        $kernel = $app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $this->rememberLegacySession($app['session']->driver()->getId());
        $this->releaseLegacyApp($app);

        $this->assertSame($status, $response->getStatusCode());
    }

    private function match(Application $app, string $method, string $path): Route
    {
        return $app['router']->getRoutes()->match(Request::create($path, $method));
    }
}
