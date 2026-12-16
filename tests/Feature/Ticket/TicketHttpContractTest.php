<?php

declare(strict_types=1);

namespace App\Tests\Feature\Ticket;

use App\Http\Controllers\Account\BookingController;
use App\Http\Controllers\Booking\GuestBookingController;
use App\Http\Controllers\Staff\CheckinController;
use App\Services\VisitorService;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\DispatchesHttp;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hợp đồng HTTP của sáu route "Vé của tôi", xem đơn của khách và check-in, ghim trên Router cũ trước khi
 * chuyển sang Laravel (P9): vai, sai method, path không đúng nguyên văn, lỗi đọc phiên. Chỉ chạy trên
 * verify stack.
 */
final class TicketHttpContractTest extends TestCase
{
    use OutboxFixtureTrait;
    use DispatchesHttp;

    private const JSON = 'application/json; charset=utf-8';
    private const HTML = 'text/html; charset=utf-8';
    private const LOGIN = ['status' => 302, 'location' => '/login', 'noStore' => true];
    private const FORBIDDEN_PAGE = ['status' => 403, 'noStore' => true, 'contains' => 'Không có quyền truy cập'];
    private const NO_SESSION = '{"ok":false,"error":"no_session"}';
    private const INVALID_CSRF = '{"ok":false,"error":"invalid_csrf"}';
    private const UNAUTHENTICATED = '{"ok":false,"error":"unauthenticated"}';
    private const FORBIDDEN = '{"ok":false,"error":"forbidden"}';
    private const NOT_FOUND = '{"ok":false,"error":"not_found"}';
    private const NOT_ALLOWED = '{"ok":false,"error":"method_not_allowed"}';
    private const BOOKING_NOT_FOUND = '{"ok":false,"error":"booking_not_found"}';
    private const TICKET_NOT_FOUND = '{"ok":false,"result":"ticket_not_found"}';

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownOutboxFixture('TicketHttpContractTest');
    }

    /** @return iterable<string,array{string,string,string,bool,array<string,mixed>}> */
    public static function matrix(): iterable
    {
        $list = '/account/bookings';
        $show = '/account/bookings/show';
        $guestPage = '/bookings/view';
        $guestApi = '/api/bookings/view';
        $staffPage = '/staff/checkin';
        $staffApi = '/api/staff/checkins';
        $listOk = ['status' => 200, 'type' => self::HTML, 'noStore' => true, 'referrer' => 'no-referrer',
            'contains' => 'Vé của tôi</h1>'];
        $accountMissing = ['status' => 404, 'type' => self::HTML, 'noStore' => true,
            'referrer' => 'strict-origin-when-cross-origin',
            'contains' => '<nav'];
        $guestOk = ['status' => 200, 'type' => self::HTML, 'noStore' => true, 'referrer' => 'no-referrer',
            'contains' => 'data-view-api="/api/bookings/view"'];
        $staffOk = ['status' => 200, 'type' => self::HTML, 'noStore' => true, 'contains' => 'id="checkin-form"'];
        $json = static fn (int $status, string $body, bool $noStore = false): array
            => ['status' => $status, 'type' => self::JSON, 'body' => $body, 'noStore' => $noStore];
        $accountAllow = ['status' => 405, 'noStore' => true, 'allow' => 'GET', 'contains' => '405'];

        // Đúng method.
        foreach ([$list, $show] as $path) {
            yield "none GET $path" => ['none', 'GET', $path, false, self::LOGIN];
            yield "guest GET $path" => ['guest', 'GET', $path, false, self::LOGIN];
        }
        yield 'customer list' => ['customer', 'GET', $list, false, $listOk];
        yield 'staff list' => ['staff', 'GET', $list, false, $listOk];
        yield 'list extra query' => ['customer', 'GET', "$list?x=1", false, $listOk];
        yield 'show without code' => ['customer', 'GET', $show, false, $accountMissing];
        foreach (['none', 'guest', 'customer'] as $role) {
            yield "$role guest page" => [$role, 'GET', $guestPage, false, $guestOk];
        }
        yield 'guest page query token' => ['guest', 'GET', "$guestPage?token=abc", false, $guestOk];
        yield 'guest api no session' => ['none', 'POST', $guestApi, false, $json(401, self::NO_SESSION)];
        yield 'guest api no csrf' => ['guest', 'POST', $guestApi, false, $json(403, self::INVALID_CSRF)];
        yield 'guest api no token' => ['guest', 'POST', $guestApi, true,
            $json(404, self::BOOKING_NOT_FOUND, true) + ['referrer' => 'no-referrer']];
        foreach (['none', 'guest'] as $role) {
            yield "$role staff page" => [$role, 'GET', $staffPage, false, self::LOGIN];
            yield "$role staff api" => [$role, 'POST', $staffApi, true, $json(401, self::UNAUTHENTICATED, true)];
        }
        yield 'customer staff page' => ['customer', 'GET', $staffPage, false,
            self::FORBIDDEN_PAGE + ['type' => self::HTML]];
        yield 'staff page' => ['staff', 'GET', $staffPage, false, $staffOk];
        yield 'staff page extra query' => ['staff', 'GET', "$staffPage?token=abc", false, $staffOk];
        yield 'customer staff api' => ['customer', 'POST', $staffApi, true, $json(403, self::FORBIDDEN, true)];
        // Quyền được xét trước CSRF.
        yield 'customer staff api no csrf' => ['customer', 'POST', $staffApi, false,
            $json(403, self::FORBIDDEN, true)];
        yield 'staff api no csrf' => ['staff', 'POST', $staffApi, false, $json(403, self::INVALID_CSRF, true)];
        yield 'staff api no token' => ['staff', 'POST', $staffApi, true, $json(404, self::TICKET_NOT_FOUND, true)];

        // Sai method.
        foreach ([$list, $show] as $path) {
            yield "none POST $path" => ['none', 'POST', $path, false, self::LOGIN];
            yield "customer POST $path" => ['customer', 'POST', $path, false, $accountAllow];
            yield "customer DELETE $path" => ['customer', 'DELETE', $path, false, $accountAllow];
            yield "none HEAD $path" => ['none', 'HEAD', $path, false, self::LOGIN];
        }
        yield 'guest POST guest page' => ['guest', 'POST', $guestPage, true, ['status' => 405, 'contains' => '405']];
        foreach (['GET', 'HEAD', 'PUT'] as $method) {
            yield "$method guest api" => ['guest', $method, $guestApi, true,
                $json(405, self::NOT_ALLOWED, true) + ['allow' => 'POST']];
        }
        yield 'none POST staff page' => ['none', 'POST', $staffPage, false, self::LOGIN];
        yield 'customer POST staff page' => ['customer', 'POST', $staffPage, true, self::FORBIDDEN_PAGE];
        yield 'staff POST staff page no csrf' => ['staff', 'POST', $staffPage, false, self::FORBIDDEN_PAGE];
        yield 'staff POST staff page' => ['staff', 'POST', $staffPage, true, ['status' => 405, 'contains' => '405']];
        yield 'none HEAD staff page' => ['none', 'HEAD', $staffPage, false, self::LOGIN];
        yield 'customer HEAD staff page' => ['customer', 'HEAD', $staffPage, false, ['status' => 403, 'noStore' => true]];
        foreach (['GET', 'HEAD'] as $method) {
            yield "none $method staff api" => ['none', $method, $staffApi, false, $json(401, self::UNAUTHENTICATED, true)];
            yield "customer $method staff api" => ['customer', $method, $staffApi, false, $json(403, self::FORBIDDEN, true)];
            yield "staff $method staff api" => ['staff', $method, $staffApi, false,
                $json(405, self::NOT_ALLOWED, true) + ['allow' => 'POST']];
        }

        // Method ghi khác trên API staff: CSRF vẫn được kiểm trước 405.
        yield 'staff PUT staff api no csrf' => ['staff', 'PUT', $staffApi, false,
            $json(403, self::INVALID_CSRF, true)];
        yield 'staff PUT staff api' => ['staff', 'PUT', $staffApi, true,
            $json(405, self::NOT_ALLOWED, true) + ['allow' => 'POST']];

        // Path không đúng nguyên văn.
        foreach ([
            'trailing slash' => 'http://localhost/account/bookings/?v=1',
            'percent-encoded' => '/account/%62ookings',
            'child' => '/account/bookings/x',
            'show trailing slash' => 'http://localhost/account/bookings/show/?v=1',
            'bare account' => '/account',
        ] as $name => $uri) {
            yield "account $name" => ['customer', 'GET', $uri, false, $accountMissing];
            yield "account $name guest" => ['none', 'GET', $uri, false, self::LOGIN];
        }
        foreach ([
            'trailing slash' => 'http://localhost/bookings/view/?v=1',
            'percent-encoded' => '/bookings/%76iew',
            'child' => '/bookings/view/x',
            'neighbour' => '/bookings/views',
        ] as $name => $uri) {
            yield "guest page $name" => ['guest', 'GET', $uri, false, ['status' => 404, 'contains' => '404']];
        }
        foreach ([
            'trailing slash' => 'http://localhost/api/bookings/view/?v=1',
            'percent-encoded' => '/api/bookings/%76iew',
        ] as $name => $uri) {
            yield "guest api GET $name" => ['guest', 'GET', $uri, false, $json(404, self::NOT_FOUND, true)];
            yield "guest api POST $name no session" => ['none', 'POST', $uri, false, $json(401, self::NO_SESSION)];
            yield "guest api POST $name no csrf" => ['guest', 'POST', $uri, false, $json(403, self::INVALID_CSRF)];
            yield "guest api POST $name" => ['guest', 'POST', $uri, true, $json(404, self::NOT_FOUND, true)];
        }
        foreach ([
            'trailing slash' => 'http://localhost/staff/checkin/?v=1',
            'percent-encoded' => '/staff/%63heckin',
            'child' => '/staff/checkin/x',
        ] as $name => $uri) {
            yield "staff page $name" => ['staff', 'GET', $uri, false, self::FORBIDDEN_PAGE];
            yield "staff page $name guest" => ['none', 'GET', $uri, false, self::LOGIN];
        }
        foreach ([
            'trailing slash' => 'http://localhost/api/staff/checkins/?v=1',
            'percent-encoded' => '/api/staff/%63heckins',
        ] as $name => $uri) {
            yield "staff api $name" => ['staff', 'POST', $uri, true, $json(403, self::FORBIDDEN)];
            yield "staff api $name guest" => ['none', 'POST', $uri, true, $json(401, self::UNAUTHENTICATED)];
        }
    }

    /** @param array<string,mixed> $expected */
    #[DataProvider('matrix')]
    public function test_ticket_route_matrix(string $role, string $method, string $uri, bool $csrf, array $expected): void
    {
        $account = $this->account($role);
        $before = $this->tablesBesidesVisitors();
        $visitors = $this->countSessions();

        $response = $this->send(
            $method,
            $uri,
            server: $csrf && $account !== null ? ['HTTP_X_CSRF_TOKEN' => $account['token']] : [],
            cookie: $account['cookie'] ?? null
        );

        $this->assertResponse($expected, $method, $response);
        $this->assertSame($before, $this->tablesBesidesVisitors());
        // Chỉ trang xem đơn của khách tạo visitor mới (cần token CSRF).
        $created = $account === null && $method === 'GET' && str_starts_with($uri, '/bookings/view')
            && $response->getStatusCode() === 200 ? 1 : 0;
        $this->assertSame($visitors + $created, $this->countSessions());
    }

    /** @return array<string,mixed> */
    private function tablesBesidesVisitors(): array
    {
        return array_diff_key($this->databaseState(), ['user_sessions' => true]);
    }

    /** `HEAD` hợp lệ về quyền: Router cũ trả 405; trang đã chuyển sang Laravel đi như `GET` (Q-P9-6). */
    public static function headPages(): iterable
    {
        yield 'my bookings' => ['customer', '/account/bookings', 200];
        // Không có `code`: như `GET`, trang 404.
        yield 'booking detail' => ['customer', '/account/bookings/show', 404];
        yield 'staff page' => ['staff', '/staff/checkin', 200];
        yield 'guest page' => ['guest', '/bookings/view', 405];
    }

    #[DataProvider('headPages')]
    public function test_head_on_pages(string $role, string $uri, int $status): void
    {
        $response = $this->send('HEAD', $uri, cookie: $this->account($role)['cookie']);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame('', (string) $response->getContent());
    }

    public function test_head_guest_page_creates_no_visitor(): void
    {
        $visitors = $this->countSessions();

        $response = $this->send('HEAD', '/bookings/view');

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame($visitors, $this->countSessions());
    }

    public function test_staff_forbidden_page_shows_logged_in_menu(): void
    {
        $response = $this->send('GET', '/staff/checkin', cookie: $this->account('customer')['cookie']);

        $body = (string) $response->getContent();
        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('href="/logout"', $body);
        $this->assertStringContainsString('href="/account/bookings"', $body);
        $this->assertStringNotContainsString('href="/staff/checkin"', $body);
    }

    /** @return iterable<string,array{string,string,string,array<string,mixed>}> */
    public static function storageFailures(): iterable
    {
        $page = ['status' => 503, 'type' => self::HTML, 'noStore' => true, 'contains' => 'Service Unavailable'];
        yield 'my bookings' => ['guest', 'GET', '/account/bookings', $page + ['referrer' => 'strict-origin-when-cross-origin']];
        yield 'guest page' => ['guest', 'GET', '/bookings/view', $page + ['referrer' => 'no-referrer']];
        yield 'guest api' => ['guest', 'POST', '/api/bookings/view', ['status' => 503, 'contains' => '<h1>503</h1>']];
        yield 'staff page' => ['staff', 'GET', '/staff/checkin', $page];
        yield 'staff api' => ['staff', 'POST', '/api/staff/checkins', ['status' => 503, 'type' => self::JSON,
            'noStore' => true, 'body' => '{"ok":false,"error":"service_unavailable"}']];
    }

    /** @param array<string,mixed> $expected */
    #[DataProvider('storageFailures')]
    public function test_session_storage_failure(string $role, string $method, string $uri, array $expected): void
    {
        $account = $this->account($role);
        $fault = $this->faultConnection();
        $fault->failExecute('/from `user_sessions`/i', 1, 1205);
        $log = tempnam(sys_get_temp_dir(), 'p9-contract-');
        $this->assertIsString($log);
        $previous = ini_set('error_log', $log);
        try {
            $response = $this->send(
                $method,
                $uri,
                server: ['HTTP_X_CSRF_TOKEN' => $account['token']],
                cookie: $account['cookie'],
                pdo: $fault
            );
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertSame(1, $fault->executeCount('/from `user_sessions`/i'));
        $this->assertResponse($expected, $method, $response);
    }

    /** @return iterable<string,array{string,string,string,int,string}> */
    public static function tokenSources(): iterable
    {
        // [vai, path, loại token của fixture, status khi đọc được token, body khi không đọc được]
        yield 'staff' => ['staff', '/api/staff/checkins', 'ticket', 422, self::TICKET_NOT_FOUND];
        yield 'guest' => ['guest', '/api/bookings/view', 'access', 200, self::BOOKING_NOT_FOUND];
    }

    /**
     * Token chỉ đọc từ body form: JSON bị bỏ qua dù CSRF header đúng; `_token` trong form (kể cả rỗng hay
     * mảng) thắng header.
     */
    #[DataProvider('tokenSources')]
    public function test_api_reads_token_and_csrf_from_form_body_only(
        string $role,
        string $path,
        string $kind,
        int $readStatus,
        string $unread
    ): void {
        $fixture = $this->confirmedBooking();
        $token = $kind === 'ticket' ? $fixture['payload']['tickets'][0]['rawToken'] : $fixture['payload']['accessToken'];
        $account = $this->account($role);
        $header = ['HTTP_X_CSRF_TOKEN' => $account['token']];
        $before = $this->tablesBesidesVisitors();

        $json = $this->send(
            'POST',
            $path,
            server: $header + ['CONTENT_TYPE' => 'application/json'],
            cookie: $account['cookie'],
            content: json_encode(['token' => $token, '_token' => $account['token']], JSON_THROW_ON_ERROR)
        );
        $this->assertSame([404, $unread], [$json->getStatusCode(), $json->getContent()]);

        foreach (['', [$account['token']]] as $field) {
            $rejected = $this->send(
                'POST',
                $path,
                server: $header,
                cookie: $account['cookie'],
                post: ['token' => $token, '_token' => $field]
            );
            $this->assertSame([403, self::INVALID_CSRF], [$rejected->getStatusCode(), $rejected->getContent()]);
        }

        // Đối chứng: cùng token qua form thì được đọc.
        $form = $this->send(
            'POST',
            $path,
            cookie: $account['cookie'],
            post: ['token' => $token, '_token' => $account['token']]
        );
        $this->assertSame($readStatus, $form->getStatusCode(), (string) $form->getContent());
        $this->assertSame($before, $this->tablesBesidesVisitors());
    }

    /** @return iterable<string,array{string,string,class-string,string}> */
    public static function laravelRoutes(): iterable
    {
        yield 'my bookings' => ['GET', '/account/bookings', BookingController::class, 'index'];
        yield 'booking detail' => ['GET', '/account/bookings/show', BookingController::class, 'show'];
        yield 'guest page' => ['GET', '/bookings/view', GuestBookingController::class, 'page'];
        yield 'guest api' => ['POST', '/api/bookings/view', GuestBookingController::class, 'view'];
        yield 'staff page' => ['GET', '/staff/checkin', CheckinController::class, 'page'];
        yield 'staff api' => ['POST', '/api/staff/checkins', CheckinController::class, 'checkIn'];
    }

    #[DataProvider('laravelRoutes')]
    public function test_route_is_served_by_laravel(string $method, string $uri, string $controller, string $action): void
    {
        $app = $this->bootLegacyApp($this->pdo);
        $route = $app['router']->getRoutes()->match(Request::create($uri, $method));
        $served = [$route->getControllerClass(), $route->getActionMethod()];
        $this->releaseLegacyApp($app);

        $this->assertSame([$controller, $action], $served);
    }

    public function test_method_override_does_not_change_the_check_in_handler(): void
    {
        $account = $this->account('staff');

        // Symfony bỏ qua override sang `GET` kể cả khi bật; `PUT` mới chứng minh override bị tắt.
        foreach ([[['_method' => 'PUT'], []], [[], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT']]] as [$post, $server]) {
            $response = $this->send(
                'POST',
                '/api/staff/checkins',
                server: $server + ['HTTP_X_CSRF_TOKEN' => $account['token']],
                cookie: $account['cookie'],
                post: $post
            );
            $this->assertSame(
                [404, self::TICKET_NOT_FOUND],
                [$response->getStatusCode(), $response->getContent()]
            );
        }
    }

    // ==============================================================
    // Helpers
    // ==============================================================

    /** @param array<string,mixed> $expected */
    private function assertResponse(array $expected, string $method, Response $response): void
    {
        $body = (string) $response->getContent();
        $this->assertSame($expected['status'], $response->getStatusCode(), $body);
        if (isset($expected['type'])) {
            $this->assertSame($expected['type'], $response->headers->get('Content-Type'));
        }
        if (isset($expected['noStore'])) {
            $this->assertSame(
                $expected['noStore'],
                str_contains((string) $response->headers->get('Cache-Control'), 'no-store')
            );
        }
        if (array_key_exists('referrer', $expected)) {
            $this->assertSame($expected['referrer'], $response->headers->get('Referrer-Policy'));
        }
        if (isset($expected['location'])) {
            $this->assertSame($expected['location'], $response->headers->get('Location'));
        }
        if (isset($expected['allow'])) {
            $this->assertSame($expected['allow'], $response->headers->get('Allow'));
        }
        if ($method === 'HEAD') {
            $this->assertSame('', $body);
            return;
        }
        if (isset($expected['body'])) {
            $this->assertSame($expected['body'], $body);
        }
        if (isset($expected['contains'])) {
            $this->assertStringContainsString($expected['contains'], $body);
        }
    }

    /** @return array{cookie:string,token:string,visitorId:int}|null */
    private function account(string $role): ?array
    {
        if ($role === 'none') {
            return null;
        }
        if ($role === 'guest') {
            $session = $this->guestCookie($this->pdo);
        } else {
            $userId = $this->seedUserFixture('p9-' . bin2hex(random_bytes(8)) . '@example.com', roleCode: $role);
            $this->trackUserId($userId);
            $session = $this->loginCookie($userId, $this->pdo);
        }
        $this->trackSessionId($session['visitorId']);

        return $session;
    }

    private function faultConnection(): FaultInjectingPdo
    {
        $config = require dirname(__DIR__, 3) . '/config/cinema/database.php';
        $pdo = new FaultInjectingPdo(
            'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['name'] . ';charset=utf8mb4',
            $config['user'],
            $config['password']
        );
        $this->assertSame(
            ['cinema_booking_test', 'cinema_app@%', '8.4.13', getenv('CINEMA_VERIFY_SERVER_UUID')],
            $pdo->query('SELECT DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid')->fetch(PDO::FETCH_NUM)
        );

        return $pdo;
    }

    /**
     * Một request qua kernel thật, trả response gốc.
     *
     * @param array<string,string> $server
     * @param array<string,mixed> $post
     */
    private function send(
        string $method,
        string $uri,
        array $server = [],
        ?string $cookie = null,
        ?PDO $pdo = null,
        array $post = [],
        ?string $content = null
    ): Response {
        $env = ['CINEMA_APP_ENV' => 'test', 'CINEMA_APP_KEYS' => $this->tokenKeySpec];

        return $this->withLegacyEnv($env, function () use ($method, $uri, $server, $cookie, $pdo, $post, $content): Response {
            $app = $this->bootLegacyApp($pdo ?? $this->pdo);
            $request = Request::createFromBase(SymfonyRequest::create(
                $uri,
                $method,
                $post,
                $cookie === null ? [] : ['cinema_session' => $cookie],
                [],
                $server,
                $content
            ));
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
        });
    }
}
