<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Core\Request;
use App\Core\Router;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử seam dispatch của App\Core\Router.
 *
 * Theo thống nhất: test hành vi ở giao diện dispatch của Router, gồm
 * route hợp lệ, 404, 405 và URL có query string.
 * Mỗi test độc lập, không phụ thuộc global state; chỉ khởi tạo Router
 * trong test và truyền Request cụ thể qua Request::forTest().
 *
 * Hợp đồng mặc định (khi route file KHÔNG cung cấp handler riêng):
 * - Route hợp lệ: trả về whatever handler trả.
 * - Path không tồn tại: trả mảng ['status' => 404, 'method', 'path'].
 *   HTTP response code 404 đã được ghi qua http_response_code().
 * - Method không hỗ trợ: trả mảng ['status' => 405, 'method', 'path', 'allow' => [...]].
 *   HTTP response code 405 đã được ghi. Header Allow là chi tiết HTTP, sẽ
 *   được kiểm tra ở tầng integration (chạy qua Apache).
 */
final class RouterTest extends TestCase
{
    private function makeRequest(string $method, string $path, array $query = []): Request
    {
        return Request::forTest($method, $path, $query);
    }

    public function testDispatchInvokesHandlerForRegisteredGetRoute(): void
    {
        $router = new Router();
        $called = false;
        $router->get('/hello', function (Request $request) use (&$called) {
            $called = true;
            return 'ok';
        });

        $response = $router->dispatch($this->makeRequest('GET', '/hello'));

        $this->assertTrue($called, 'Handler phải được gọi cho GET /hello');
        $this->assertSame('ok', $response);
    }

    public function testDispatchReturns404PayloadForUnknownPath(): void
    {
        $router = new Router();

        $response = $router->dispatch($this->makeRequest('GET', '/khong-ton-tai'));

        $this->assertSame(404, http_response_code());
        $this->assertIsArray($response);
        $this->assertSame(404, $response['status']);
        $this->assertSame('GET', $response['method']);
        $this->assertSame('/khong-ton-tai', $response['path']);
    }

    public function testDispatchReturns405PayloadWithAllowListForUnsupportedMethod(): void
    {
        $router = new Router();
        $router->get('/items', fn() => 'list');

        $response = $router->dispatch($this->makeRequest('POST', '/items'));

        $this->assertSame(405, http_response_code());
        $this->assertIsArray($response);
        $this->assertSame(405, $response['status']);
        $this->assertSame('POST', $response['method']);
        $this->assertSame('/items', $response['path']);
        $this->assertSame(['GET'], $response['allow']);
    }

    public function testDispatchIgnoresQueryStringWhenMatchingRoute(): void
    {
        $router = new Router();
        $called = 0;
        $router->get('/search', function () use (&$called) {
            $called++;
            return 'ok';
        });

        $response = $router->dispatch($this->makeRequest('GET', '/search', ['q' => 'matrix']));

        $this->assertSame(1, $called, 'Phải match 1 lần dù URL có query string');
        $this->assertSame('ok', $response);
    }
}