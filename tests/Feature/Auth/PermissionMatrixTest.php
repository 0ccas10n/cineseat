<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Permissions;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Middleware\RoleMiddleware;
use App\Models\User;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ma trận permission (F1b) trên route quản trị THẬT và config/cinema/permissions.php thật.
 *
 * - Ma trận gọi thẳng RoleMiddleware::authorize() nên không chạy handler (không side effect).
 * - Ca 405 đi qua Router thật: guard trả null cho path hợp lệ sai method, Router trả 405 + Allow.
 * - P4 Task 4: quyền đi qua Gate Laravel (mỗi permission là một Gate cùng tên).
 * Chỉ chạy trên verify stack đã chốt; fixture dọn theo id, baseline row-count so trước/sau.
 */
final class PermissionMatrixTest extends TestCase
{
    use AuthFixtureTrait;
    use \App\Tests\Support\LegacyHttpDispatch;

    private const PROTECTED_PREFIXES = ['/api/admin', '/admin', '/api/staff', '/staff'];
    private const STAFF_CHECKIN_ROUTES = ['GET /staff/checkin', 'POST /api/staff/checkins'];

    private Database $database;
    private array $appConfig;
    private bool $identityVerified = false;

    /** @var array<string,int> */
    private array $baseline = [];

    /** @var list<int> role tạm do test chèn */
    private array $roleIds = [];

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();

        $this->database = new Database(null, $this->authPdo());
        $this->appConfig = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $this->baseline = $this->rowCounts();
        $this->identityVerified = true;
    }

    protected function tearDown(): void
    {
        if (!$this->identityVerified) {
            return;
        }
        $this->cleanupTracked();
        foreach ($this->roleIds as $roleId) {
            $this->authPdo()->prepare('DELETE FROM user_roles WHERE role_id = ?')->execute([$roleId]);
            $this->authPdo()->prepare('DELETE FROM roles WHERE id = ?')->execute([$roleId]);
        }
        $this->roleIds = [];
        $this->assertSame($this->baseline, $this->rowCounts(), 'Cleanup phải giữ nguyên dữ liệu có sẵn.');
    }

    /**
     * @return iterable<string, array{list<string>|null, string}>
     */
    public static function personas(): iterable
    {
        yield 'guest' => [null, 'guest'];
        yield 'customer' => [['customer'], 'denied'];
        yield 'staff' => [['staff'], 'staff_checkin'];
        yield 'staff+customer' => [['staff', 'customer'], 'staff_checkin'];
        yield 'admin' => [['admin'], 'allowed'];
        yield 'admin+staff' => [['admin', 'staff'], 'allowed'];
    }

    #[DataProvider('personas')]
    public function testPermissionMatrix(?array $roles, string $expectation): void
    {
        $fixture = $roles === null ? null : $this->fixture($roles);
        $routes = array_keys($this->appConfig['permissions']['routes']);
        $this->assertCount(24, $routes);
        foreach (self::STAFF_CHECKIN_ROUTES as $checkinRoute) {
            $this->assertContains($checkinRoute, $routes);
        }

        foreach ($routes as $key) {
            [$method, $path] = explode(' ', $key, 2);
            if ($expectation === 'guest') {
                $this->assertSame(RoleMiddleware::UNAUTHENTICATED, $this->decide($this->request($method, $path)), $key);
                continue;
            }
            if ($expectation === 'denied' || (
                $expectation === 'staff_checkin' && !in_array($key, self::STAFF_CHECKIN_ROUTES, true)
            )) {
                // Có CSRF hợp lệ để chắc chắn bị chặn bởi permission, không phải CSRF.
                $this->assertSame(
                    RoleMiddleware::FORBIDDEN,
                    $this->decide($this->request($method, $path, $fixture, csrf: true)),
                    $key
                );
                continue;
            }
            if ($method === 'GET') {
                $this->assertNull($this->decide($this->request($method, $path, $fixture)), $key);
                continue;
            }
            $this->assertSame(
                RoleMiddleware::INVALID_CSRF,
                $this->decide($this->request($method, $path, $fixture)),
                $key
            );
            $this->assertNull($this->decide($this->request($method, $path, $fixture, csrf: true)), $key);
        }
    }

    public function testProtectedRoutesMatchPermissionMapExactly(): void
    {
        $router = $this->router(new AppContext($this->appConfig, $this->database));
        $permissions = new Permissions($this->appConfig['permissions']);

        $protected = array_filter(
            $router->getRoutes(),
            fn(string $path): bool => $this->isProtected($path),
            ARRAY_FILTER_USE_KEY
        );
        $this->assertNotEmpty($protected);
        foreach ($protected as $path => $handlers) {
            $mapped = array_keys($permissions->methodsForPath($path));
            $registered = array_keys($handlers);
            sort($mapped);
            sort($registered);
            $this->assertSame($registered, $mapped, $path);
        }

        foreach (array_keys($this->appConfig['permissions']['routes']) as $key) {
            [$method, $path] = explode(' ', $key, 2);
            $this->assertArrayHasKey($path, $protected, "map thừa path: {$key}");
            $this->assertArrayHasKey($method, $protected[$path], "map thừa method: {$key}");
        }
    }

    public function testUnregisteredAdminPathIsForbiddenForAdmin(): void
    {
        $fixture = $this->fixture(['admin']);
        foreach (['/api/admin/nope', '/api/admin', '/api/admin/movies/'] as $path) {
            $this->assertJsonBlocked($this->dispatch($this->request('GET', $path, $fixture)), 403, 'forbidden');
        }
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function wrongMethodCases(): iterable
    {
        yield 'PUT movies' => ['PUT', '/api/admin/movies', true];
        yield 'DELETE movie detail' => ['DELETE', '/api/admin/movies/detail', true];
        yield 'PATCH publish' => ['PATCH', '/api/admin/showtimes/publish', true];
        yield 'HEAD rooms' => ['HEAD', '/api/admin/rooms', false];
        yield 'GET movie update' => ['GET', '/api/admin/movies/update', false];
        yield 'POST movies page' => ['POST', '/admin/movies', true];
    }

    #[DataProvider('wrongMethodCases')]
    public function testRegisteredPathWrongMethodIs405ForAuthorizedUser(string $method, string $path, bool $csrf): void
    {
        $fixture = $this->fixture(['admin']);
        $context = new AppContext($this->appConfig, $this->database);
        $router = $this->router($context);
        $allowed = array_keys($router->getRoutes()[$path]);
        $this->assertNotContains($method, $allowed);
        $before = $this->rowCounts();

        http_response_code(200);
        $result = $router->dispatch($this->request($method, $path, $fixture, csrf: $csrf));

        if (str_starts_with($path, '/api/admin/')) {
            $this->assertJsonBlocked($result, 405, 'method_not_allowed');
            $this->assertSame(implode(', ', $allowed), $result->getHeaders()['Allow'] ?? null);
            $this->assertSame('no-store', $result->getHeaders()['Cache-Control'] ?? null);
        } else {
            $this->assertIsString($result, 'Guard phải nhường Router, không trả Response chặn.');
            $this->assertSame(405, http_response_code());
            $this->assertStringContainsString('<code>' . implode(', ', $allowed) . '</code>', $result);
        }
        $this->assertSame($before, $this->rowCounts());
    }

    public function testWrongMethodMutationWithoutCsrfIsInvalidCsrf(): void
    {
        $fixture = $this->fixture(['admin']);
        $this->assertJsonBlocked(
            $this->dispatch($this->request('PUT', '/api/admin/movies', $fixture)),
            403,
            'invalid_csrf'
        );
    }

    public function testWrongMethodWithoutPathPermissionIsForbidden(): void
    {
        $staff = $this->fixture(['staff']);
        $customer = $this->fixture(['customer']);

        $this->assertJsonBlocked(
            $this->dispatch($this->request('PUT', '/api/admin/movies', $staff, csrf: true)),
            403,
            'forbidden'
        );
        $this->assertJsonBlocked(
            $this->dispatch($this->request('HEAD', '/api/admin/rooms', $customer)),
            403,
            'forbidden'
        );
        $this->assertJsonBlocked(
            $this->dispatch($this->request('DELETE', '/api/admin/movies')),
            401,
            'unauthenticated'
        );
    }

    public function testRoleRevokedMidSessionIsForbiddenOnNextRequest(): void
    {
        $fixture = $this->fixture(['admin']);
        $this->assertNull($this->decide($this->request('GET', '/api/admin/movies', $fixture)));

        $this->authPdo()->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')
            ->execute([$fixture['userId'], $this->getRoleId('admin')]);

        $this->assertSame(
            RoleMiddleware::FORBIDDEN,
            $this->decide($this->request('GET', '/api/admin/movies', $fixture))
        );
    }

    public function testUnknownDbRoleGrantsNothing(): void
    {
        $fixture = $this->fixture(['customer']);
        $this->attachUnknownRole($fixture['userId']);

        foreach (array_keys($this->appConfig['permissions']['routes']) as $key) {
            [$method, $path] = explode(' ', $key, 2);
            $this->assertSame(
                RoleMiddleware::FORBIDDEN,
                $this->decide($this->request($method, $path, $fixture, csrf: true)),
                $key
            );
        }
    }

    public function testClientSuppliedRoleOrPermissionIsIgnored(): void
    {
        $fixture = $this->fixture(['customer']);
        $request = $this->request(
            'POST',
            '/api/admin/movies',
            $fixture,
            csrf: true,
            post: ['role' => 'admin', 'permission' => 'catalog.manage', 'roles' => ['admin']],
            server: ['HTTP_X_ROLE' => 'admin', 'HTTP_X_PERMISSION' => 'catalog.manage'],
            query: ['role' => 'admin', 'permission' => 'catalog.manage']
        );

        $this->assertSame(RoleMiddleware::FORBIDDEN, $this->decide($request));
    }

    /**
     * Gate trực tiếp: mỗi permission là một Gate; role lạ không được gì; role bị thu hồi mất quyền
     * ngay ở lần hỏi sau (cùng instance User — không cache quan hệ) và ở request mới.
     */
    public function test_gate_denies_unknown_role_and_revoked_role_next_request(): void
    {
        $permissions = $this->appConfig['permissions']['permissions'];
        $this->assertNotEmpty($permissions);

        $unknown = $this->fixture(['customer']);
        $this->attachUnknownRole($unknown['userId']);
        $this->startLegacySession($unknown['secret'], $this->authPdo());
        $user = User::query()->findOrFail($unknown['userId']);
        foreach ($permissions as $permission) {
            $this->assertTrue(Gate::has($permission), "thiếu Gate: {$permission}");
            $this->assertFalse(Gate::forUser($user)->allows($permission), $permission);
        }

        $admin = $this->fixture(['admin']);
        $user = User::query()->findOrFail($admin['userId']);
        foreach ($permissions as $permission) {
            $this->assertTrue(Gate::forUser($user)->allows($permission), $permission);
        }

        $this->authPdo()->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')
            ->execute([$admin['userId'], $this->getRoleId('admin')]);

        foreach ($permissions as $permission) {
            $this->assertFalse(Gate::forUser($user)->allows($permission), "cùng instance: {$permission}");
        }
        $this->startLegacySession($admin['secret'], $this->authPdo());
        $user = User::query()->findOrFail($admin['userId']);
        foreach ($permissions as $permission) {
            $this->assertFalse(Gate::forUser($user)->allows($permission), "request mới: {$permission}");
        }
    }

    // ---------------------------------------------------------------- helpers

    /** Gắn cho user một role có trong DB nhưng không khai báo trong config permission. */
    private function attachUnknownRole(int $userId): void
    {
        $code = 'f1b_superuser_' . bin2hex(random_bytes(4));
        $this->authPdo()->prepare(
            'INSERT INTO roles (code, name, created_at, updated_at)
             VALUES (?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([$code, 'F1b test role']);
        $roleId = (int) $this->authPdo()->lastInsertId();
        $this->roleIds[] = $roleId;

        $this->authPdo()->prepare(
            'INSERT INTO user_roles (user_id, role_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(6))'
        )->execute([$userId, $roleId]);
    }

    /**
     * User active với đúng các role cho trước + session thật + CSRF token.
     *
     * @param list<string> $roles
     * @return array{userId:int, sessionId:int, secret:string, token:string}
     */
    private function fixture(array $roles): array
    {
        $this->assertTrue($this->identityVerified);
        $userId = $this->seedUserFixture(
            'f1b-matrix-' . bin2hex(random_bytes(10)) . '@example.com',
            roleCode: $roles[0]
        );
        $this->trackUserId($userId);
        foreach (array_slice($roles, 1) as $code) {
            $this->authPdo()->prepare(
                'INSERT INTO user_roles (user_id, role_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(6))'
            )->execute([$userId, $this->getRoleId($code)]);
        }

        $session = $this->loginCookie($userId, $this->authPdo());
        $this->trackSessionId($session['visitorId']);
        // Ca gọi Router trực tiếp ngay sau fixture dùng session Laravel của chính cookie này.
        $this->startLegacySession($session['cookie'], $this->authPdo());

        return [
            'userId' => $userId,
            'sessionId' => $session['visitorId'],
            'secret' => $session['cookie'],
            'token' => $session['token'],
        ];
    }

    private function request(
        string $method,
        string $path,
        ?array $fixture = null,
        bool $csrf = false,
        array $post = [],
        array $server = [],
        array $query = []
    ): Request {
        if ($csrf && $fixture !== null) {
            $server['HTTP_X_CSRF_TOKEN'] = $fixture['token'];
        }
        return Request::forTest(
            $method,
            $path,
            query: $query,
            post: $post,
            server: $server,
            cookies: $fixture === null ? [] : ['cinema_session' => $fixture['secret']]
        );
    }

    /** Một AppContext mới mỗi lần — như một request riêng, không cache session/role. */
    private function decide(Request $request): ?string
    {
        $this->startLegacySession($request->getCookie('cinema_session'), $this->authPdo());

        return (new RoleMiddleware(new AppContext($this->appConfig, $this->database)))->authorize($request);
    }

    private function router(AppContext $context): Router
    {
        $router = new Router();
        $registerRoutes = require dirname(__DIR__, 3) . '/routes/legacy.php';
        $registerRoutes($router, $context);
        return $router;
    }

    private function dispatch(Request $request): mixed
    {
        $before = $this->rowCounts();
        $this->startLegacySession($request->getCookie('cinema_session'), $this->authPdo());
        $result = $this->router(new AppContext($this->appConfig, $this->database))->dispatch($request);
        $this->assertSame($before, $this->rowCounts());
        return $result;
    }

    private function assertJsonBlocked(mixed $response, int $status, string $error): void
    {
        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame($status, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame(
            ['ok' => false, 'error' => $error],
            json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    private function isProtected(string $path): bool
    {
        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['users', 'user_roles', 'user_sessions', 'roles', 'movies', 'rooms', 'showtimes', 'showtime_seats'] as $table) {
            $counts[$table] = (int) $this->authPdo()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }
        return $counts;
    }
}
