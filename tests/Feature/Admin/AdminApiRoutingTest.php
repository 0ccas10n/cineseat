<?php

declare(strict_types=1);

namespace App\Tests\Feature\Admin;

use App\Http\LegacyBridge;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\LegacyHttpDispatch;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hợp đồng định tuyến của API quản trị đã chuyển sang Laravel: sai method, path lạ và body không phải
 * form giữ hành vi của Router cũ. Chỉ chạy trên verify stack; không ghi dữ liệu catalog.
 */
final class AdminApiRoutingTest extends TestCase
{
    use AuthFixtureTrait;
    use LegacyHttpDispatch;

    private bool $identityVerified = false;
    private ?Request $lastRequest = null;

    /** @var array{cookie:string,token:string} */
    private array $admin;

    /** @var array<string,int> */
    private array $baseline = [];

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();
        $this->baseline = $this->rowCounts();
        $this->identityVerified = true;

        $userId = $this->seedUserFixture('admin-routing-' . bin2hex(random_bytes(12)) . '@example.com', roleCode: 'admin');
        $this->trackUserId($userId);
        $session = $this->loginCookie($userId, $this->authPdo());
        $this->trackSessionId($session['visitorId']);
        $this->admin = ['cookie' => $session['cookie'], 'token' => $session['token']];
    }

    protected function tearDown(): void
    {
        if (!$this->identityVerified) {
            return;
        }
        $this->cleanupTracked();
        $this->assertSame($this->baseline, $this->rowCounts(), 'Không ca nào được để lại dữ liệu.');
    }

    /** Danh sách verb viết cứng, theo thứ tự Router cũ đăng ký. */
    public static function wrongMethods(): iterable
    {
        yield 'movies' => ['PUT', '/api/admin/movies', 'GET, POST'];
        yield 'movie detail' => ['POST', '/api/admin/movies/detail', 'GET'];
        yield 'movie update' => ['GET', '/api/admin/movies/update', 'POST'];
        yield 'movie archive' => ['DELETE', '/api/admin/movies/archive', 'POST'];
        yield 'rooms' => ['PATCH', '/api/admin/rooms', 'GET, POST'];
        yield 'room detail' => ['POST', '/api/admin/rooms/detail', 'GET'];
        yield 'seat map' => ['POST', '/api/admin/rooms/seats', 'GET'];
        yield 'room update' => ['GET', '/api/admin/rooms/update', 'POST'];
        yield 'seat update' => ['GET', '/api/admin/rooms/seats/update', 'POST'];
        yield 'showtimes' => ['PUT', '/api/admin/showtimes', 'GET, POST'];
        yield 'showtime detail' => ['POST', '/api/admin/showtimes/detail', 'GET'];
    }

    #[DataProvider('wrongMethods')]
    public function test_wrong_method_is_json_405_with_allow(string $method, string $path, string $allow): void
    {
        $response = $this->send($method, $path);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('{"ok":false,"error":"method_not_allowed"}', $response->getContent());
        $this->assertSame($allow, $response->headers->get('Allow'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public static function inexactPaths(): iterable
    {
        yield 'movies dấu / cuối' => ['GET', 'http://localhost/api/admin/movies/?page=1'];
        yield 'movies percent-encoded' => ['GET', '/api/admin/%6Dovies'];
        yield 'create dấu / cuối' => ['POST', 'http://localhost/api/admin/movies/?v=1'];
    }

    #[DataProvider('inexactPaths')]
    public function test_inexact_path_stays_forbidden_through_legacy_router(string $method, string $uri): void
    {
        $response = $this->send($method, $uri);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('{"ok":false,"error":"forbidden"}', $response->getContent());
        $this->assertTrue($this->lastRequest->attributes->has(LegacyBridge::LEGACY_RESPONSE_ATTRIBUTE));
    }

    /**
     * Mỗi payload đủ trường nhưng sai ở bước nghiệp vụ (422 hoặc 404) nếu JSON lọt vào parser;
     * id không tồn tại nên không ca nào ghi được dữ liệu ngoài fixture.
     */
    public static function jsonWrites(): iterable
    {
        $fields = ['title' => 'Phim JSON', 'original_title' => '', 'overview' => '', 'duration_minutes' => '0',
            'release_date' => '', 'age_rating' => '', 'poster_path' => '', 'status' => 'draft'];
        $missing = ['movie_id' => (string) PHP_INT_MAX, 'expected_updated_at' => ''];

        yield 'movie create' => ['/api/admin/movies', $fields];
        yield 'movie update' => ['/api/admin/movies/update', $missing + ['duration_minutes' => '90'] + $fields];
        yield 'movie archive' => ['/api/admin/movies/archive', $missing];

        $room = ['room_id' => (string) PHP_INT_MAX, 'expected_updated_at' => ''];
        yield 'room create' => ['/api/admin/rooms', ['cinema_id' => (string) PHP_INT_MAX, 'code' => 'PJ', 'name' => 'Phòng JSON',
            'row_count' => '0', 'col_count' => '1']];
        yield 'room update' => ['/api/admin/rooms/update', $room + ['code' => 'PJ', 'name' => 'Phòng JSON']];
        yield 'seat update' => ['/api/admin/rooms/seats/update', $room + ['action' => 'activate', 'seat_ids' => ['1']]];
    }

    /** @param array<string,mixed> $payload */
    #[DataProvider('jsonWrites')]
    public function test_json_body_is_ignored_like_legacy(string $path, array $payload): void
    {
        $response = $this->send(
            'POST',
            $path,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($payload, JSON_THROW_ON_ERROR)
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('{"ok":false,"error":"invalid_request"}', $response->getContent());
        $this->assertSame('application/json; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertFalse($this->lastRequest->attributes->has(LegacyBridge::LEGACY_RESPONSE_ATTRIBUTE));
    }

    /**
     * Một request của admin (kèm header CSRF đúng) qua kernel thật, trả response gốc.
     *
     * @param array<string,string> $server
     */
    private function send(string $method, string $uri, array $server = [], ?string $content = null): Response
    {
        $app = $this->bootLegacyApp($this->authPdo());
        // Dựng như front controller (`Request::capture()`): body JSON được nạp vào bag input của Laravel.
        $request = Request::createFromBase(SymfonyRequest::create(
            $uri,
            $method,
            [],
            ['cinema_session' => $this->admin['cookie']],
            [],
            $server + ['HTTP_X_CSRF_TOKEN' => $this->admin['token']],
            $content
        ));
        $this->lastRequest = $request;
        $kernel = $app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $this->rememberLegacySession($app['session']->driver()->getId());
        $this->releaseLegacyApp($app);

        return $response;
    }

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['users', 'user_sessions', 'movies', 'rooms', 'seats', 'showtimes'] as $table) {
            $counts[$table] = (int) $this->authPdo()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }

        return $counts;
    }
}
