<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Core\Response;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử hợp đồng App\Core\Response.
 */
final class ResponseTest extends TestCase
{
    public function testOkFactorySets200AndBody(): void
    {
        $r = Response::ok('hello');
        $this->assertSame(200, $r->getStatus());
        $this->assertSame('hello', $r->getBody());
        $this->assertSame([], $r->getHeaders());
    }

    public function testServiceUnavailableFactorySets503(): void
    {
        $r = Response::serviceUnavailable('down');
        $this->assertSame(503, $r->getStatus());
        $this->assertSame('down', $r->getBody());
    }

    public function testNotFoundFactorySets404(): void
    {
        $r = Response::notFound('not found');
        $this->assertSame(404, $r->getStatus());
        $this->assertSame('not found', $r->getBody());
    }

    public function testMethodNotAllowedFactoryAddsAllowHeader(): void
    {
        $r = Response::methodNotAllowed('not allowed', ['GET', 'POST']);
        $this->assertSame(405, $r->getStatus());
        $this->assertSame('GET, POST', $r->getHeaders()['Allow']);
    }

    public function testWithHeaderImmutablyReturnsNewInstance(): void
    {
        $r1 = Response::ok('body');
        $r2 = $r1->withHeader('X-Custom', 'value');
        $this->assertNotSame($r1, $r2);
        $this->assertSame([], $r1->getHeaders());
        $this->assertSame('value', $r2->getHeaders()['X-Custom']);
    }

    public function testUnauthorizedFactorySets401(): void
    {
        $r = Response::unauthorized('auth required');
        $this->assertSame(401, $r->getStatus());
        $this->assertSame('auth required', $r->getBody());
        $this->assertSame([], $r->getHeaders());
    }

    public function testForbiddenFactorySets403(): void
    {
        $r = Response::forbidden('denied');
        $this->assertSame(403, $r->getStatus());
        $this->assertSame('denied', $r->getBody());
        $this->assertSame([], $r->getHeaders());
    }

    public function testTooManyRequestsFactorySets429AndRetryAfter(): void
    {
        $r = Response::tooManyRequests('slow down', 60);
        $this->assertSame(429, $r->getStatus());
        $this->assertSame('slow down', $r->getBody());
        $this->assertSame('60', $r->getHeaders()['Retry-After']);
    }

    public function testTooManyRequestsOmitsRetryAfterWhenZero(): void
    {
        $r = Response::tooManyRequests('slow down', 0);
        $this->assertSame(429, $r->getStatus());
        $this->assertArrayNotHasKey('Retry-After', $r->getHeaders());
    }

    public function testRedirectFactorySetsLocationAnd302ByDefault(): void
    {
        $r = Response::redirect('/login');
        $this->assertSame(302, $r->getStatus());
        $this->assertSame('/login', $r->getHeaders()['Location']);
        $this->assertSame('', $r->getBody());
    }

    public function testRedirectFactorySupportsCustomStatus(): void
    {
        $r = Response::redirect('/done', 303);
        $this->assertSame(303, $r->getStatus());
        $this->assertSame('/done', $r->getHeaders()['Location']);
    }
}
