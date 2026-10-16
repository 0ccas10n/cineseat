<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử hook before trên App\Core\Router (mục 1 yêu cầu giai đoạn 2).
 */
final class RouterBeforeHookTest extends TestCase
{
    public function testBeforeHookReturningNullContinuesDispatch(): void
    {
        $router = new Router();
        $router->before(static fn(Request $r) => null);
        $router->get('/x', static fn() => 'handler-result');

        $result = $router->dispatch(Request::forTest('GET', '/x'));
        $this->assertSame('handler-result', $result);
    }

    public function testBeforeHookReturningResponseStopsDispatchAndReturnsResponse(): void
    {
        $router = new Router();
        $hookCalled = false;
        $handlerCalled = false;

        $router->before(static function (Request $r) use (&$hookCalled): Response {
            $hookCalled = true;
            return Response::serviceUnavailable('blocked-by-hook');
        });
        $router->get('/x', static function () use (&$handlerCalled) {
            $handlerCalled = true;
            return 'handler-must-not-run';
        });

        $result = $router->dispatch(Request::forTest('GET', '/x'));

        $this->assertTrue($hookCalled, 'Hook before phải được gọi');
        $this->assertFalse($handlerCalled, 'Route handler KHÔNG được gọi khi hook trả Response');
        $this->assertInstanceOf(Response::class, $result);
        $this->assertSame(503, $result->getStatus());
        $this->assertSame('blocked-by-hook', $result->getBody());
    }

    public function testBeforeHooksRunInRegistrationOrder(): void
    {
        $router = new Router();
        $order = [];

        $router->before(static function () use (&$order) {
            $order[] = 'hook1';
            return null;
        });
        $router->before(static function () use (&$order) {
            $order[] = 'hook2';
            return null;
        });
        $router->get('/x', static function () use (&$order) {
            $order[] = 'handler';
            return 'ok';
        });

        $router->dispatch(Request::forTest('GET', '/x'));
        $this->assertSame(['hook1', 'hook2', 'handler'], $order);
    }

    public function testFirstHookReturningResponseShortCircuitsRemainingHooksAndHandler(): void
    {
        $router = new Router();
        $hook2Called = false;
        $handlerCalled = false;

        $router->before(static fn() => Response::ok('from-hook1'));
        $router->before(static function () use (&$hook2Called) {
            $hook2Called = true;
            return null;
        });
        $router->get('/x', static function () use (&$handlerCalled) {
            $handlerCalled = true;
            return 'never';
        });

        $result = $router->dispatch(Request::forTest('GET', '/x'));
        $this->assertFalse($hook2Called);
        $this->assertFalse($handlerCalled);
        $this->assertSame('from-hook1', $result->getBody());
    }
}
