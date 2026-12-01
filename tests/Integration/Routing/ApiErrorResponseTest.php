<?php

declare(strict_types=1);

namespace App\Tests\Integration\Routing;

use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\DispatchesHttp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Kiểm tra phản hồi lỗi qua kernel và bộ route thật. */
final class ApiErrorResponseTest extends TestCase
{
    use AuthFixtureTrait;
    use DispatchesHttp;

    #[DataProvider('unknownApiPaths')]
    public function testUnknownApiPathIsJson404(string $method, string $path): void
    {
        $this->assertVerifyStack();
        $pdo = $this->authPdo();
        $sessionCount = $pdo->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn();

        $response = $this->dispatchLegacy(Request::forTest($method, $path), $pdo);

        $this->assertSame($sessionCount, $pdo->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn());
        $this->assertApiError($response, 404, 'not_found');
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
    }

    public static function unknownApiPaths(): iterable
    {
        yield 'GET API subpath' => ['GET', '/api/nope'];
        yield 'POST API subpath' => ['POST', '/api/nope'];
        yield 'bare API path' => ['GET', '/api'];
    }

    public function testWrongMethodOnApiRouteIsJson405(): void
    {
        $this->assertVerifyStack();

        $response = $this->dispatchLegacy(Request::forTest('DELETE', '/api/concessions'), $this->authPdo());

        $this->assertApiError($response, 405, 'method_not_allowed');
        $this->assertSame('GET', $response->getHeaders()['Allow'] ?? null);
    }

    public function testHtmlPathsKeepHtmlErrors(): void
    {
        $this->assertVerifyStack();

        $notFound = $this->dispatchLegacy(Request::forTest('GET', '/khong-co'), $this->authPdo());

        $this->assertSame(404, $notFound->getStatus());
        $this->assertStringContainsString('<nav class="navbar', $notFound->getBody());
        $this->assertStringContainsString('<h2>Không tìm thấy trang</h2>', $notFound->getBody());

        $wrongMethod = $this->dispatchLegacy(Request::forTest('POST', '/'), $this->authPdo());

        $this->assertSame(405, $wrongMethod->getStatus());
        $this->assertStringContainsString('<h2>Phương thức không được phép</h2>', $wrongMethod->getBody());
        $this->assertStringContainsString('<code>GET</code>', $wrongMethod->getBody());
    }

    public function testApiLikePrefixIsNotApi(): void
    {
        $this->assertVerifyStack();
        foreach (['/apix', '/api-docs'] as $path) {
            $response = $this->dispatchLegacy(Request::forTest('GET', $path), $this->authPdo());

            $this->assertSame(404, $response->getStatus(), $path);
            $this->assertStringContainsString('<h2>Không tìm thấy trang</h2>', $response->getBody());
        }
    }

    public function testAccountPathsUnchanged(): void
    {
        $this->assertVerifyStack();
        $pdo = $this->authPdo();
        // Giữ user, session và lần refresh trong cùng transaction để rollback.
        $pdo->beginTransaction();
        try {
            $userId = $this->seedUserFixture('f6-routing-' . bin2hex(random_bytes(10)) . '@example.com');
            $login = $this->loginCookie($userId, $pdo);
            $session = ['secret' => $login['cookie']];
            $request = Request::forTest(
                'GET',
                '/account/khong-co',
                cookies: ['cinema_session' => $session['secret']]
            );
            $response = $this->dispatchLegacy($request, $pdo);

            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(404, $response->getStatus());
            $this->assertSame('text/html; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
            $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
            $this->assertStringContainsString('<h2>Không tìm thấy trang</h2>', $response->getBody());
        } finally {
            $pdo->rollBack();
        }
    }

    private function assertVerifyStack(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->assertVerifyDatabaseIdentity();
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
