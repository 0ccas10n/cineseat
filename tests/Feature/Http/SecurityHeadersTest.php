<?php

declare(strict_types=1);

namespace App\Tests\Feature\Http;

use App\Http\Middleware\SecurityHeaders;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\DispatchesHttp;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\TestRequest as LegacyRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mọi response của kernel mang header bảo mật (M8a D1), kể cả trang lỗi và response do middleware chặn.
 * Chỉ chạy trên verify stack.
 */
final class SecurityHeadersTest extends TestCase
{
    use AuthFixtureTrait;
    use DispatchesHttp;

    private const DEFAULT_REFERRER = 'strict-origin-when-cross-origin';

    private bool $identityVerified = false;

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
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

    /** @return iterable<string, array{string, string, string, int, string}> */
    public static function requests(): iterable
    {
        $default = self::DEFAULT_REFERRER;

        yield 'trang chủ' => ['GET', '/', 'anon', 200, $default];
        yield 'health ngoài nhóm web' => ['GET', '/health', 'anon', 200, $default];
        yield 'API công khai' => ['GET', '/api/concessions', 'anon', 200, $default];
        yield 'trang 404' => ['GET', '/nope', 'anon', 404, $default];
        yield 'trang 405' => ['PUT', '/', 'anon', 405, $default];
        yield 'method lạ' => ['PROPFIND', '/', 'anon', 405, $default];
        yield 'API quản trị chưa đăng nhập' => ['GET', '/api/admin/movies', 'anon', 401, $default];
        yield 'chuyển về đăng nhập' => ['GET', '/admin', 'anon', 302, $default];
        yield 'trang 403' => ['GET', '/admin/x', 'customer', 403, $default];
        yield 'IPN bị từ chối' => ['POST', '/api/payments/fake/ipn', 'anon', 400, $default];
        yield 'API giữ ghế thiếu CSRF' => ['POST', '/api/holds', 'customer', 403, $default];
        // Header controller đã đặt được giữ nguyên.
        yield 'trang quay về từ cổng' => ['GET', '/payments/return', 'customer', 404, 'no-referrer'];
        yield 'trang vé' => ['GET', '/account/bookings', 'customer', 200, 'no-referrer'];
    }

    #[DataProvider('requests')]
    public function test_response_carries_security_headers(
        string $method,
        string $path,
        string $actor,
        int $status,
        string $referrer
    ): void {
        $response = $this->send($method, $path, $actor);

        $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSecurityHeaders($response, SecurityHeaders::contentSecurityPolicy(), $referrer);
    }

    public function test_middleware_is_outermost_global_middleware(): void
    {
        $app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);

        $this->assertSame(SecurityHeaders::class, $kernel->getGlobalMiddleware()[0] ?? null);
        $app->flush();
    }

    public function test_guest_view_page_blocks_remote_scripts(): void
    {
        $response = $this->send('GET', '/bookings/view', 'anon');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSecurityHeaders($response, SecurityHeaders::contentSecurityPolicy(true), 'no-referrer');
        $this->assertStringNotContainsString('cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js', (string) $response->getContent());
    }

    public function test_storage_failure_page_carries_security_headers(): void
    {
        $pdo = new FaultInjectingPdo(
            sprintf(
                'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
                getenv('CINEMA_DB_HOST') ?: 'db',
                getenv('CINEMA_DB_PORT') ?: '3306'
            ),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD')
        );
        $pdo->failExecute('/from `user_sessions`/i', 10, 1234);
        $log = (string) tempnam(sys_get_temp_dir(), 'm8a-headers-');
        $previous = ini_set('error_log', $log);

        try {
            $response = $this->send('GET', '/nope', 'customer', $pdo);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSecurityHeaders($response, SecurityHeaders::contentSecurityPolicy(), self::DEFAULT_REFERRER);
    }

    private function assertSecurityHeaders(Response $response, string $policy, string $referrer): void
    {
        $this->assertSame([$policy], $response->headers->all('content-security-policy'));
        $this->assertSame([$referrer], $response->headers->all('referrer-policy'));
        $this->assertSame(['nosniff'], $response->headers->all('x-content-type-options'));
        $this->assertSame(['DENY'], $response->headers->all('x-frame-options'));
    }

    private function send(string $method, string $path, string $actor, ?FaultInjectingPdo $pdo = null): Response
    {
        $cookies = [];
        if ($actor !== 'anon') {
            $userId = $this->seedUserFixture('headers-' . bin2hex(random_bytes(12)) . '@example.com', roleCode: $actor);
            $this->trackUserId($userId);
            $cookies = ['cinema_session' => $this->loginCookie($userId, $this->authPdo())['cookie']];
        }
        $this->dispatchLegacy(
            LegacyRequest::forTest($method, $path, [], [], ['REMOTE_ADDR' => '192.0.2.21'], $cookies),
            $pdo
        );
        $response = $this->legacyLastKernelResponse;
        $this->assertNotNull($response);

        return $response;
    }
}
