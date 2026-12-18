<?php

declare(strict_types=1);

namespace App\Tests\Feature\Admin;

use App\Services\Auth\Permissions;
use App\Http\Controllers\UnmatchedController;
use App\Http\Middleware\ExactPath;
use App\Http\Middleware\AdminGate;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\DispatchesHttp;
use App\Tests\Support\RoleGuardFailingPdo;
use Closure;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guard của route quản trị đã chuyển sang Laravel: đăng nhập → quyền theo map config → CSRF.
 * Mọi assert chạy trên response gốc của kernel. Chỉ chạy trên verify stack; fixture dọn theo id.
 */
final class AdminGateTest extends TestCase
{
    use AuthFixtureTrait;
    use DispatchesHttp;

    private const PROBE_PATH = '/api/admin/gate-test-probe';

    /** Phản hồi của handler khi admin gọi không kèm input: [status, mã lỗi JSON hoặc null]. */
    private const ADMIN_EMPTY_INPUT = [
        'GET /admin/movies' => [200, null],
        'GET /admin/movies/import' => [200, null],
        'GET /admin/payments' => [200, null],
        'GET /api/admin/payments' => [200, null],
        'GET /api/admin/payments/detail' => [400, 'invalid_request'],
        'POST /api/admin/payments/requeue' => [400, 'invalid_request'],
        'POST /api/admin/payments/dismiss' => [400, 'invalid_request'],
        'POST /api/admin/payments/record-capture' => [400, 'invalid_request'],
        'POST /api/admin/payment-reviews/investigate' => [400, 'invalid_request'],
        'POST /api/admin/payment-reviews/resolve' => [400, 'invalid_request'],
        'POST /api/admin/refunds/request' => [400, 'invalid_request'],
        'POST /api/admin/refunds/approve' => [400, 'invalid_request'],
        'POST /api/admin/refunds/cancel' => [400, 'invalid_request'],
        'POST /api/admin/refunds/mark-processing' => [400, 'invalid_request'],
        'POST /api/admin/refunds/record-result' => [400, 'invalid_request'],
        'POST /api/admin/refunds/record-external' => [400, 'invalid_request'],
        'GET /admin' => [200, null],
        'GET /api/admin/dashboard' => [200, null],
        'GET /admin/bookings' => [200, null],
        'GET /api/admin/bookings' => [200, null],
        'GET /api/admin/bookings/detail' => [400, 'invalid_request'],
        'POST /api/admin/bookings/resend-mail' => [400, 'invalid_request'],
        'GET /admin/price-rules' => [200, null],
        'GET /api/admin/price-rules' => [200, null],
        'POST /api/admin/price-rules' => [400, 'invalid_request'],
        'POST /api/admin/price-rules/deactivate' => [400, 'invalid_request'],
        'GET /admin/concessions' => [200, null],
        'GET /api/admin/concessions' => [200, null],
        'POST /api/admin/concessions' => [400, 'invalid_request'],
        'POST /api/admin/concessions/update' => [400, 'invalid_request'],
        'GET /admin/audit-logs' => [200, null],
        'GET /api/admin/audit-logs' => [200, null],
        'GET /admin/failed-mails' => [200, null],
        'GET /api/admin/failed-mails' => [200, null],
        'POST /api/admin/failed-mails/retry' => [400, 'invalid_request'],
        'GET /admin/rooms' => [200, null],
        'GET /admin/showtimes' => [200, null],
        'GET /admin/showtimes/detail' => [404, null],
        'GET /admin/showtimes/create' => [200, null],
        'GET /api/admin/tmdb/search' => [400, 'invalid_request'],
        'GET /api/admin/tmdb/preview' => [400, 'invalid_request'],
        'GET /api/admin/tmdb/imported' => [200, null],
        'POST /api/admin/tmdb/import' => [400, 'invalid_request'],
        'GET /api/admin/movies' => [200, null],
        'POST /api/admin/movies' => [400, 'invalid_request'],
        'GET /api/admin/movies/detail' => [400, 'invalid_request'],
        'POST /api/admin/movies/update' => [400, 'invalid_request'],
        'POST /api/admin/movies/archive' => [400, 'invalid_request'],
        'POST /api/admin/movies/restore' => [400, 'invalid_request'],
        'GET /api/admin/rooms' => [200, null],
        'POST /api/admin/rooms' => [400, 'invalid_request'],
        'GET /api/admin/rooms/detail' => [400, 'invalid_request'],
        'GET /api/admin/rooms/seats' => [400, 'invalid_request'],
        'POST /api/admin/rooms/update' => [400, 'invalid_request'],
        'POST /api/admin/rooms/seats/update' => [400, 'invalid_request'],
        'GET /api/admin/showtimes' => [200, null],
        'POST /api/admin/showtimes' => [422, 'invalid_request'],
        'GET /api/admin/showtimes/detail' => [400, 'invalid_request'],
        'GET /api/admin/showtimes/day' => [200, null],
        'POST /api/admin/showtimes/publish' => [422, 'invalid_request'],
        'POST /api/admin/showtimes/update' => [422, 'invalid_request'],
        'POST /api/admin/showtimes/cancel' => [422, 'invalid_request'],
    ];

    private bool $identityVerified = false;
    private int $probeRuns = 0;

    /** @var list<string> method của handler probe đã chạy */
    private array $probeMethods = [];

    private ?Request $lastRequest = null;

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
    }

    protected function tearDown(): void
    {
        if (!$this->identityVerified) {
            return;
        }
        $this->cleanupTracked();
        $this->assertSame($this->baseline, $this->rowCounts(), 'Cleanup phải giữ nguyên dữ liệu có sẵn.');
    }

    public function test_admin_routes_require_admin_gate(): void
    {
        $moved = $this->movedRoutes();
        $this->assertNotSame([], $moved);

        // Mọi route quản trị trong bảng quyền: catalog và (từ M7) thanh toán, vận hành; staff không có quyền nào trong đó.
        $mapped = array_values(preg_grep(
            '#\A\S+ /(api/)?admin(/|\z)#',
            array_keys((array) $this->permissionConfig()['routes'])
        ));
        $covered = array_keys($moved);
        sort($mapped);
        sort($covered);
        $this->assertCount(62, $mapped);
        $this->assertSame($mapped, $covered, 'Mọi route quản trị chạy trên Laravel, đúng tập map.');

        foreach ($moved as $key => $middleware) {
            $this->assertContains(AdminGate::class, $middleware['gathered'], $key);
            $this->assertContains(ExactPath::class, $middleware['gathered'], $key);
            $this->assertContains(PreventRequestForgery::class, $middleware['excluded'], $key);
        }

        $guest = null;
        $customer = $this->authenticatedFixture('customer');
        $staff = $this->authenticatedFixture('staff');
        $locked = $this->authenticatedFixture('admin');
        $this->lockUser($locked['userId']);
        $admin = $this->authenticatedFixture('admin');

        foreach (array_keys($moved) as $key) {
            [$method, $path] = explode(' ', $key, 2);
            $api = str_starts_with($path, '/api/');
            foreach (['guest' => $guest, 'locked' => $locked] as $name => $who) {
                $response = $this->send($method, $path, $who);
                $this->assertSame($api ? 401 : 302, $response->getStatusCode(), "{$name} {$key}");
            }
            foreach (['customer' => $customer, 'staff' => $staff] as $name => $who) {
                $this->assertSame(403, $this->send($method, $path, $who)->getStatusCode(), "{$name} {$key}");
            }
            // Admin đi qua guard và tới đúng handler: status và mã lỗi với input rỗng được viết cứng.
            [$status, $error] = self::ADMIN_EMPTY_INPUT[$key];
            $response = $this->send($method, $path, $admin);
            $this->assertSame($status, $response->getStatusCode(), "admin {$key}");
            if ($error !== null) {
                $this->assertSame('{"ok":false,"error":"' . $error . '"}', $response->getContent(), "admin {$key}");
            }
        }
        $this->assertSame(array_keys($moved), array_values(array_intersect(array_keys($moved), array_keys(self::ADMIN_EMPTY_INPUT))));
        $this->assertCount(count($moved), self::ADMIN_EMPTY_INPUT);
    }

    public function test_admin_routes_are_not_served_by_fallback(): void
    {
        $app = $this->bootLegacyApp($this->authPdo());
        // Danh sách kỳ vọng lấy từ bảng quyền, độc lập với router.
        $expected = preg_grep('#\A\S+ /(api/)?admin/#', array_keys($app['config']['cinema.permissions.routes']));
        $this->assertGreaterThan(20, count($expected));
        foreach ($expected as $key) {
            [$method, $path] = explode(' ', $key, 2);
            $route = $app['router']->getRoutes()->match(Request::create($path, $method));
            $this->assertNotSame(UnmatchedController::class, $route->getControllerClass(), $key);
        }
        $this->releaseLegacyApp($app);
    }

    public function test_guest_gets_login_redirect_with_no_store(): void
    {
        $response = $this->send('GET', '/admin/movies', null);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->headers->get('Location'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('', $response->getContent());
    }

    public function test_guest_gets_401_json_from_api(): void
    {
        $response = $this->sendProbe('POST', null);

        $this->assertJsonBlocked($response, 401, 'unauthenticated');
    }

    public function test_locked_admin_mid_session_is_logged_out(): void
    {
        $admin = $this->authenticatedFixture('admin');
        $this->assertSame(200, $this->send('GET', '/admin/movies', $admin)->getStatusCode());

        $this->lockUser($admin['userId']);

        $oldId = (string) $this->sessionIdFromCookie($admin['cookie']);
        $blocked = $this->send('GET', '/admin/movies', $admin);
        $this->assertSame(302, $blocked->getStatusCode());
        // Phiên bị hủy: response phát ID mới và hàng phiên cũ không còn.
        $newCookie = '';
        foreach ($blocked->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'cinema_session') {
                $newCookie = (string) $cookie->getValue();
            }
        }
        $newId = $this->sessionIdFromCookie($newCookie);
        $this->assertNotNull($newId);
        $this->assertNotSame($oldId, $newId);
        $oldRows = $this->authPdo()->prepare('SELECT COUNT(*) FROM sessions WHERE id = ?');
        $oldRows->execute([$oldId]);
        $this->assertSame(0, (int) $oldRows->fetchColumn());
        // Mở khóa lại: cookie cũ vẫn bị từ chối vì phiên đã bị hủy, không chỉ bị chặn theo status.
        $this->authPdo()->prepare('UPDATE users SET status = ? WHERE id = ?')->execute(['active', $admin['userId']]);
        $this->assertSame(302, $this->send('GET', '/admin/movies', $admin)->getStatusCode());
        $this->assertJsonBlocked($this->sendProbe('GET', $admin), 401, 'unauthenticated');
    }

    public function test_forbidden_page_keeps_logged_in_nav_without_admin_links(): void
    {
        $customer = $this->authenticatedFixture('customer');

        $response = $this->send('GET', '/admin/movies', $customer);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $body = (string) $response->getContent();
        $this->assertStringContainsString('<h2>Không có quyền truy cập</h2>', $body);
        $this->assertStringContainsString('href="/logout"', $body);
        $this->assertStringNotContainsString('href="/admin', $body);
        $this->assertStringNotContainsString('admin-movies.js', $body);
    }

    public function test_misconfigured_permission_never_allows(): void
    {
        $admin = $this->authenticatedFixture('admin');

        // Route thiếu trong map.
        $config = $this->permissionConfig();
        unset($config['routes']['GET /admin/movies']);
        $response = $this->send('GET', '/admin/movies', $admin, configure: static function (Application $app) use ($config): void {
            $app->instance(Permissions::class, new Permissions($config));
        });
        $this->assertSame(403, $response->getStatusCode());

        // Role admin bị rút hết quyền trong config.
        $config = $this->permissionConfig();
        $config['roles']['admin'] = [];
        $response = $this->send('GET', '/admin/movies', $admin, configure: static function (Application $app) use ($config): void {
            $app->instance(Permissions::class, new Permissions($config));
        });
        $this->assertSame(403, $response->getStatusCode());

        // Role admin không có trong config.
        $config = $this->permissionConfig();
        unset($config['roles']['admin']);
        $response = $this->send('GET', '/admin/movies', $admin, configure: static function (Application $app) use ($config): void {
            $app->instance(Permissions::class, new Permissions($config));
        });
        $this->assertSame(403, $response->getStatusCode());
    }

    /** Permission không khai báo trong config: app dừng ngay lúc boot provider, không thành "cho qua". */
    public function test_undeclared_permission_stops_application_boot(): void
    {
        $config = $this->permissionConfig();
        $config['routes']['GET /admin/movies'] = 'catalog.unknown';
        /** @var Application $app */
        $app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($config): void {
            $app['config']->set('cinema.permissions', $config);
        });

        try {
            $app->make(HttpKernel::class)->bootstrap();
            $this->fail('Boot phải ném lỗi cấu hình quyền.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('unknown permission', $error->getMessage());
        } finally {
            $this->releaseLegacyApp($app);
        }
    }

    public function test_forbidden_checked_before_csrf(): void
    {
        $customer = $this->authenticatedFixture('customer');

        $this->assertJsonBlocked($this->sendProbe('POST', $customer, token: false), 403, 'forbidden');
    }

    public function test_csrf_not_bypassed_by_same_origin_header(): void
    {
        $admin = $this->authenticatedFixture('admin');

        $response = $this->sendProbe('POST', $admin, token: false, server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertJsonBlocked($response, 403, 'invalid_csrf');
    }

    public function test_csrf_token_in_query_rejected(): void
    {
        $admin = $this->authenticatedFixture('admin');

        $response = $this->sendProbe('POST', $admin, token: false, query: '?_token=' . $admin['token']);

        $this->assertJsonBlocked($response, 403, 'invalid_csrf');
    }

    public static function badBodyTokens(): iterable
    {
        yield 'sai' => [str_repeat('x', 40)];
        yield 'rỗng' => [''];
        yield 'mảng' => [['x']];
    }

    #[DataProvider('badBodyTokens')]
    public function test_bad_body_token_wins_over_correct_header(string|array $bodyToken): void
    {
        $admin = $this->authenticatedFixture('admin');

        $response = $this->sendProbe('POST', $admin, body: ['_token' => $bodyToken]);

        $this->assertJsonBlocked($response, 403, 'invalid_csrf');
    }

    public function test_empty_session_token_never_passes(): void
    {
        $admin = $this->authenticatedFixture('admin');
        $this->putLegacySessionValues($admin['cookie'], ['_token' => '']);

        $this->assertJsonBlocked(
            $this->sendProbe('POST', $admin, token: false, body: ['_token' => '']),
            403,
            'invalid_csrf'
        );
        $this->assertSame(0, $this->probeRuns);
    }

    public function test_valid_header_or_body_token_passes(): void
    {
        $admin = $this->authenticatedFixture('admin');

        $this->assertSame(200, $this->sendProbe('POST', $admin)->getStatusCode());
        $this->assertSame(
            200,
            $this->sendProbe('POST', $admin, token: false, body: ['_token' => $admin['token']])->getStatusCode()
        );
        $this->assertSame(2, $this->probeRuns);
    }

    public function test_token_in_json_body_is_ignored(): void
    {
        $admin = $this->authenticatedFixture('admin');
        $json = json_encode(['_token' => $admin['token']], JSON_THROW_ON_ERROR);
        $type = ['CONTENT_TYPE' => 'application/json'];

        $this->assertJsonBlocked(
            $this->sendProbe('POST', $admin, token: false, server: $type, content: $json),
            403,
            'invalid_csrf'
        );
        $this->assertSame(200, $this->sendProbe('POST', $admin, server: $type, content: $json)->getStatusCode());
    }

    public static function storageFaults(): iterable
    {
        yield 'đọc visitor' => [RoleGuardFailingPdo::LOAD_SESSION];
        yield 'gia hạn visitor' => [RoleGuardFailingPdo::REFRESH_SESSION];
        yield 'tra role' => [RoleGuardFailingPdo::ROLE_LOOKUP];
    }

    #[DataProvider('storageFaults')]
    public function test_storage_failure_returns_json_503_for_api_and_html_503_for_page(string $kind): void
    {
        foreach (['api', 'page'] as $target) {
            $admin = $this->authenticatedFixture('admin');
            // Lần gia hạn trước đã quá 60 giây để request thật sự UPDATE visitor.
            $this->authPdo()->prepare('UPDATE user_sessions SET expires_at = UTC_TIMESTAMP(6) + INTERVAL 1 HOUR WHERE id = ?')
                ->execute([$admin['sessionId']]);
            $fault = new RoleGuardFailingPdo($this->dsn(), $kind);

            [$response, $log] = $this->captureLog(fn (): Response => $target === 'api'
                ? $this->sendProbe('GET', $admin, pdo: $fault)
                : $this->send('GET', '/admin/movies', $admin, pdo: $fault));

            $this->assertSame(1, $fault->triggerCount, "{$kind} {$target}");
            if ($target === 'api') {
                $this->assertJsonBlocked($response, 503, 'service_unavailable');
            } else {
                $this->assertSame(503, $response->getStatusCode());
                $this->assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
                $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
                $this->assertStringContainsString('Service Unavailable', (string) $response->getContent());
                $this->assertStringNotContainsString('admin-movies.js', (string) $response->getContent());
            }
            $this->assertStringNotContainsString(RoleGuardFailingPdo::MESSAGE_MARKER, (string) $response->getContent());
            $this->assertStringNotContainsString(RoleGuardFailingPdo::MESSAGE_MARKER, $log);
        }
        $this->assertSame(0, $this->probeRuns, 'Handler không được chạy khi guard lỗi storage.');
    }

    /** Lỗi bảng `sessions` xảy ra trước guard: giữ trang 503 chung, kể cả với API (hành vi hiện nay). */
    public function test_session_store_failure_keeps_generic_html_503(): void
    {
        $admin = $this->authenticatedFixture('admin');
        $fault = new RoleGuardFailingPdo($this->dsn(), RoleGuardFailingPdo::SESSION_STORE);

        [$response, $log] = $this->captureLog(fn (): Response => $this->sendProbe('GET', $admin, pdo: $fault));

        $this->assertGreaterThanOrEqual(1, $fault->triggerCount);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame(0, $this->probeRuns);
        $this->assertStringNotContainsString(RoleGuardFailingPdo::MESSAGE_MARKER, (string) $response->getContent() . $log);
    }

    /** Lỗi lúc lưu phiên xảy ra sau handler: vẫn trang 503 chung, không lộ chi tiết. */
    public function test_session_save_failure_returns_generic_html_503(): void
    {
        $admin = $this->authenticatedFixture('admin');
        $fault = new RoleGuardFailingPdo($this->dsn(), RoleGuardFailingPdo::SESSION_SAVE);

        [$response, $log] = $this->captureLog(fn (): Response => $this->sendProbe('POST', $admin, pdo: $fault));

        $this->assertGreaterThanOrEqual(1, $fault->triggerCount);
        $this->assertSame(1, $this->probeRuns);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString(RoleGuardFailingPdo::MESSAGE_MARKER, (string) $response->getContent() . $log);
    }

    public static function pathVariants(): iterable
    {
        yield 'chuẩn' => ['GET', '/admin/movies', 200];
        yield 'HEAD' => ['HEAD', '/admin/movies', 200];
        yield 'dấu / cuối' => ['GET', 'http://localhost/admin/movies/?v=1', 403];
        yield 'percent-encoded' => ['GET', '/admin/%6Dovies', 403];
    }

    #[DataProvider('pathVariants')]
    public function test_only_exact_path_is_handled_by_controller(string $method, string $uri, int $status): void
    {
        $admin = $this->authenticatedFixture('admin');

        $this->assertSame($status, $this->send($method, $uri, $admin)->getStatusCode());
        // Guest vẫn bị chặn ở mọi biến thể.
        $this->assertSame(302, $this->send($method, $uri, null)->getStatusCode());
    }

    public function test_wrong_method_is_guarded_then_405(): void
    {
        $this->assertSame(302, $this->send('PUT', '/admin/movies', null)->getStatusCode());
        $customer = $this->authenticatedFixture('customer');
        $this->assertSame(403, $this->send('PUT', '/admin/movies', $customer)->getStatusCode());

        $response = $this->send('PUT', '/admin/movies', $this->authenticatedFixture('admin'));

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET', $response->headers->get('Allow'));
        $this->assertStringContainsString('<code>GET</code>', (string) $response->getContent());
    }

    public function test_admin_shell_lists_existing_pages_with_search_and_avatar(): void
    {
        $body = (string) $this->send('GET', '/admin/movies', $this->authenticatedFixture('admin'))->getContent();

        $this->assertSame(1, preg_match('#<nav[^>]*aria-label="Menu quản trị"[^>]*>(.*?)</nav>#s', $body, $nav));
        preg_match_all('#<a class="nav-link[^"]*"(?: aria-current="page")? href="([^"]+)">([^<]+)</a>#', $nav[1], $links);
        $this->assertSame([
            '/admin', '/admin/movies', '/admin/showtimes', '/admin/rooms', '/admin/bookings', '/admin/payments',
            '/admin/price-rules', '/admin/concessions', '/staff/checkin', '/admin/failed-mails', '/admin/audit-logs',
        ], $links[1]);
        $this->assertSame([
            'Tổng quan', 'Phim', 'Suất chiếu', 'Phòng chiếu', 'Đơn vé', 'Thanh toán',
            'Giá vé', 'Bắp nước', 'Check-in', 'Mail lỗi', 'Nhật ký',
        ], $links[2]);
        $this->assertStringContainsString('aria-current="page" href="/admin/movies"', $nav[1]);
        $this->assertSame(1, preg_match('#<form[^>]*role="search"[^>]*action="/admin/bookings"[^>]*method="get"#', $body));
        $this->assertStringContainsString('name="q"', $body);
        $this->assertSame(1, preg_match('#class="cb-avatar"[^>]*>[^<]+</span>#u', $body));
    }

    public function test_staff_shell_has_only_checkin_and_no_search(): void
    {
        $body = (string) $this->send('GET', '/staff/checkin', $this->authenticatedFixture('staff'))->getContent();

        $this->assertSame(1, preg_match('#<nav[^>]*aria-label="Menu quản trị"[^>]*>(.*?)</nav>#s', $body, $nav));
        preg_match_all('#href="([^"]+)"#', $nav[1], $links);
        $this->assertSame(['/staff/checkin'], $links[1]);
        $this->assertStringNotContainsString('role="search"', $body);
    }

    /** Đủ năm trang admin: mất một mục trong `AllowedMethods` thì sai method thành 404 thay vì 405. */
    public static function adminPages(): iterable
    {
        yield 'phim' => ['/admin/movies'];
        yield 'phòng' => ['/admin/rooms'];
        yield 'danh sách suất' => ['/admin/showtimes'];
        yield 'chi tiết suất' => ['/admin/showtimes/detail'];
        yield 'tạo suất' => ['/admin/showtimes/create'];
    }

    #[DataProvider('adminPages')]
    public function test_wrong_method_on_every_admin_page_is_405(string $path): void
    {
        $response = $this->send('PUT', $path, $this->authenticatedFixture('admin'));

        $this->assertSame(405, $response->getStatusCode(), $path);
        $this->assertSame('GET', $response->headers->get('Allow'), $path);
        $this->assertStringContainsString('<code>GET</code>', (string) $response->getContent(), $path);
    }

    public static function overrideAttempts(): iterable
    {
        yield 'header' => [['HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT'], []];
        yield 'tham số _method' => [[], ['_method' => 'PUT']];
    }

    /**
     * @param array<string,string> $server
     * @param array<string,string> $body
     */
    #[DataProvider('overrideAttempts')]
    public function test_method_override_cannot_switch_handler(array $server, array $body): void
    {
        $admin = $this->authenticatedFixture('admin');

        $response = $this->sendProbe('POST', $admin, body: $body, server: $server, alsoRegister: ['PUT']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['POST'], $this->probeMethods);
    }

    /**
     * Route admin Laravel đang phục vụ.
     *
     * @return array<string,array{gathered:list<mixed>,excluded:list<mixed>}>
     */
    private function movedRoutes(?Application $app = null): array
    {
        $owned = $app === null;
        $app ??= $this->bootLegacyApp($this->authPdo());
        $moved = [];
        foreach ($app['router']->getRoutes() as $route) {
            $uri = $route->uri();
            if (!preg_match('#\A(api/)?admin(/|\z)#', $uri) || $route->getControllerClass() === UnmatchedController::class) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $moved["{$method} /{$uri}"] = [
                    'gathered' => array_values($route->gatherMiddleware()),
                    'excluded' => array_values($route->excludedMiddleware()),
                ];
            }
        }
        if ($owned) {
            $this->releaseLegacyApp($app);
        }

        return $moved;
    }

    /** Route thử chỉ có trong test, đi đúng chuỗi middleware của route admin. */
    private function sendProbe(
        string $method,
        ?array $who,
        bool $token = true,
        array $body = [],
        array $server = [],
        ?string $content = null,
        string $query = '',
        ?PDO $pdo = null,
        array $alsoRegister = []
    ): Response {
        $methods = [$method, ...$alsoRegister];
        $config = $this->permissionConfig();
        foreach ($methods as $registered) {
            $config['routes'][$registered . ' ' . self::PROBE_PATH] = 'catalog.manage';
        }

        return $this->send(
            $method,
            self::PROBE_PATH . $query,
            $who,
            $token,
            $body,
            $server,
            $content,
            function (Application $app) use ($config, $methods): void {
                $app->instance(Permissions::class, new Permissions($config));
                foreach ($methods as $registered) {
                    $app['router']->middleware(['web', ExactPath::class, AdminGate::class])
                        ->withoutMiddleware(PreventRequestForgery::class)
                        ->match([$registered], self::PROBE_PATH, function () use ($registered) {
                            $this->probeRuns++;
                            $this->probeMethods[] = $registered;

                            return response('{"ok":true}', 200, ['Content-Type' => 'application/json; charset=utf-8']);
                        });
                }
            },
            $pdo
        );
    }

    /**
     * Một request qua kernel thật, trả response gốc. `$token` = true thì gắn header CSRF đúng của phiên.
     *
     * @param array{userId:int,sessionId:int,cookie:string,token:string}|null $who
     */
    private function send(
        string $method,
        string $uri,
        ?array $who,
        bool $token = true,
        array $body = [],
        array $server = [],
        ?string $content = null,
        ?Closure $configure = null,
        ?PDO $pdo = null
    ): Response {
        $app = $this->bootLegacyApp($pdo ?? $this->authPdo());
        if ($configure !== null) {
            $configure($app);
        }
        if ($who !== null && $token) {
            $server += ['HTTP_X_CSRF_TOKEN' => $who['token']];
        }
        $request = Request::create(
            $uri,
            $method,
            $body,
            $who === null ? [] : ['cinema_session' => $who['cookie']],
            [],
            $server,
            $content
        );
        $this->lastRequest = $request;
        $kernel = $app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $this->rememberLegacySession($app['session']->driver()->getId());
        $this->releaseLegacyApp($app);

        return $response;
    }

    /** @return array{0:Response,1:string} */
    private function captureLog(Closure $callback): array
    {
        $file = tempnam(sys_get_temp_dir(), 'admin-gate-log-');
        $previous = ini_set('error_log', (string) $file);
        try {
            $response = $callback();

            return [$response, (string) file_get_contents((string) $file)];
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink((string) $file);
        }
    }

    private function assertJsonBlocked(Response $response, int $status, string $error): void
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame('{"ok":false,"error":"' . $error . '"}', $response->getContent());
    }

    /** @return array{userId:int,sessionId:int,cookie:string,token:string} */
    private function authenticatedFixture(string $roleCode): array
    {
        $userId = $this->seedUserFixture(
            'admin-gate-' . bin2hex(random_bytes(12)) . '@example.com',
            roleCode: $roleCode
        );
        $this->trackUserId($userId);
        $session = $this->loginCookie($userId, $this->authPdo());
        $this->trackSessionId($session['visitorId']);

        return [
            'userId' => $userId,
            'sessionId' => $session['visitorId'],
            'cookie' => $session['cookie'],
            'token' => $session['token'],
        ];
    }

    private function lockUser(int $userId): void
    {
        $this->authPdo()->prepare('UPDATE users SET status = ? WHERE id = ?')->execute(['locked', $userId]);
    }

    /** @return array<string,mixed> */
    private function permissionConfig(): array
    {
        return require dirname(__DIR__, 3) . '/config/cinema/permissions.php';
    }

    private function dsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT')
        );
    }

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['users', 'user_roles', 'user_sessions', 'movies', 'rooms', 'seats', 'showtimes', 'showtime_seats'] as $table) {
            $counts[$table] = (int) $this->authPdo()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }

        return $counts;
    }
}
