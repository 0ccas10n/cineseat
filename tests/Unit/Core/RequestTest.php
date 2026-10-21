<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Core\Request;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử hợp đồng App\Core\Request.
 *
 * Tập trung các method mới batch A (cookie, input, rawBody, IP, attributes).
 */
final class RequestTest extends TestCase
{
    public function testForTestBuildsImmutablyWithGivenValues(): void
    {
        $req = Request::forTest(
            'post',
            '/movies/42',
            ['q' => 'abc'],
            ['title' => 'Inception'],
            ['REMOTE_ADDR' => '127.0.0.1'],
            ['lang' => 'vi']
        );
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/movies/42', $req->getPath());
        $this->assertSame('abc', $req->getQuery('q'));
        $this->assertSame('Inception', $req->getPost('title'));
    }

    public function testGetHeaderReadsHttpServerKey(): void
    {
        $req = Request::forTest('GET', '/', [], [], [
            'HTTP_X_CUSTOM' => 'abc',
        ]);
        $this->assertSame('abc', $req->getHeader('X-Custom'));
        $this->assertNull($req->getHeader('X-Missing'));
    }

    public function testGetCookieReturnsValueWhenPresent(): void
    {
        $req = Request::forTest('GET', '/', [], [], [], [
            'cinema_session' => 'my_secret',
            'lang' => 'vi',
        ]);
        $this->assertSame('my_secret', $req->getCookie('cinema_session'));
        $this->assertSame('vi', $req->getCookie('lang'));
    }

    public function testGetCookieReturnsNullWhenAbsent(): void
    {
        $req = Request::forTest('GET', '/', [], [], [], []);
        $this->assertNull($req->getCookie('cinema_session'));
    }

    public function testGetInputPrefersPostThenQuery(): void
    {
        $req = Request::forTest(
            'POST',
            '/x',
            ['q' => 'from_query'],
            ['q' => 'from_post']
        );
        $this->assertSame('from_post', $req->getInput('q'),
            'POST phải thắng query khi cùng key');
    }

    public function testGetInputFallsBackToQuery(): void
    {
        $req = Request::forTest(
            'POST',
            '/x',
            ['q' => 'from_query'],
            []
        );
        $this->assertSame('from_query', $req->getInput('q'));
    }

    public function testGetInputReturnsDefaultWhenAbsent(): void
    {
        $req = Request::forTest('GET', '/');
        $this->assertSame('default', $req->getInput('missing', 'default'));
        $this->assertNull($req->getInput('missing'));
    }

    public function testGetClientIpReadsRemoteAddrOnly(): void
    {
        $req = Request::forTest('GET', '/', [], [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '99.99.99.99',
            'HTTP_CLIENT_IP' => '8.8.8.8',
        ]);
        $this->assertSame('10.0.0.1', $req->getClientIp(),
            'getClientIp chỉ đọc REMOTE_ADDR, KHÔNG tin forwarded/client IP headers');
    }

    public function testGetClientIpReturnsNullWhenAbsent(): void
    {
        $req = Request::forTest('GET', '/');
        $this->assertNull($req->getClientIp());
    }

    public function testWithAttributeReturnsNewInstanceAndPreservesOriginal(): void
    {
        $req1 = Request::forTest('GET', '/');
        $req2 = $req1->withAttribute('user_id', 42);
        $this->assertNotSame($req1, $req2, 'withAttribute phải trả instance mới (immutable)');
        $this->assertSame(42, $req2->getAttribute('user_id'));
        $this->assertNull($req1->getAttribute('user_id'),
            'Instance gốc KHÔNG bị mutate');
    }

    public function testWithAttributeChainsMultipleKeys(): void
    {
        $req = Request::forTest('GET', '/')
            ->withAttribute('user_id', 7)
            ->withAttribute('csrf_token', 'abc');
        $this->assertSame(7, $req->getAttribute('user_id'));
        $this->assertSame('abc', $req->getAttribute('csrf_token'));
    }

    public function testGetAttributeReturnsDefaultWhenMissing(): void
    {
        $req = Request::forTest('GET', '/');
        $this->assertSame('fallback', $req->getAttribute('missing', 'fallback'));
    }
}