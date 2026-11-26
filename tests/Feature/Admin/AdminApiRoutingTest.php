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
        yield 'publish' => ['GET', '/api/admin/showtimes/publish', 'POST'];
        yield 'showtime update' => ['DELETE', '/api/admin/showtimes/update', 'POST'];
        yield 'cancel' => ['GET', '/api/admin/showtimes/cancel', 'POST'];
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
        yield 'rooms dấu / cuối' => ['GET', 'http://localhost/api/admin/rooms/?page=1'];
        yield 'seat map percent-encoded' => ['GET', '/api/admin/rooms/%73eats?room_id=1'];
        yield 'seat update dấu / cuối' => ['POST', 'http://localhost/api/admin/rooms/seats/update/?v=1'];
        yield 'showtimes percent-encoded' => ['GET', '/api/admin/%73howtimes'];
    }

    public static function inexactPages(): iterable
    {
        yield 'rooms dấu / cuối' => ['http://localhost/admin/rooms/?page=1'];
        yield 'rooms percent-encoded' => ['/admin/%72ooms'];
        yield 'showtime create dấu / cuối' => ['http://localhost/admin/showtimes/create/?v=1'];
        yield 'showtime detail percent-encoded' => ['/admin/showtimes/%64etail?showtime_id=1'];
    }

    #[DataProvider('inexactPages')]
    public function test_inexact_page_path_stays_forbidden_through_legacy_router(string $uri): void
    {
        $response = $this->send('GET', $uri);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('<h2>Không có quyền truy cập</h2>', (string) $response->getContent());
        $this->assertTrue($this->lastRequest->attributes->has(LegacyBridge::LEGACY_RESPONSE_ATTRIBUTE));
    }

    /** Dữ liệu rạp chỉ đổi trong transaction của PDO dùng chung và được rollback, không lộ ra ngoài ca. */
    public function test_room_page_renders_cinema_labels_and_empty_notice(): void
    {
        $pdo = $this->authPdo();
        $pdo->beginTransaction();
        try {
            $pdo->exec('UPDATE cinemas SET is_active = 0');
            $empty = (string) $this->send('GET', '/admin/rooms')->getContent();

            $code = 'P6-' . bin2hex(random_bytes(4));
            $pdo->prepare('INSERT INTO cinemas (code, name, address, is_active) VALUES (?, ?, ?, 1)')
                ->execute([$code, 'Rạp <b>&', 'Địa chỉ thử']);
            $id = (int) $pdo->lastInsertId();
            $listed = (string) $this->send('GET', '/admin/rooms')->getContent();
        } finally {
            $pdo->rollBack();
        }

        $this->assertStringContainsString('id="admin-room-no-cinema">Chưa có rạp nào đang hoạt động nên chưa tạo được phòng.', $empty);
        $this->assertStringNotContainsString('admin-room-no-cinema', $listed);
        $this->assertStringContainsString(
            '<option value="' . $id . '">Rạp &lt;b&gt;&amp; (' . $code . ')</option>',
            $listed
        );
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
    public static function writablePages(): iterable
    {
        yield 'movies' => ['/admin/movies', '[admin.movies.page] csrf token unavailable'];
        yield 'rooms' => ['/admin/rooms', '[admin.rooms.page] page unavailable'];
        yield 'showtime detail' => ['/admin/showtimes/detail?showtime_id=1', '[admin.showtimes.page] csrf token unavailable'];
        yield 'showtime create' => ['/admin/showtimes/create', '[admin.showtimes.page] create form unavailable'];
    }

    /** Phiên hỏng (token không phải chuỗi): trang 503 `no-store` như route cũ, không 500. */
    #[DataProvider('writablePages')]
    public function test_broken_session_token_makes_writable_page_503(string $uri, string $log): void
    {
        $this->putLegacySessionValues($this->admin['cookie'], ['_token' => ['x']]);
        $file = (string) tempnam(sys_get_temp_dir(), 'admin-page-log-');
        $previous = ini_set('error_log', $file);
        try {
            $response = $this->send('GET', $uri);
            $logged = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($file);
        }

        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('Service Unavailable', (string) $response->getContent());
        $this->assertStringContainsString($log, $logged);
    }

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

        // POST suất chiếu báo lỗi parse bằng 422.
        $schedule = ['starts_at' => '2031-01-01T10:00:00Z', 'sales_open_at' => '2030-12-01T10:00:00Z',
            'sales_close_at' => '2031-01-01T09:00:00Z', 'format' => '2D', 'language' => 'vi', 'cleanup_minutes' => '15'];
        $target = ['showtime_id' => (string) PHP_INT_MAX];
        yield 'showtime create' => ['/api/admin/showtimes',
            ['movie_id' => (string) PHP_INT_MAX, 'room_id' => (string) PHP_INT_MAX] + $schedule, 422];
        yield 'showtime update' => ['/api/admin/showtimes/update',
            $target + ['expected_updated_at' => '2030-01-01T00:00:00.000000Z'] + $schedule, 422];
        yield 'publish' => ['/api/admin/showtimes/publish', $target, 422];
        yield 'cancel' => ['/api/admin/showtimes/cancel', $target, 422];
    }

    /** @param array<string,mixed> $payload */
    #[DataProvider('jsonWrites')]
    public function test_json_body_is_ignored_like_legacy(string $path, array $payload, int $status = 400): void
    {
        $response = $this->send(
            'POST',
            $path,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($payload, JSON_THROW_ON_ERROR)
        );

        $this->assertSame($status, $response->getStatusCode());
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
