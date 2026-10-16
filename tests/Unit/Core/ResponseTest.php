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
}
