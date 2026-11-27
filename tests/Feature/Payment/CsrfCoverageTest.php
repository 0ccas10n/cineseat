<?php

declare(strict_types=1);

namespace App\Tests\Feature\Payment;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Router;
use App\Http\LegacyBridge;
use App\Services\VisitorService;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\LegacyHttpDispatch;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Review Focus 5: mọi route POST, trừ IPN, từ chối phiên đã đăng nhập nhưng thiếu token CSRF và không ghi
 * bảng nghiệp vụ. Danh sách lấy từ route đã đăng ký (Laravel lẫn Router cũ) nên route mới tự vào ca.
 */
final class CsrfCoverageTest extends TestCase
{
    use AuthFixtureTrait;
    use LegacyHttpDispatch;

    private const IPN = '/api/payments/fake/ipn';

    /** Bảng mà chính request và fixture đăng nhập được phép ghi; mọi bảng còn lại phải giữ nguyên giá trị. */
    private const SESSION_TABLES = ['sessions', 'user_sessions', 'cache', 'cache_locks'];

    private bool $identityVerified = false;

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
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

    public function test_every_post_route_except_ipn_requires_csrf(): void
    {
        $paths = $this->postPaths();
        // Chốt chống ca rỗng: mỗi nhóm guard phải có mặt trong danh sách.
        foreach (['/login', '/register', '/logout', '/api/admin/movies', '/api/holds', '/api/bookings/pay',
            '/api/bookings/view', '/api/staff/checkins', self::IPN] as $expected) {
            $this->assertContains($expected, $paths);
        }
        $user = $this->seedUserFixture('csrf-' . bin2hex(random_bytes(8)) . '@example.com');
        $this->trackUserId($user);
        foreach (['admin', 'staff'] as $role) {
            $this->authPdo()->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')
                ->execute([$user, $this->getRoleId($role)]);
        }
        $before = $this->tableChecksums();

        foreach (array_diff($paths, [self::IPN]) as $path) {
            $login = $this->loginCookie($user, $this->authPdo());
            $this->trackSessionId($login['visitorId']);

            $without = $this->post($path, $login['cookie'], []);
            $this->assertSame(403, $without->getStatusCode(), $path . ' không token: ' . $without->getContent());
            $this->assertSame($before, $this->tableChecksums(), $path);

            // Đối chứng: cùng phiên, có token thì không còn bị chặn, tức 403 ở trên là do CSRF.
            $with = $this->post($path, $login['cookie'], ['HTTP_X_CSRF_TOKEN' => $login['token']]);
            $this->assertNotContains($with->getStatusCode(), [401, 403, 419], $path . ' có token: ' . $with->getContent());
            $this->assertSame($before, $this->tableChecksums(), $path);
        }
    }

    /** @return list<string> */
    private function postPaths(): array
    {
        $app = $this->bootLegacyApp($this->authPdo());
        $paths = [];
        foreach ($app['router']->getRoutes() as $route) {
            if (in_array('POST', $route->methods(), true) && $route->getControllerClass() !== LegacyBridge::class) {
                $paths['/' . ltrim($route->uri(), '/')] = true;
            }
        }
        $request = Request::create('/');
        $app->instance('request', $request);
        $router = new Router();
        $config = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        (require dirname(__DIR__, 3) . '/routes/legacy.php')(
            $router,
            new AppContext($config, new Database(null, $this->authPdo()))
        );
        foreach ($router->getRoutes() as $path => $methods) {
            if (isset($methods['POST'])) {
                $paths[$path] = true;
            }
        }
        $this->releaseLegacyApp($app);
        ksort($paths);

        return array_keys($paths);
    }

    /** @param array<string,string> $server */
    private function post(string $path, string $cookie, array $server): Response
    {
        $app = $this->bootLegacyApp($this->authPdo());
        $request = Request::createFromBase(SymfonyRequest::create($path, 'POST', [], ['cinema_session' => $cookie], [], $server));
        $kernel = $app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $store = $app['session']->driver();
        $this->rememberLegacySession($store->getId());
        $visitorId = $store->get(VisitorService::SESSION_KEY);
        if (is_int($visitorId)) {
            $this->trackSessionId($visitorId);
        }
        $this->releaseLegacyApp($app);

        return $response;
    }

    /** @return array<string,string> checksum giá trị từng bảng, để UPDATE cũng bị phát hiện */
    private function tableChecksums(): array
    {
        $tables = array_values(array_diff($this->authPdo()->query(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
        )->fetchAll(\PDO::FETCH_COLUMN), self::SESSION_TABLES));
        // Chốt chống ca rỗng.
        $this->assertContains('booking_items', $tables);
        $rows = $this->authPdo()->query('CHECKSUM TABLE `' . implode('`, `', $tables) . '`')->fetchAll(\PDO::FETCH_NUM);

        return array_column($rows, 1, 0);
    }
}
