<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm chứng guard qua routes thật và probe chỉ đăng ký trong test.
 * Chỉ server verify đã chốt được phép tạo fixture; cleanup theo ID của trait.
 */
final class AdminRouteGuardTest extends TestCase
{
    use AuthFixtureTrait;

    private const SERVER_UUID = '87542772-cf75-11f1-904b-4247dd0471a0';
    private const PROBE_PATH = '/api/admin/guard-test-probe';

    private Database $database;
    private array $appConfig;
    private bool $identityVerified = false;
    private bool $probeRan = false;

    /** @var array<string, int> */
    private array $baseline = [];

    protected function setUp(): void
    {
        // Kiểm tra env trước khi trait kết nối, không cho dùng giá trị fallback.
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('db', getenv('CINEMA_DB_HOST'));
        $this->assertSame('3306', getenv('CINEMA_DB_PORT'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->assertTrue(is_string(getenv('CINEMA_DB_USER')) && getenv('CINEMA_DB_USER') !== '');
        $this->assertTrue(is_string(getenv('CINEMA_DB_PASSWORD')) && getenv('CINEMA_DB_PASSWORD') !== '');

        $this->initAuthPdo();
        $identity = $this->authPdo()->query(
            'SELECT @@server_uuid AS server_uuid, VERSION() AS version, DATABASE() AS database_name'
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(self::SERVER_UUID, $identity['server_uuid']);
        $this->assertSame('8.4.11', $identity['version']);
        $this->assertSame('cinema_booking_test', $identity['database_name']);

        $this->database = new Database(null, $this->authPdo());
        $this->appConfig = require dirname(__DIR__, 3) . '/config/app.php';
        $this->baseline = $this->rowCounts();
        $this->identityVerified = true;
    }

    protected function tearDown(): void
    {
        if (!$this->identityVerified) {
            return;
        }

        // Chỉ DELETE các session/user/role assignment thuộc ID fixture đã track.
        $this->cleanupTracked();
        $this->assertSame($this->baseline, $this->rowCounts(), 'Cleanup phải giữ nguyên dữ liệu có sẵn.');
    }

    public function testGuestPostWithoutCookieOrTokenIsUnauthenticated(): void
    {
        $this->assertBlocked($this->post(), 401, 'unauthenticated');
    }

    public function testCustomerWithoutCsrfIsForbiddenBeforeCsrfCheck(): void
    {
        $fixture = $this->authenticatedFixture('customer');
        $this->assertBlocked($this->post($fixture['secret']), 403, 'forbidden');
    }

    public function testStaffWithoutCsrfIsForbiddenBeforeCsrfCheck(): void
    {
        $fixture = $this->authenticatedFixture('staff');
        $this->assertBlocked($this->post($fixture['secret']), 403, 'forbidden');
    }

    public function testAdminWithoutCsrfIsRejected(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $this->assertBlocked($this->post($fixture['secret']), 403, 'invalid_csrf');
    }

    public function testAdminWithWrongCsrfIsRejected(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        // Cùng định dạng hợp lệ nhưng chắc chắn khác token fixture.
        $wrongToken = str_repeat($fixture['token'][0] === 'a' ? 'b' : 'a', 32);
        $this->assertBlocked(
            $this->post($fixture['secret'], [], ['HTTP_X_CSRF_TOKEN' => $wrongToken]),
            403,
            'invalid_csrf'
        );
    }

    public function testAdminWithValidCsrfHeaderReachesProbe(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $response = $this->post($fixture['secret'], [], ['HTTP_X_CSRF_TOKEN' => $fixture['token']]);
        $this->assertProbeResponse($response);
    }

    public function testAdminWithValidCsrfBodyFieldReachesProbe(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $response = $this->post($fixture['secret'], ['_csrf_token' => $fixture['token']]);
        $this->assertProbeResponse($response);
    }

    public function testGuestAtExactAdminPathIsUnauthenticated(): void
    {
        $this->assertBlocked(
            $this->dispatchProbe(Request::forTest('GET', '/api/admin')),
            401,
            'unauthenticated'
        );
    }

    public function testGuestAtAdminChildPathIsUnauthenticated(): void
    {
        $this->assertBlocked(
            $this->dispatchProbe(Request::forTest('GET', '/api/admin/extra')),
            401,
            'unauthenticated'
        );
    }

    public function testAdministratorPathIsPublicAndReachesProbeWithoutSession(): void
    {
        $this->assertProbeResponse($this->dispatchProbe(Request::forTest('POST', '/api/administrator')));
    }

    public function testAdminOtherPathIsPublicAndReachesProbeWithoutSession(): void
    {
        $this->assertProbeResponse($this->dispatchProbe(Request::forTest('POST', '/api/admin-other')));
    }

    public function testAdminGetWithoutCsrfReachesProbe(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $this->assertProbeResponse($this->dispatchProbe(Request::forTest(
            'GET',
            '/api/admin/extra',
            cookies: ['cinema_session' => $fixture['secret']]
        )));
    }

    public function testAdminPostWithValidCsrfOnlyInQueryIsRejected(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        // Request::capture() tách URL query khỏi path; token chỉ nằm trong query.
        $this->assertBlocked(
            $this->dispatchProbe(Request::forTest(
                'POST',
                self::PROBE_PATH,
                query: ['_csrf_token' => $fixture['token']],
                cookies: ['cinema_session' => $fixture['secret']]
            )),
            403,
            'invalid_csrf'
        );
    }

    public function testGuestWithValidSessionIsUnauthenticatedWithoutCreatingAnotherSession(): void
    {
        $context = new AppContext($this->appConfig, $this->database);
        $session = $context->sessionManager->createSession(
            null,
            Request::forTest('GET', self::PROBE_PATH)
        );
        $this->trackSessionId($session['id']);

        $this->assertBlocked($this->dispatchProbe(Request::forTest(
            'GET',
            self::PROBE_PATH,
            cookies: ['cinema_session' => $session['secret']]
        )), 401, 'unauthenticated');
    }

    public function testAdminWithIdleExpiredSessionIsUnauthenticated(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $this->updateSession($fixture['sessionId'], [
            'expires_at' => $this->dbNow()->modify('-1 second')->format('Y-m-d H:i:s.u'),
        ]);

        $this->assertBlocked($this->getAs($fixture['secret']), 401, 'unauthenticated');
    }

    public function testAdminWithAbsoluteExpiredSessionIsUnauthenticated(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $payload = json_encode([
            'csrf' => $fixture['token'],
            'auth_started_at' => $this->dbNow()
                ->modify('-' . ((int) $this->appConfig['session']['ttl_auth_absolute_seconds'] + 1) . ' seconds')
                ->format('Y-m-d H:i:s.u'),
        ], JSON_THROW_ON_ERROR);
        $this->updateSession($fixture['sessionId'], ['payload' => $payload]);

        $this->assertBlocked($this->getAs($fixture['secret']), 401, 'unauthenticated');
    }

    public function testAdminWithRevokedSessionIsUnauthenticated(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $context = new AppContext($this->appConfig, $this->database);
        $this->assertTrue($context->sessionManager->revokeSession($fixture['sessionId']));

        $this->assertBlocked($this->getAs($fixture['secret']), 401, 'unauthenticated');
    }

    public function testInactiveAdminIsUnauthenticatedWithUnexpiredSession(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $this->authPdo()->prepare('UPDATE users SET status = ? WHERE id = ?')
            ->execute(['locked', $fixture['userId']]);

        $this->assertBlocked($this->getAs($fixture['secret']), 401, 'unauthenticated');
    }

    public function testValidAdminGetRefreshesIdleExpiryWithoutPassingAbsoluteDeadline(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $dbNow = $this->dbNow();
        $absoluteTtl = (int) $this->appConfig['session']['ttl_auth_absolute_seconds'];
        $absoluteRemainingSeconds = 300;
        $authStartedAt = $dbNow->modify(
            '-' . ($absoluteTtl - $absoluteRemainingSeconds) . ' seconds'
        );
        $absoluteDeadline = $authStartedAt->modify("+{$absoluteTtl} seconds");
        $originalExpiry = $dbNow->modify('+1 minute');
        $payload = json_encode([
            'csrf' => $fixture['token'],
            'auth_started_at' => $authStartedAt->format('Y-m-d H:i:s.u'),
        ], JSON_THROW_ON_ERROR);
        $this->updateSession($fixture['sessionId'], [
            'payload' => $payload,
            'expires_at' => $originalExpiry->format('Y-m-d H:i:s.u'),
        ]);

        $clockBefore = $this->dbNow();
        $response = $this->getAs($fixture['secret']);
        $clockAfter = $this->dbNow();
        $this->assertProbeResponse($response);

        $refreshed = $this->sessionExpiry($fixture['sessionId']);
        $this->assertGreaterThan($originalExpiry, $refreshed);
        $this->assertGreaterThan($clockBefore, $refreshed);
        $this->assertLessThanOrEqual($clockAfter->modify("+{$absoluteRemainingSeconds} seconds"), $refreshed);
        $this->assertLessThanOrEqual($absoluteDeadline, $refreshed);
    }

    public function testLoadSessionStorageFailureReturnsSafeServiceUnavailable(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $fault = new AdminGuardFailingPdo($this->authPdoDsn(), AdminGuardFailingPdo::LOAD_SESSION);

        $response = $this->dispatchProbe($this->adminGet($fixture['secret']), new Database(null, $fault));

        $this->assertStorageUnavailable($response, $fault, $fixture['secret']);
    }

    public function testRefreshSessionStorageFailureReturnsSafeServiceUnavailable(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $fault = new AdminGuardFailingPdo($this->authPdoDsn(), AdminGuardFailingPdo::REFRESH_SESSION);

        $response = $this->dispatchProbe($this->adminGet($fixture['secret']), new Database(null, $fault));

        $this->assertStorageUnavailable($response, $fault, $fixture['secret']);
    }

    public function testRoleLookupStorageFailureReturnsSafeServiceUnavailable(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $fault = new AdminGuardFailingPdo($this->authPdoDsn(), AdminGuardFailingPdo::ROLE_LOOKUP);

        $response = $this->dispatchProbe($this->adminGet($fixture['secret']), new Database(null, $fault));

        $this->assertStorageUnavailable($response, $fault, $fixture['secret']);
    }

    #[DataProvider('stateChangingMethods')]
    public function testAdminMutationWithoutCsrfIsRejected(string $method): void
    {
        $fixture = $this->authenticatedFixture('admin');

        $this->assertBlocked(
            $this->dispatchProbe($this->mutationRequest($method, $fixture['secret'])),
            403,
            'invalid_csrf'
        );
    }

    #[DataProvider('stateChangingMethods')]
    public function testAdminMutationWithValidCsrfHeaderReachesProbe(string $method): void
    {
        $fixture = $this->authenticatedFixture('admin');

        $this->assertProbeResponse($this->dispatchProbe(
            $this->mutationRequest($method, $fixture['secret'], $fixture['token'])
        ));
    }

    public function testUserWithAdminAndStaffRolesReachesProbe(): void
    {
        $fixture = $this->authenticatedFixture('admin');
        $this->authPdo()->prepare(
            'INSERT INTO user_roles (user_id, role_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(6))'
        )->execute([$fixture['userId'], $this->getRoleId('staff')]);

        $this->assertProbeResponse($this->post(
            $fixture['secret'],
            server: ['HTTP_X_CSRF_TOKEN' => $fixture['token']]
        ));
    }

    public static function stateChangingMethods(): iterable
    {
        yield 'PUT' => ['PUT'];
        yield 'PATCH' => ['PATCH'];
        yield 'DELETE' => ['DELETE'];
    }

    /** Tạo user một role và session thật sau khi identity đã được xác nhận. */
    private function authenticatedFixture(string $roleCode): array
    {
        $this->assertTrue($this->identityVerified);
        $userId = $this->seedUserFixture(
            'admin-guard-' . bin2hex(random_bytes(12)) . '@example.com',
            roleCode: $roleCode
        );
        $this->trackUserId($userId);

        $context = new AppContext($this->appConfig, $this->database);
        $session = $context->sessionManager->createSession(
            $userId,
            Request::forTest('POST', self::PROBE_PATH)
        );
        $this->trackSessionId($session['id']);
        $token = $context->csrf->getOrCreateToken($session['id']);

        return [
            'userId' => $userId,
            'sessionId' => $session['id'],
            'secret' => $session['secret'],
            'token' => $token,
        ];
    }

    private function getAs(string $secret): Response
    {
        return $this->dispatchProbe($this->adminGet($secret));
    }

    private function adminGet(string $secret): Request
    {
        return Request::forTest(
            'GET',
            self::PROBE_PATH,
            cookies: ['cinema_session' => $secret]
        );
    }

    private function mutationRequest(string $method, string $secret, ?string $token = null): Request
    {
        return Request::forTest(
            $method,
            self::PROBE_PATH,
            server: $token === null ? [] : ['HTTP_X_CSRF_TOKEN' => $token],
            cookies: ['cinema_session' => $secret]
        );
    }

    /** Chỉ cập nhật đúng row fixture theo ID, với danh sách cột cố định. */
    private function updateSession(int $sessionId, array $values): void
    {
        $allowed = ['payload', 'expires_at'];
        $sets = [];
        $params = [];
        foreach ($values as $column => $value) {
            $this->assertContains($column, $allowed);
            $sets[] = $column . ' = ?';
            $params[] = $value;
        }
        $params[] = $sessionId;
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET ' . implode(', ', $sets) . ' WHERE id = ?'
        )->execute($params);
    }

    private function dbNow(): DateTimeImmutable
    {
        $raw = (string) $this->authPdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        return new DateTimeImmutable($raw, new DateTimeZone('UTC'));
    }

    private function sessionExpiry(int $sessionId): DateTimeImmutable
    {
        $stmt = $this->authPdo()->prepare('SELECT expires_at FROM user_sessions WHERE id = ?');
        $stmt->execute([$sessionId]);
        $raw = $stmt->fetchColumn();
        $this->assertIsString($raw);
        return new DateTimeImmutable($raw, new DateTimeZone('UTC'));
    }

    /** Giữ cách gọi POST của bảy ca đầu, chuyển qua helper dispatch dùng chung. */
    private function post(?string $secret = null, array $body = [], array $server = []): Response
    {
        return $this->dispatchProbe(Request::forTest(
            'POST',
            self::PROBE_PATH,
            post: $body,
            server: $server,
            cookies: $secret === null ? [] : ['cinema_session' => $secret]
        ));
    }

    /** Mỗi request tạo context/router mới, gắn cookie như front controller. */
    private function dispatchProbe(Request $request, ?Database $database = null): Response
    {
        $before = $this->rowCounts();
        $this->probeRan = false;
        $context = new AppContext($this->appConfig, $database ?? $this->database);
        $router = new Router();
        $registerRoutes = require dirname(__DIR__, 3) . '/routes/web.php';
        $registerRoutes($router, $context);

        // Probe không gọi Creator/Publisher và không có endpoint production.
        $probe = function (Request $request): Response {
            $this->probeRan = true;
            return new Response(
                200,
                ['Content-Type' => 'application/json; charset=utf-8'],
                '{"ok":true,"probe":true}'
            );
        };
        match ($request->getMethod()) {
            'GET' => $router->get($request->getPath(), $probe),
            'POST' => $router->post($request->getPath(), $probe),
            'PUT' => $router->put($request->getPath(), $probe),
            'DELETE' => $router->delete($request->getPath(), $probe),
            // Router chưa có patch(); hook test chạy sau guard production.
            'PATCH' => $router->before($probe),
            default => throw new \LogicException('Unsupported probe method'),
        };

        $response = $router->dispatch($request);
        $this->assertInstanceOf(Response::class, $response);
        $response = $context->attachSessionCookie($response);

        // Không tạo session/showtime/inventory, kể cả request bị chặn.
        $this->assertSame($before, $this->rowCounts());
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        return $response;
    }

    private function assertBlocked(Response $response, int $status, string $error): void
    {
        $this->assertFalse($this->probeRan, 'Before hook phải dừng dispatch trước probe.');
        $this->assertSame($status, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame(
            ['ok' => false, 'error' => $error],
            json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    private function assertProbeResponse(Response $response): void
    {
        $this->assertTrue($this->probeRan);
        $this->assertSame(200, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame(
            ['ok' => true, 'probe' => true],
            json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    private function assertStorageUnavailable(
        Response $response,
        AdminGuardFailingPdo $fault,
        string $sessionSecret
    ): void {
        $this->assertBlocked($response, 503, 'service_unavailable');
        $this->assertSame(1, $fault->triggerCount, 'Fault PDO phải ném đúng tại seam đã chọn.');
        $this->assertStringNotContainsString(AdminGuardFailingPdo::MESSAGE_MARKER, $response->getBody());
        $this->assertStringNotContainsString('SELECT', $response->getBody());
        $this->assertStringNotContainsString('user_sessions', $response->getBody());
        $this->assertStringNotContainsString($sessionSecret, $response->getBody());
    }

    private function authPdoDsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT')
        );
    }

    /** Chỉ đọc các bảng cố định để kiểm tra tác dụng phụ và cleanup. */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['users', 'user_roles', 'user_sessions', 'showtimes', 'showtime_seats'] as $table) {
            $counts[$table] = (int) $this->authPdo()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }
        return $counts;
    }
}

/** PDO fault xác định cho ba bước storage của admin guard. */
final class AdminGuardFailingPdo extends PDO
{
    public const LOAD_SESSION = 'load_session';
    public const REFRESH_SESSION = 'refresh_session';
    public const ROLE_LOOKUP = 'role_lookup';
    public const MESSAGE_MARKER = 'admin-guard simulated storage fault';

    public int $triggerCount = 0;

    public function __construct(string $dsn, private readonly string $fault)
    {
        parent::__construct(
            $dsn,
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $sql = strtolower(preg_replace('/\s+/', ' ', trim($query)) ?? $query);
        $matches = match ($this->fault) {
            self::LOAD_SESSION => str_starts_with($sql, 'select')
                && str_contains($sql, 'from user_sessions'),
            self::REFRESH_SESSION => str_starts_with($sql, 'update user_sessions')
                && str_contains($sql, 'set expires_at ='),
            self::ROLE_LOOKUP => str_starts_with($sql, 'select')
                && str_contains($sql, 'from roles'),
            default => false,
        };

        if ($matches) {
            $this->triggerCount++;
            throw new PDOException(self::MESSAGE_MARKER . ': ' . $this->fault);
        }

        return parent::prepare($query, $options);
    }
}
