<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Permissions;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\LegacyHttpDispatch;
use App\Tests\Support\RoleGuardFailingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Guard vùng staff (A02, F1b): `/api/staff/*` (JSON) và `/staff/*` (HTML).
 *
 * Chưa có route staff thật (check-in thuộc M5c) nên dùng probe chỉ đăng ký trong test,
 * kèm map permission inject qua $appConfig. Các ca roadmap trên vùng admin dùng route thật.
 */
final class StaffRouteGuardTest extends TestCase
{
    use AuthFixtureTrait;
    use LegacyHttpDispatch;

    private const API_PROBE = '/api/staff/guard-test-probe';
    private const PAGE_PROBE = '/staff/guard-test-probe';

    private Database $database;
    private array $appConfig;
    private bool $identityVerified = false;
    private bool $probeRan = false;

    /** @var array<string,int> */
    private array $baseline = [];

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('db', getenv('CINEMA_DB_HOST'));
        $this->assertSame('3306', getenv('CINEMA_DB_PORT'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();

        $this->database = new Database(null, $this->authPdo());
        $this->appConfig = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        // Probe staff chỉ tồn tại trong test; map vào permission của staff.
        $this->appConfig['permissions']['routes'] += [
            'GET ' . self::API_PROBE => 'checkin.perform',
            'POST ' . self::API_PROBE => 'checkin.perform',
            'GET ' . self::PAGE_PROBE => 'checkin.perform',
        ];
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

    public function testGuestCallingStaffApiIsUnauthenticated(): void
    {
        $this->assertBlocked($this->dispatch(Request::forTest('GET', self::API_PROBE), ['GET']), 401, 'unauthenticated');
    }

    public function testCustomerCannotCallStaffApi(): void
    {
        $customer = $this->fixture('customer');
        $this->assertBlocked($this->dispatch($this->request('GET', self::API_PROBE, $customer), ['GET']), 403, 'forbidden');
        $this->assertBlocked(
            $this->dispatch($this->request('POST', self::API_PROBE, $customer, csrf: true), ['POST']),
            403,
            'forbidden'
        );
    }

    public function testStaffReachesStaffApiProbe(): void
    {
        $staff = $this->fixture('staff');
        $this->assertProbe($this->dispatch($this->request('GET', self::API_PROBE, $staff), ['GET']));
    }

    public function testStaffPostWithoutCsrfIsInvalidCsrf(): void
    {
        $staff = $this->fixture('staff');
        $this->assertBlocked($this->dispatch($this->request('POST', self::API_PROBE, $staff), ['POST']), 403, 'invalid_csrf');
    }

    public function testStaffPostWithCsrfReachesProbe(): void
    {
        $staff = $this->fixture('staff');
        $this->assertProbe($this->dispatch($this->request('POST', self::API_PROBE, $staff, csrf: true), ['POST']));
    }

    public function testAdminReachesStaffApiProbe(): void
    {
        $admin = $this->fixture('admin');
        $this->assertProbe($this->dispatch($this->request('GET', self::API_PROBE, $admin), ['GET']));
    }

    public function testStaffUnmappedPathIsForbidden(): void
    {
        $staff = $this->fixture('staff');
        $this->assertBlocked($this->dispatch($this->request('GET', '/api/staff/nope', $staff), []), 403, 'forbidden');
    }

    public function testStaffCannotCallAdminApi(): void
    {
        $staff = $this->fixture('staff');
        $movies = $this->tableCount('movies');

        $this->assertBlocked(
            $this->dispatch($this->request('POST', '/api/admin/movies', $staff, csrf: true, post: [
                'title' => 'F1b staff must not create',
            ]), []),
            403,
            'forbidden'
        );
        $this->assertSame($movies, $this->tableCount('movies'));
    }

    public function testAdminRouteWithoutPermissionIs403(): void
    {
        $admin = $this->fixture('admin');
        $config = $this->appConfig;
        $config['permissions']['roles']['admin'] = array_values(array_diff(
            $config['permissions']['roles']['admin'],
            ['catalog.manage']
        ));

        $this->assertBlocked(
            $this->dispatch($this->request('GET', '/api/admin/movies', $admin), [], $config),
            403,
            'forbidden'
        );
    }

    public function testStaffWrongMethodOnStaffProbeIs405(): void
    {
        $staff = $this->fixture('staff');
        http_response_code(200);

        $result = $this->dispatch($this->request('DELETE', self::API_PROBE, $staff, csrf: true), ['GET', 'POST']);

        $this->assertFalse($this->probeRan);
        $this->assertInstanceOf(Response::class, $result);
        $this->assertSame(405, $result->getStatus());
        $this->assertSame('application/json; charset=utf-8', $result->getHeaders()['Content-Type'] ?? null);
        $this->assertSame('no-store', $result->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame('GET, POST', $result->getHeaders()['Allow'] ?? null);
        $this->assertSame(
            ['ok' => false, 'error' => 'method_not_allowed'],
            json_decode($result->getBody(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testCustomerWrongMethodOnStaffProbeIsForbidden(): void
    {
        $customer = $this->fixture('customer');
        $this->assertBlocked(
            $this->dispatch($this->request('DELETE', self::API_PROBE, $customer, csrf: true), ['GET', 'POST']),
            403,
            'forbidden'
        );
    }

    public function testStaffPrefixBoundary(): void
    {
        foreach (['/staffing', '/api/staff-x', '/api/staffs'] as $path) {
            $this->assertProbe($this->dispatch(Request::forTest('GET', $path), ['GET']));
        }
        $this->assertBlocked($this->dispatch(Request::forTest('GET', '/api/staff'), ['GET']), 401, 'unauthenticated');
    }

    public function testStaffPageGuestRedirectsToLogin(): void
    {
        $response = $this->dispatch(Request::forTest('GET', self::PAGE_PROBE), ['GET']);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertFalse($this->probeRan);
        $this->assertSame(302, $response->getStatus());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
    }

    public function testCustomerOnStaffPageGets403Html(): void
    {
        $customer = $this->fixture('customer');
        $response = $this->dispatch($this->request('GET', self::PAGE_PROBE, $customer), ['GET']);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertFalse($this->probeRan);
        $this->assertSame(403, $response->getStatus());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertStringNotContainsString('href="/admin/movies"', $response->getBody());
    }

    public function testStaffReachesStaffPageProbe(): void
    {
        $staff = $this->fixture('staff');
        $this->assertProbe($this->dispatch($this->request('GET', self::PAGE_PROBE, $staff), ['GET']));
    }

    public function testStaffAreaStorageFailureIs503(): void
    {
        $staff = $this->fixture('staff');
        $fault = new RoleGuardFailingPdo($this->dsn(), RoleGuardFailingPdo::ROLE_LOOKUP);

        $response = $this->dispatch(
            $this->request('GET', self::API_PROBE, $staff),
            ['GET'],
            database: new Database(null, $fault)
        );

        $this->assertBlocked($response, 503, 'service_unavailable');
        $this->assertSame(1, $fault->triggerCount);
        $this->assertStringNotContainsString(RoleGuardFailingPdo::MESSAGE_MARKER, $response->getBody());
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{userId:int, sessionId:int, secret:string, token:string} */
    private function fixture(string $roleCode): array
    {
        $this->assertTrue($this->identityVerified);
        $userId = $this->seedUserFixture(
            'f1b-staff-' . bin2hex(random_bytes(10)) . '@example.com',
            roleCode: $roleCode
        );
        $this->trackUserId($userId);

        $session = $this->loginCookie($userId, $this->authPdo());
        $this->trackSessionId($session['visitorId']);

        return [
            'userId' => $userId,
            'sessionId' => $session['visitorId'],
            'secret' => $session['cookie'],
            'token' => $session['token'],
        ];
    }

    private function request(string $method, string $path, array $fixture, bool $csrf = false, array $post = []): Request
    {
        return Request::forTest(
            $method,
            $path,
            post: $post,
            server: $csrf ? ['HTTP_X_CSRF_TOKEN' => $fixture['token']] : [],
            cookies: ['cinema_session' => $fixture['secret']]
        );
    }

    /**
     * Router thật + probe đăng ký cho đúng các method truyền vào (không phụ thuộc method request).
     *
     * @param list<string> $probeMethods
     */
    private function dispatch(
        Request $request,
        array $probeMethods,
        ?array $appConfig = null,
        ?Database $database = null
    ): mixed {
        $this->probeRan = false;
        // Probe và bảng quyền chỉ có trong test nên gọi Router trực tiếp, trên session Laravel của cookie.
        $this->startLegacySession($request->getCookie('cinema_session'), ($database ?? $this->database)->pdo());
        if ($appConfig !== null) {
            // Gate (P4 T4) đọc bảng quyền từ container, không từ AppContext.
            $this->legacyDirectApp->instance(Permissions::class, new Permissions($appConfig['permissions']));
        }
        $context = new AppContext($appConfig ?? $this->appConfig, $database ?? $this->database);
        $router = new Router();
        $registerRoutes = require dirname(__DIR__, 3) . '/routes/legacy.php';
        $registerRoutes($router, $context);

        $probe = function (): Response {
            $this->probeRan = true;
            return new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], '{"ok":true,"probe":true}');
        };
        foreach ($probeMethods as $method) {
            match ($method) {
                'GET' => $router->get($request->getPath(), $probe),
                'POST' => $router->post($request->getPath(), $probe),
            };
        }

        return $router->dispatch($request);
    }

    private function assertBlocked(mixed $response, int $status, string $error): void
    {
        $this->assertInstanceOf(Response::class, $response);
        $this->assertFalse($this->probeRan, 'Guard phải dừng trước probe.');
        $this->assertSame($status, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame(
            ['ok' => false, 'error' => $error],
            json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    private function assertProbe(mixed $response): void
    {
        $this->assertInstanceOf(Response::class, $response);
        $this->assertTrue($this->probeRan);
        $this->assertSame(200, $response->getStatus());
    }

    private function dsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT')
        );
    }

    private function tableCount(string $table): int
    {
        return (int) $this->authPdo()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['users', 'user_roles', 'user_sessions', 'roles', 'movies'] as $table) {
            $counts[$table] = $this->tableCount($table);
        }
        return $counts;
    }
}
