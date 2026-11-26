<?php

declare(strict_types=1);

namespace App\Tests\Integration\Routing;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\LegacyHttpDispatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Kiểm tra phản hồi lỗi qua Router và bộ route thật. */
final class ApiErrorResponseTest extends TestCase
{
    use AuthFixtureTrait;
    use LegacyHttpDispatch;

    #[DataProvider('unknownApiPaths')]
    public function testUnknownApiPathIsJson404(string $method, string $path): void
    {
        $context = $this->context();
        $pdo = $this->authPdo();
        $sessionCount = $pdo->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn();

        $response = $this->router($context)->dispatch(Request::forTest($method, $path));

        $this->assertSame($sessionCount, $pdo->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn());
        $this->assertApiError($response, 404, 'not_found');
        $this->assertArrayNotHasKey('Set-Cookie', $context->attachSessionCookie($response)->getHeaders());
    }

    public static function unknownApiPaths(): iterable
    {
        yield 'GET API subpath' => ['GET', '/api/nope'];
        yield 'POST API subpath' => ['POST', '/api/nope'];
        yield 'bare API path' => ['GET', '/api'];
    }

    public function testWrongMethodOnApiRouteIsJson405(): void
    {
        $router = $this->router($this->context());
        $path = '/api/concessions';
        $allowed = array_keys($router->getRoutes()[$path]);
        $this->assertSame(['GET'], $allowed);

        $response = $router->dispatch(Request::forTest('DELETE', $path));

        $this->assertApiError($response, 405, 'method_not_allowed');
        $this->assertSame(implode(', ', $allowed), $response->getHeaders()['Allow'] ?? null);
    }

    public function testHtmlPathsKeepHtmlErrors(): void
    {
        $router = $this->router($this->context());
        $notFound = $router->dispatch(Request::forTest('GET', '/khong-co'));

        $this->assertIsString($notFound);
        $this->assertSame(404, http_response_code());
        $this->assertStringContainsString('<nav class="navbar', $notFound);
        $this->assertStringContainsString('<h2>Không tìm thấy trang</h2>', $notFound);

        $wrongMethod = $router->dispatch(Request::forTest('POST', '/'));

        $this->assertIsString($wrongMethod);
        $this->assertSame(405, http_response_code());
        $this->assertStringContainsString('<h2>Phương thức không được phép</h2>', $wrongMethod);
        $this->assertStringContainsString('<code>GET</code>', $wrongMethod);
    }

    public function testApiLikePrefixIsNotApi(): void
    {
        $router = $this->router($this->context());
        foreach (['/apix', '/api-docs'] as $path) {
            $response = $router->dispatch(Request::forTest('GET', $path));

            $this->assertIsString($response, $path);
            $this->assertSame(404, http_response_code());
            $this->assertStringContainsString('<h2>Không tìm thấy trang</h2>', $response);
        }
    }

    public function testAccountPathsUnchanged(): void
    {
        $context = $this->context();
        $pdo = $this->authPdo();
        // Giữ user, session và lần refresh trong cùng transaction để rollback.
        $pdo->beginTransaction();
        try {
            $userId = $this->seedUserFixture('f6-routing-' . bin2hex(random_bytes(10)) . '@example.com');
            $login = $this->loginCookie($userId, $pdo);
            $this->startLegacySession($login['cookie'], $pdo);
            $session = ['secret' => $login['cookie']];
            $request = Request::forTest(
                'GET',
                '/account/khong-co',
                cookies: ['cinema_session' => $session['secret']]
            );
            $response = $this->router($context)->dispatch($request);

            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(404, $response->getStatus());
            $this->assertSame('text/html; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
            $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
            $this->assertStringContainsString('<h2>Không tìm thấy trang</h2>', $response->getBody());
        } finally {
            $pdo->rollBack();
        }
    }

    private function context(): AppContext
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->assertVerifyDatabaseIdentity();

        $config = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $this->startLegacySession(null, $this->authPdo());
        return new AppContext($config, new Database(null, $this->authPdo()));
    }

    private function router(AppContext $context): Router
    {
        $router = new Router();
        $register = require dirname(__DIR__, 3) . '/routes/legacy.php';
        $register($router, $context);
        return $router;
    }

    private function assertApiError(mixed $response, int $status, string $error): void
    {
        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame($status, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame(
            ['ok' => false, 'error' => $error],
            json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)
        );
    }
}
