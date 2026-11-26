<?php

declare(strict_types=1);

namespace App\Tests\Feature\Admin;

use App\Core\Permissions;
use App\Http\LegacyBridge;
use App\Http\Middleware\AdminExactPath;
use App\Http\Middleware\AdminGate;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\LegacyHttpDispatch;
use App\Tests\Support\RoleGuardFailingPdo;
use Closure;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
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
    use LegacyHttpDispatch;

    private const PROBE_PATH = '/api/admin/gate-test-probe';

    /** Route trong map `catalog.manage` chưa chuyển sang Laravel; P6 rút dần tới rỗng. */
    private const NOT_YET_MOVED = [
        'GET /admin/showtimes', 'GET /admin/showtimes/detail', 'GET /admin/showtimes/create', 'GET /admin/rooms',
        'GET /api/admin/showtimes', 'POST /api/admin/showtimes', 'GET /api/admin/showtimes/detail',
        'POST /api/admin/showtimes/publish', 'POST /api/admin/showtimes/update', 'POST /api/admin/showtimes/cancel',
        'GET /api/admin/movies', 'POST /api/admin/movies', 'GET /api/admin/movies/detail',
        'POST /api/admin/movies/update', 'POST /api/admin/movies/archive',
        'GET /api/admin/rooms', 'POST /api/admin/rooms', 'GET /api/admin/rooms/detail', 'GET /api/admin/rooms/seats',
        'POST /api/admin/rooms/update', 'POST /api/admin/rooms/seats/update',
    ];

    private bool $identityVerified = false;
    private int $probeRuns = 0;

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

        $catalog = [];
        foreach ((array) $this->permissionConfig()['routes'] as $key => $permission) {
            if ($permission === 'catalog.manage') {
                $catalog[] = $key;
            }
        }
        $covered = array_merge(array_keys($moved), self::NOT_YET_MOVED);
        sort($catalog);
        sort($covered);
        $this->assertSame($catalog, $covered, 'Map catalog.manage = route đã chuyển + route chưa chuyển.');

        foreach ($moved as $key => $middleware) {
            $this->assertContains(AdminGate::class, $middleware['gathered'], $key);
            $this->assertContains(AdminExactPath::class, $middleware['gathered'], $key);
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
            // Admin đi qua guard: input rỗng có thể bị handler từ chối nhưng không phải guard chặn.
            $status = $this->send($method, $path, $admin)->getStatusCode();
            $this->assertNotContains($status, [302, 401, 403, 500, 503], "admin {$key}");
        }
    }

    public function test_admin_routes_served_by_laravel_not_bridge(): void
    {
        $app = $this->bootLegacyApp($this->authPdo());
        foreach (array_keys($this->movedRoutes($app)) as $key) {
            [$method, $path] = explode(' ', $key, 2);
            $route = $app['router']->getRoutes()->match(Request::create($path, $method));
            $this->assertNotSame(LegacyBridge::class, $route->getControllerClass(), $key);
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
        $this->assertStringNotContainsString('href="/admin/movies"', $body);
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

        // Tham chiếu permission không khai báo: dựng bảng quyền ném lỗi, không thành "cho qua".
        $config = $this->permissionConfig();
        $config['routes']['GET /admin/movies'] = 'catalog.unknown';
        $this->expectException(InvalidArgumentException::class);
        new Permissions($config);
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

    public static function pathVariants(): iterable
    {
        yield 'chuẩn' => ['GET', '/admin/movies', [], 200, null];
        yield 'HEAD' => ['HEAD', '/admin/movies', [], 200, null];
        yield 'dấu / cuối' => ['GET', 'http://localhost/admin/movies/?v=1', [], 403, null];
        yield 'percent-encoded' => ['GET', '/admin/%6Dovies', [], 403, null];
        yield 'PUT' => ['PUT', '/admin/movies', [], 405, 'GET'];
        yield 'POST giả GET bằng header' => ['POST', '/admin/movies', ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET'], 405, 'GET'];
    }

    /** @param array<string,string> $server */
    #[DataProvider('pathVariants')]
    public function test_only_exact_path_and_method_reach_laravel(
        string $method,
        string $uri,
        array $server,
        int $status,
        ?string $allow
    ): void {
        $admin = $this->authenticatedFixture('admin');

        if ($allow !== null) {
            // Router cũ gửi `Allow` qua header() của SAPI: kiểm status và bảng method viết cứng trong body.
            $response = $this->send($method, $uri, $admin, server: $server);
            $this->assertSame($status, $response->getStatusCode());
            $this->assertStringContainsString('<code>' . $allow . '</code>', (string) $response->getContent());

            return;
        }

        $this->assertSame($status, $this->send($method, $uri, $admin, server: $server)->getStatusCode());
        // Guest vẫn bị chặn ở mọi biến thể.
        $this->assertSame(302, $this->send($method, $uri, null, server: $server)->getStatusCode());
    }

    public function test_post_method_override_parameter_is_ignored(): void
    {
        $admin = $this->authenticatedFixture('admin');

        $response = $this->send('POST', '/admin/movies', $admin, body: ['_method' => 'GET']);

        $this->assertSame(405, $response->getStatusCode());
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
            if (!preg_match('#\A(api/)?admin(/|\z)#', $uri) || $route->getControllerClass() === LegacyBridge::class) {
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
        ?PDO $pdo = null
    ): Response {
        $config = $this->permissionConfig();
        $config['routes'][$method . ' ' . self::PROBE_PATH] = 'catalog.manage';

        return $this->send(
            $method,
            self::PROBE_PATH . $query,
            $who,
            $token,
            $body,
            $server,
            $content,
            function (Application $app) use ($config, $method): void {
                $app->instance(Permissions::class, new Permissions($config));
                $app['router']->middleware(['web', AdminExactPath::class, AdminGate::class])
                    ->withoutMiddleware(PreventRequestForgery::class)
                    ->match([$method], self::PROBE_PATH, function () {
                        $this->probeRuns++;

                        return response('{"ok":true}', 200, ['Content-Type' => 'application/json; charset=utf-8']);
                    });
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
