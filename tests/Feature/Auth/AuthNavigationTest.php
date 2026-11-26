<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LegacyHttpDispatch;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Kiểm menu và session qua router thật, với fixture rollback trên DB verify. */
final class AuthNavigationTest extends TestCase
{
    use LegacyHttpDispatch;

    private const SESSION_SQL = '/\buser_sessions\b/i';
    private const SESSION_SELECT = '/^\s*SELECT\b.*\buser_sessions\b/is';

    private FaultInjectingPdo $pdo;

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $config = require dirname(__DIR__, 3) . '/config/cinema/database.php';
        $this->assertSame('cinema_booking_test', $config['name']);
        $uuid = getenv('CINEMA_VERIFY_SERVER_UUID');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', (string) $uuid);
        $this->pdo = new FaultInjectingPdo(
            'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['name']
                . ';charset=utf8mb4',
            $config['user'],
            $config['password']
        );
        $this->assertSame(
            ['cinema_booking_test', $uuid],
            $this->pdo->query('SELECT DATABASE(), @@server_uuid')->fetch(PDO::FETCH_NUM)
        );
        $this->assertTrue($this->pdo->beginTransaction());
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->assertTrue($this->pdo->rollBack());
        }
    }

    public function testGuestSeesLoginAndRegister(): void
    {
        $response = $this->dispatch('/');
        $this->assertSame(200, $response->getStatus());
        $this->assertGuestMenu($response);
        $this->assertSame(0, $this->pdo->executeCount(self::SESSION_SQL));
    }

    public function testLoggedInUserSeesMyTicketsAndLogout(): void
    {
        $session = $this->session('customer');
        $response = $this->dispatch('/', $session['secret']);
        $this->assertSame(200, $response->getStatus());
        $this->assertAuthenticatedMenu($response);
    }

    public function testGuestSessionCookieShowsGuestMenu(): void
    {
        $session = $this->session();
        $response = $this->dispatch('/', $session['secret']);
        $this->assertGuestMenu($response);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
    }

    #[DataProvider('invalidCookies')]
    public function testExpiredOrGarbageCookieShowsGuestMenu(bool $expired): void
    {
        $secret = str_repeat('!', 64);
        if ($expired) {
            $session = $this->session('customer');
            $this->pdo->prepare(
                'UPDATE user_sessions SET expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE id = ?'
            )->execute([$session['id']]);
            $secret = $session['secret'];
        }

        $response = $this->dispatch('/', $secret);
        $this->assertGuestMenu($response);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
    }

    public static function invalidCookies(): iterable
    {
        yield 'idle expired' => [true];
        yield 'garbage' => [false];
    }

    #[DataProvider('publicPages')]
    public function testPublicPagesOnlySelectSession(string $path, int $status): void
    {
        $query = [];
        if (in_array($path, ['/movies', '/checkout', '/showtimes/seats'], true)) {
            $fixture = $this->showtime();
            $query = $path === '/movies' ? ['slug' => $fixture['slug']] : ['showtime_id' => (string) $fixture['id']];
        }
        $session = $this->session('customer');
        $rowBefore = $this->sessionState($session['id']);
        $countBefore = $this->countSessions();
        $statementsBefore = $this->pdo->executeCount(self::SESSION_SQL);
        $selectsBefore = $this->pdo->executeCount(self::SESSION_SELECT);

        $response = $this->dispatch($path, $session['secret'], $query);

        $this->assertSame($status, $response->getStatus());
        $this->assertSame(1, $this->pdo->executeCount(self::SESSION_SELECT) - $selectsBefore);
        $this->assertSame(1, $this->pdo->executeCount(self::SESSION_SQL) - $statementsBefore);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        $this->assertSame($countBefore, $this->countSessions());
        $this->assertSame($rowBefore, $this->sessionState($session['id']));
        $this->assertAuthenticatedMenu($response);
    }

    public static function publicPages(): iterable
    {
        yield 'home' => ['/', 200];
        yield 'movie detail' => ['/movies', 200];
        yield 'checkout' => ['/checkout', 200];
        yield 'seat map' => ['/showtimes/seats', 200];
        yield '404' => ['/khong-ton-tai', 404];
    }

    public function testHealthStillDoesNotTouchSession(): void
    {
        $session = $this->session('customer');
        $before = $this->pdo->executeCount(self::SESSION_SQL);
        $response = $this->dispatch('/health', $session['secret']);
        $this->assertSame(200, $response->getStatus());
        $this->assertSame($before, $this->pdo->executeCount(self::SESSION_SQL));
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
    }

    public function testApiRoutesUnchanged(): void
    {
        $session = $this->session('customer');
        $before = $this->pdo->executeCount(self::SESSION_SQL);
        $selectsBefore = $this->pdo->executeCount(self::SESSION_SELECT);
        $response = $this->dispatch('/api/concessions', $session['secret']);
        $this->assertSame(200, $response->getStatus());
        // Từ P4 route API đi qua nhóm web: middleware đọc visitor đúng một lần, không ghi.
        $this->assertSame(1, $this->pdo->executeCount(self::SESSION_SELECT) - $selectsBefore);
        $this->assertSame($before + 1, $this->pdo->executeCount(self::SESSION_SQL));
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
    }

    public function testAdminPageShowsAdminAndLogout(): void
    {
        $session = $this->session('admin');
        $response = $this->dispatch('/admin/movies', $session['secret']);
        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('href="/admin/movies"', $response->getBody());
        $this->assertAuthenticatedMenu($response);
    }

    public function testForbiddenAdminPageShowsLoggedInMenu(): void
    {
        $session = $this->session('customer');
        $response = $this->dispatch('/admin/movies', $session['secret']);

        $this->assertSame(403, $response->getStatus());
        $this->assertAuthenticatedMenu($response);
        $this->assertStringNotContainsString('class="nav-link" href="/admin/movies"', $response->getBody());
    }

    public function testForbiddenStaffPageShowsLoggedInMenu(): void
    {
        $session = $this->session('customer');
        $path = '/staff/guard-test-probe';
        $config = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $config['permissions']['routes']['GET ' . $path] = 'checkin.perform';
        $context = new AppContext($config, new Database(null, $this->pdo));

        $response = $this->dispatch($path, $session['secret'], context: $context);

        $this->assertSame(403, $response->getStatus());
        $this->assertAuthenticatedMenu($response);
        $this->assertStringNotContainsString('class="nav-link" href="/admin/movies"', $response->getBody());
    }

    public function testLoggedInMenuOnAccountAndGuestViewPages(): void
    {
        $session = $this->session('customer');
        $account = $this->dispatch('/account/bookings', $session['secret']);
        $this->assertSame(200, $account->getStatus());
        $this->assertAuthenticatedMenu($account);

        $guestView = $this->dispatch('/bookings/view');
        $this->assertSame(200, $guestView->getStatus());
        $this->assertGuestMenu($guestView);
    }

    #[DataProvider('logoutGuestCases')]
    public function testLogoutPageRedirectsGuestHome(bool $withCookie): void
    {
        $session = $withCookie ? $this->session() : null;
        $response = $this->dispatch('/logout', $session['secret'] ?? null);
        $this->assertSame(302, $response->getStatus());
        $this->assertSame('/', $response->getHeaders()['Location'] ?? null);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
    }

    public static function logoutGuestCases(): iterable
    {
        yield 'no cookie' => [false];
        yield 'guest cookie' => [true];
    }

    public function testLogoutPageShowsCsrfForm(): void
    {
        $session = $this->session('customer');
        $response = $this->dispatch('/logout', $session['secret']);
        $this->assertSame(200, $response->getStatus());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);

        $form = $this->logoutForm($response);
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertSame($this->csrfTokenFromCookie($session['secret']), $this->logoutToken($form));
    }

    public function testLogoutFlowRevokesSessionAndClearsCookie(): void
    {
        $session = $this->session('customer');
        $secret = $session['secret'];
        $confirmation = $this->dispatch('/logout', $secret);
        $this->assertSame(200, $confirmation->getStatus());
        $response = $this->dispatch('/logout', $secret, method: 'POST', post: [
            $this->context()->csrf->fieldName() => $this->logoutToken($this->logoutForm($confirmation)),
        ]);
        $this->assertSame(302, $response->getStatus());
        $this->assertSame('/', $response->getHeaders()['Location'] ?? null);
        // Laravel không xóa cookie mà hủy phiên cũ và cấp ID mới: hàng phiên của cookie cũ phải mất.
        $this->assertNull($this->csrfTokenFromCookie($secret), 'Đăng xuất phải hủy phiên cũ (ID phiên đổi).');
        $this->assertNull($this->visitorIdFromCookie($secret));
        $this->assertNotNull($this->sessionState($session['id'])['revoked_at']);

        $account = $this->dispatch('/account/bookings', $secret);
        $this->assertSame(302, $account->getStatus());
        $this->assertSame('/login', $account->getHeaders()['Location'] ?? null);
        $this->assertGuestMenu($this->dispatch('/', $secret));
    }

    #[DataProvider('invalidCsrfCases')]
    public function testLogoutPostWithoutCsrfStillForbidden(?string $token): void
    {
        $session = $this->session('customer');
        $csrf = $this->context()->csrf;
        $post = $token === null ? [] : [$csrf->fieldName() => $token];
        $response = $this->dispatch('/logout', $session['secret'], method: 'POST', post: $post);
        $this->assertSame(403, $response->getStatus());
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        $this->assertNull($this->sessionState($session['id'])['revoked_at']);
    }

    public static function invalidCsrfCases(): iterable
    {
        yield 'missing' => [null];
        yield 'wrong' => [str_repeat('0', 32)];
    }

    private function logoutForm(Response $response): \DOMElement
    {
        $dom = new \DOMDocument();
        $dom->loadHTML($response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $form = (new \DOMXPath($dom))->query('//form[@action="/logout"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $form);
        return $form;
    }

    private function logoutToken(\DOMElement $form): string
    {
        $field = $this->context()->csrf->fieldName();
        foreach ($form->getElementsByTagName('input') as $input) {
            if ($input->getAttribute('type') === 'hidden' && $input->getAttribute('name') === $field) {
                $token = $input->getAttribute('value');
                $this->assertNotSame('', $token);
                return $token;
            }
        }
        $this->fail('Form đăng xuất thiếu trường CSRF.');
    }

    private function context(): AppContext
    {
        return new AppContext(require dirname(__DIR__, 3) . '/config/cinema/app.php', new Database(null, $this->pdo));
    }

    private function dispatch(
        string $path,
        ?string $secret = null,
        array $query = [],
        string $method = 'GET',
        array $post = [],
        ?AppContext $context = null
    ): Response {
        $request = Request::forTest(
            $method,
            $path,
            query: $query,
            post: $post,
            cookies: $secret === null ? [] : ['cinema_session' => $secret]
        );
        if ($context === null) {
            return $this->dispatchLegacy($request, $this->pdo);
        }

        // Bảng quyền riêng của ca chỉ áp được khi gọi Router cũ trực tiếp, trên session Laravel của cookie.
        $this->startLegacySession($secret, $this->pdo);
        $router = new Router();
        (require dirname(__DIR__, 3) . '/routes/legacy.php')($router, $context);
        $result = $router->dispatch($request);
        if (is_string($result)) {
            $result = new Response(http_response_code(), [], $result);
        }
        $this->assertInstanceOf(Response::class, $result);
        return $result;
    }

    private function assertGuestMenu(Response $response): void
    {
        foreach (['/login', '/register'] as $href) {
            $this->assertStringContainsString('href="' . $href . '"', $response->getBody());
        }
        foreach (['/account/bookings', '/logout'] as $href) {
            $this->assertStringNotContainsString('href="' . $href . '"', $response->getBody());
        }
    }

    private function assertAuthenticatedMenu(Response $response): void
    {
        foreach (['/account/bookings', '/logout'] as $href) {
            $this->assertStringContainsString('href="' . $href . '"', $response->getBody());
        }
        foreach (['/login', '/register'] as $href) {
            $this->assertStringNotContainsString('href="' . $href . '"', $response->getBody());
        }
    }

    private function session(?string $role = null): array
    {
        $userId = null;
        if ($role !== null) {
            $this->pdo->prepare(
                "INSERT INTO users (email, password_hash, full_name, status) VALUES (?, ?, 'Nav fixture', 'active')"
            )->execute(['navtest-' . bin2hex(random_bytes(8)) . '@example.com', password_hash('NavTest123!', PASSWORD_BCRYPT, [
                'cost' => 4,
            ])]);
            $userId = (int) $this->pdo->lastInsertId();
            $statement = $this->pdo->prepare(
                'INSERT INTO user_roles (user_id, role_id, created_at) SELECT ?, id, UTC_TIMESTAMP(6) FROM roles
                 WHERE code = ?'
            );
            $statement->execute([$userId, $role]);
            $this->assertSame(1, $statement->rowCount());
        }

        $login = $userId === null ? $this->guestCookie($this->pdo) : $this->loginCookie($userId, $this->pdo);

        return ['id' => $login['visitorId'], 'secret' => $login['cookie'], 'token' => $login['token']];
    }

    private function countSessions(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn();
    }

    private function sessionState(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT updated_at, expires_at, revoked_at FROM user_sessions WHERE id = ?');
        $statement->execute([$id]);
        return $statement->fetch();
    }

    private function showtime(): array
    {
        $tag = 'navtest-' . bin2hex(random_bytes(4));
        $this->pdo->prepare(
            "INSERT INTO cinemas (code, name, address, timezone, is_active)
             VALUES (?, 'Nav test cinema', 'Test', 'Asia/Ho_Chi_Minh', 1)"
        )->execute([$tag]);
        $cinemaId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, 'NAV', 'Nav test room', 1, 1, 1, 1)"
        )->execute([$cinemaId]);
        $roomId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, 'Nav test movie', 100, 'published')"
        )->execute([$tag]);
        $movieId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot, duration_minutes_snapshot, status)
             VALUES (?, ?, UTC_TIMESTAMP(6) + INTERVAL 3 HOUR, UTC_TIMESTAMP(6) + INTERVAL 5 HOUR,
                     UTC_TIMESTAMP(6) + INTERVAL 6 HOUR, UTC_TIMESTAMP(6) - INTERVAL 1 HOUR,
                     UTC_TIMESTAMP(6) + INTERVAL 1 HOUR, 'Nav test movie', 100, 'open')"
        )->execute([$movieId, $roomId]);
        return ['id' => (int) $this->pdo->lastInsertId(), 'slug' => $tag];
    }
}
