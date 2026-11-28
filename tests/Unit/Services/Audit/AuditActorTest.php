<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services\Audit;

use App\Core\AppContext;
use App\Core\Database;
use App\Services\Audit\AuditActor;
use Illuminate\Http\Request as HttpRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * AuditActor (F1b): bất biến kind ↔ userId, cắt IP, và request id phía server của AppContext.
 * Không DB: `new Database()` không config sẽ ném nếu có chỗ nào thử kết nối.
 */
final class AuditActorTest extends TestCase
{
    public function testValidKindsAreAccepted(): void
    {
        $this->assertSame('user', (new AuditActor('user', 5, null, null))->kind);
        $this->assertSame('staff', (new AuditActor('staff', 7, 'abc', '203.0.113.0'))->kind);
        $this->assertNull((new AuditActor('guest', null, null, null))->userId);
        $this->assertNull((new AuditActor('system', null, null, null))->userId);
    }

    /**
     * @return iterable<string, array{string, ?int, ?string, ?string}>
     */
    public static function invalidActors(): iterable
    {
        yield 'unknown kind admin' => ['admin', 1, null, null];
        yield 'empty kind' => ['', null, null, null];
        yield 'user without id' => ['user', null, null, null];
        yield 'staff without id' => ['staff', null, null, null];
        yield 'staff zero id' => ['staff', 0, null, null];
        yield 'user negative id' => ['user', -3, null, null];
        yield 'guest with id' => ['guest', 1, null, null];
        yield 'system with id' => ['system', 1, null, null];
        yield 'request id too long' => ['system', null, str_repeat('a', 65), null];
        yield 'request id with space' => ['system', null, 'bad id', null];
        yield 'request id empty' => ['system', null, '', null];
        yield 'ip too long' => ['system', null, null, str_repeat('1', 46)];
    }

    #[DataProvider('invalidActors')]
    public function testInvalidActorIsRejected(string $kind, ?int $userId, ?string $requestId, ?string $ip): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AuditActor($kind, $userId, $requestId, $ip);
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function ipCases(): iterable
    {
        yield 'ipv4 /24' => ['203.0.113.77', '203.0.113.0'];
        yield 'ipv6 /48' => ['2001:db8:abcd:12::1', '2001:db8:abcd::'];
        yield 'ipv4-mapped' => ['::ffff:198.51.100.9', '198.51.100.0'];
        yield 'garbage' => ['not-an-ip', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
    }

    #[DataProvider('ipCases')]
    public function testTruncateIp(?string $raw, ?string $expected): void
    {
        $this->assertSame($expected, AuditActor::truncateIp($raw));
    }

    public function testForRequestUsesRemoteAddrAndIgnoresForwardedFor(): void
    {
        $request = HttpRequest::create('/x', 'POST', server: [
            'REMOTE_ADDR' => '203.0.113.77',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.1',
        ]);

        $actor = AuditActor::forRequest($request, 'req123', 'staff', 9);

        $this->assertSame('staff', $actor->kind);
        $this->assertSame(9, $actor->userId);
        $this->assertSame('req123', $actor->requestId);
        $this->assertSame('203.0.113.0', $actor->ipTruncated);
    }

    public function testAppContextRequestIdIsStablePerInstanceAndUniqueAcrossInstances(): void
    {
        $first = new AppContext([], new Database());
        $second = new AppContext([], new Database());

        $id = $first->requestId();
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $id);
        $this->assertSame($id, $first->requestId());
        $this->assertNotSame($id, $second->requestId());
    }

    public function testForRequestUsesAppContextRequestId(): void
    {
        $context = new AppContext([], new Database());
        // Request::create() luôn điền REMOTE_ADDR; ca này cần request không có địa chỉ.
        $request = HttpRequest::create('/');
        $request->server->remove('REMOTE_ADDR');
        $actor = AuditActor::forRequest($request, $context->requestId(), 'staff', 7);

        $this->assertSame($context->requestId(), $actor->requestId);
        $this->assertNull($actor->ipTruncated);
    }
}
