<?php

declare(strict_types=1);

namespace App\Tests\Feature\Http;

use App\Tests\Support\TestRequest as LegacyRequest;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\DispatchesHttp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hợp đồng của mọi request không có controller nhận: path lạ, sai method, `HEAD`, `/` cuối, path mã hóa và
 * cổng giả lập bị tắt. Kiểm response của kernel: status, header, body, menu và việc không tạo visitor.
 * Chỉ chạy trên verify stack.
 */
final class UnmatchedRequestContractTest extends TestCase
{
    use AuthFixtureTrait;
    use DispatchesHttp;

    private const GUEST_NAV = ['/', '/login', '/register'];
    private const MEMBER_NAV = ['/', '/account/bookings', '/logout'];
    // Menu trang khách hiện link theo quyền thật của tài khoản, kể cả trên trang lỗi.
    private const ADMIN_NAV = ['/', '/admin', '/staff/checkin', '/account/bookings', '/logout'];
    private const STAFF_NAV = ['/', '/staff/checkin', '/account/bookings', '/logout'];

    private const FRAGMENT_403 = '<div class="text-center py-5"><h1 class="display-1 text-danger">403</h1>'
        . '<h2>Không có quyền truy cập</h2><p class="text-muted">Tài khoản của bạn không được phép xem trang này.</p>'
        . '<a href="/" class="btn btn-primary">Về trang chủ</a></div>';
    private const FRAGMENT_404 = '<div class="text-center py-5"><h1 class="display-1 text-danger">404</h1>'
        . '<h2>Không tìm thấy trang</h2><p class="text-muted">Trang bạn yêu cầu không tồn tại trên hệ thống.</p>'
        . '<a href="/" class="btn btn-primary">Về trang chủ</a></div>';
    private const UNAVAILABLE_HTML = '<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8">'
        . '<title>503 — Service Unavailable</title></head><body>'
        . '<h1>503</h1><p>Dịch vụ tạm thời không sẵn sàng. Vui lòng thử lại sau.</p>'
        . '</body></html>';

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

    /** @return iterable<string, array{string, string, string, bool, array<string, mixed>}> */
    public static function requests(): iterable
    {
        $rows = [
            // Trang công khai.
            ['GET', '/nope', 'anon', false, self::page404(self::GUEST_NAV)],
            ['GET', '/nope', 'customer', false, self::page404(self::MEMBER_NAV)],
            ['HEAD', '/nope', 'anon', false, self::head(404, 'text/html; charset=utf-8')],
            ['POST', '/nope', 'anon', false, self::fragment404()],
            ['POST', '/movies', 'customer', false, self::fragment405('POST', '/movies', 'GET')],
            ['OPTIONS', '/', 'anon', false, self::fragment405('OPTIONS', '/', 'GET')],
            ['PUT', '/', 'anon', false, self::fragment405('PUT', '/', 'GET')],
            ['PUT', '/login', 'anon', false, self::fragment404()],
            ['POST', '/showtimes/seats', 'anon', false, self::fragment405('POST', '/showtimes/seats', 'GET')],
            // Route web khớp rồi mới bị từ chối nên cookie XSRF của framework vẫn được phát.
            ['GET', '/showtimes/seats/', 'anon', false, self::withXsrf(self::page404(self::GUEST_NAV))],
            ['GET', '/checkout/', 'customer', false, self::withXsrf(self::page404(self::MEMBER_NAV))],
            ['POST', '/health', 'anon', false, self::fragment405('POST', '/health', 'GET')],
            ['HEAD', '/health', 'anon', false, self::noSession(self::head(405, 'text/html; charset=utf-8'))],
            ['HEAD', '/bookings/view','anon', false, self::head(405, 'text/html; charset=utf-8')],
            ['POST', '/bookings/view', 'anon', false, self::fragment405('POST', '/bookings/view', 'GET')],

            // API ngoài các vùng có guard.
            ['GET', '/api', 'anon', false, self::api(404, 'not_found')],
            ['POST', '/api/nope', 'customer', false, self::api(404, 'not_found')],
            ['POST', '/api/showtime-seats', 'anon', false, self::api405('GET')],
            ['OPTIONS', '/api/concessions', 'anon', false, self::api405('GET')],
            ['GET', '/api/showtime-seats/', 'anon', false, self::noSession(self::api(404, 'not_found'))],
            ['POST', '/api/%62ookings/view', 'visitor', false, self::api(404, 'not_found')],

            // API quản trị: đăng nhập → quyền → CSRF → 405.
            ['GET', '/api/admin', 'anon', false, self::guard(401, 'unauthenticated')],
            ['GET', '/api/admin/movies/', 'anon', false, self::guard(401, 'unauthenticated')],
            ['GET', '/api/admin/nope', 'customer', false, self::guard(403, 'forbidden')],
            ['GET', '/api/admin/nope', 'admin', false, self::guard(403, 'forbidden')],
            ['PUT', '/api/admin/movies', 'anon', false, self::guard(401, 'unauthenticated')],
            ['PUT', '/api/admin/movies', 'customer', true, self::guard(403, 'forbidden')],
            ['PUT', '/api/admin/movies', 'staff', true, self::guard(403, 'forbidden')],
            ['PUT', '/api/admin/movies', 'admin', false, self::guard(403, 'invalid_csrf')],
            ['PUT', '/api/admin/movies', 'admin', true, self::api405('GET, POST')],
            ['DELETE', '/api/admin/movies/archive', 'admin', false, self::guard(403, 'invalid_csrf')],
            ['GET', '/api/admin/movies/update', 'admin', false, self::api405('POST')],
            ['OPTIONS', '/api/admin/movies', 'admin', false, self::api405('GET, POST')],
            ['GET', '/api/admin/%6Dovies', 'anon', false, self::guard(401, 'unauthenticated')],
            ['GET', '/api/admin/%6Dovies', 'admin', false, self::guard(403, 'forbidden')],
            ['HEAD', '/api/admin/movies/update', 'admin', false, self::head(405, 'application/json; charset=utf-8', 'no-store', 'POST')],

            // Trang quản trị.
            ['GET', '/admin', 'anon', false, self::toLogin()],
            ['GET', '/admin/x', 'customer', false, self::page403(self::MEMBER_NAV)],
            ['GET', '/admin/x', 'admin', false, self::page403(self::ADMIN_NAV)],
            ['GET', '/admin/movies/', 'admin', false, self::page403(self::ADMIN_NAV)],
            ['POST', '/admin/movies', 'anon', false, self::toLogin()],
            // Trang chặn của method ghi hiện menu khách kể cả khi đã đăng nhập.
            ['POST', '/admin/movies', 'admin', false, self::page403(self::GUEST_NAV)],
            ['POST', '/admin/movies', 'customer', true, self::page403(self::GUEST_NAV)],
            ['PUT', '/admin/showtimes/create', 'customer', false, self::page403(self::GUEST_NAV)],
            ['POST', '/admin/movies', 'admin', true, self::fragment405('POST', '/admin/movies', 'GET')],

            // Staff.
            ['GET', '/api/staff/checkins', 'anon', false, self::guard(401, 'unauthenticated', 'no-store')],
            ['GET', '/api/staff/checkins', 'customer', false, self::guard(403, 'forbidden', 'no-store')],
            ['GET', '/api/staff/checkins', 'staff', false, self::api405('POST')],
            ['PUT', '/api/staff/checkins', 'staff', false, self::guard(403, 'invalid_csrf', 'no-store')],
            ['GET', '/api/staff/nope', 'anon', false, self::guard(401, 'unauthenticated')],
            ['GET', '/api/staff/nope', 'staff', false, self::guard(403, 'forbidden')],
            ['GET', '/staff', 'anon', false, self::toLogin()],
            ['GET', '/staff/x', 'staff', false, self::page403(self::STAFF_NAV)],
            ['POST', '/staff/checkin', 'staff', false, self::page403(self::GUEST_NAV)],
            ['POST', '/staff/checkin', 'staff', true, self::fragment405('POST', '/staff/checkin', 'GET')],

            // Tài khoản: chỉ kiểm đăng nhập, không CSRF.
            ['GET', '/account', 'anon', false, self::toLogin()],
            ['GET', '/account', 'customer', false, self::page404(self::MEMBER_NAV, 'no-store')],
            ['GET', '/account/bookings/', 'customer', false, self::page404(self::MEMBER_NAV, 'no-store')],
            ['POST', '/account/x', 'customer', false, self::page404(self::GUEST_NAV, 'no-store')],
            ['POST', '/account/bookings', 'anon', false, self::toLogin()],
            ['POST', '/account/bookings', 'customer', false,
                ['cache' => 'no-store', 'allow' => 'GET'] + self::fragment405('POST', '/account/bookings', 'GET')],

            // Giữ ghế: POST cần phiên rồi CSRF; method khác đi thẳng tới 404/405.
            ['GET', '/api/holds', 'anon', false, self::api405('POST')],
            ['PUT', '/api/holds', 'visitor', false, self::api405('POST')],
            ['POST', '/api/holds/', 'anon', false, self::guard(401, 'no_session')],
            ['POST', '/api/holds/x', 'anon', false, self::guard(401, 'no_session')],
            ['POST', '/api/holds/x', 'visitor', false, self::guard(403, 'invalid_csrf')],
            ['POST', '/api/holds/x', 'visitor', true, self::api(404, 'not_found')],
            ['GET', '/api/holds/x', 'anon', false, self::api(404, 'not_found')],
            ['HEAD', '/api/holds/current?start=1', 'anon', false,
                self::head(405, 'application/json; charset=utf-8', 'no-store', 'GET')],
            ['HEAD', '/api/holds/current?start=1', 'visitor', false,
                self::head(405, 'application/json; charset=utf-8', 'no-store', 'GET')],

            // Đặt vé.
            ['POST', '/api/bookings/x', 'anon', false, self::guard(401, 'no_session')],
            ['POST', '/api/bookings/x', 'visitor', false, self::guard(403, 'invalid_csrf')],
            ['POST', '/api/bookings/x', 'visitor', true, self::api(404, 'not_found')],
            ['GET', '/api/bookings/view', 'anon', false, self::api405('POST')],
            ['DELETE', '/api/bookings', 'visitor', false, self::api405('POST')],
            ['HEAD', '/api/bookings/current', 'anon', false,
                self::head(405, 'application/json; charset=utf-8', 'no-store', 'GET')],

            // Thanh toán.
            ['GET', '/api/bookings/pay', 'anon', false, self::api405('POST')],
            ['POST', '/api/bookings/payment-status', 'visitor', false, self::api405('GET')],
            ['POST', '/payments/return', 'anon', false, self::fragment405('POST', '/payments/return', 'GET')],
            ['PUT', '/payments/fake/pay', 'customer', false, self::fragment405('PUT', '/payments/fake/pay', 'GET')],
            ['GET', '/api/payments/fake/ipn', 'anon', false, self::api405('POST')],
            ['GET', '/payments/return/', 'anon', false, self::page404(self::GUEST_NAV)],
            ['HEAD', '/api/bookings/payment-status', 'visitor', false,
                self::head(405, 'application/json; charset=utf-8', 'no-store', 'GET')],
            ['PUT', '/api/holds', 'anon', false, self::api405('POST')],

            // Vùng được so theo segment trên path thô.
            ['GET', '/api-x', 'anon', false, self::page404(self::GUEST_NAV)],
            ['GET', '/administrator', 'anon', false, self::page404(self::GUEST_NAV)],
            ['GET', '/staffing', 'customer', false, self::page404(self::MEMBER_NAV)],
            ['GET', '/accounts', 'anon', false, self::page404(self::GUEST_NAV)],
            ['GET', '/%61pi/nope', 'anon', false, self::page404(self::GUEST_NAV)],
            ['GET', '/%61dmin/x', 'anon', false, self::page404(self::GUEST_NAV)],

            // `/health` nằm ngoài phiên: biến thể path nhận 404 với menu khách kể cả khi đã đăng nhập.
            ['GET', '/health/', 'customer', false, self::noSession(self::page404(self::GUEST_NAV))],
            ['GET', '/%68ealth', 'customer', false, self::noSession(self::page404(self::GUEST_NAV))],
        ];

        foreach ($rows as $row) {
            yield self::label($row[0], $row[1], $row[2], $row[3]) => $row;
        }
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('requests')]
    public function test_unmatched_request(string $method, string $uri, string $actor, bool $csrf, array $expected): void
    {
        $session = $this->session($actor);
        $visitors = $this->countSessions();

        $response = $this->send($method, $uri, $session, $csrf);

        $this->assertContract($expected, $response);
        $this->assertSame($visitors, $this->countSessions(), 'Request không khớp không được tạo visitor.');
    }

    /** @return iterable<string, array{string, string, string, array<string, mixed>}> */
    public static function disabledGateway(): iterable
    {
        yield 'trang cổng giả' => ['GET', '/payments/fake/pay', 'customer', self::page404(self::MEMBER_NAV)];
        yield 'sai method trên trang' => ['PUT', '/payments/fake/pay', 'anon', self::fragment404()];
        yield 'IPN giả' => ['POST', '/api/payments/fake/ipn', 'anon', self::noSession(self::api(404, 'not_found'))];
        yield 'sai method trên IPN' => ['GET', '/api/payments/fake/ipn', 'anon', self::api(404, 'not_found')];
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('disabledGateway')]
    public function test_disabled_fake_gateway_is_not_found(
        string $method,
        string $uri,
        string $actor,
        array $expected
    ): void {
        $session = $this->session($actor);

        $response = $this->withLegacyEnv(
            ['CINEMA_PAYMENT_PROVIDERS' => ''],
            fn (): Response => $this->send($method, $uri, $session, false)
        );

        $this->assertContract($expected, $response);
    }

    /** @return iterable<string, array{string, string, string, array<string, mixed>}> */
    public static function storageFailures(): iterable
    {
        $page = ['status' => 503, 'type' => 'text/html; charset=utf-8', 'cache' => 'no-store',
            'contains' => '<h2>Service Unavailable</h2>'];
        $plain = ['status' => 503, 'type' => 'text/html; charset=utf-8', 'cache' => null,
            'body' => self::UNAVAILABLE_HTML];

        yield 'API quản trị' => ['GET', '/api/admin/nope', 'admin', self::guard(503, 'service_unavailable')];
        yield 'API check-in' => ['GET', '/api/staff/checkins', 'staff', self::guard(503, 'service_unavailable', 'no-store')];
        yield 'trang quản trị' => ['GET', '/admin/x', 'admin', $page];
        yield 'trang tài khoản' => ['GET', '/account/x', 'customer', $page];
        yield 'trang trả về' => ['PUT', '/payments/return', 'customer', $page];
        yield 'trang cổng giả' => ['PUT', '/payments/fake/pay', 'customer', ['referrer' => 'no-referrer'] + $page];
        yield 'API thanh toán' => ['GET', '/api/bookings/pay', 'customer',
            ['status' => 503, 'type' => 'application/json; charset=utf-8', 'cache' => 'no-store', 'body' => '{"ok":false}']];
        yield 'API giữ ghế' => ['GET', '/api/holds', 'customer', $plain];
        yield 'API đặt vé' => ['POST', '/api/bookings/x', 'customer', $plain];
        yield 'trang công khai đọc' => ['GET', '/nope', 'customer', $plain];
        // Không đọc visitor thì lỗi storage không đổi kết quả.
        yield 'trang công khai ghi' => ['POST', '/nope', 'customer', self::fragment404()];
        yield 'API không guard' => ['GET', '/api/nope', 'customer', self::api(404, 'not_found')];
        yield 'HEAD trên route thật' => ['HEAD', '/api/bookings/payment-status', 'customer',
            ['status' => 503, 'type' => 'text/html; charset=utf-8', 'cache' => 'no-store',
                'referrer' => 'no-referrer', 'body' => '']];
        yield 'POST sai method cùng path' => ['POST', '/api/bookings/payment-status', 'customer',
            ['status' => 503, 'type' => 'application/json; charset=utf-8', 'cache' => 'no-store', 'body' => '{"ok":false}']];

        // Lỗi ngoài bước đọc visitor: phiên Laravel hỏng ra trang 503 chung, tra quyền hỏng ra 503 của vùng.
        $generic = ['referrer' => 'no-referrer', 'cache' => 'no-store'] + $plain;
        yield 'đọc phiên Laravel' => ['POST', '/nope', 'customer', $generic, '/from `sessions`/i'];
        yield 'tra quyền API' => ['PUT', '/api/admin/movies', 'admin',
            self::guard(503, 'service_unavailable'), '/`user_roles`/i'];
        yield 'tra quyền trang' => ['POST', '/admin/movies', 'admin', $page, '/`user_roles`/i'];
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('storageFailures')]
    public function test_storage_failure(
        string $method,
        string $uri,
        string $actor,
        array $expected,
        string $failing = '/from `user_sessions`/i'
    ): void {
        $session = $this->session($actor);
        $pdo = new FaultInjectingPdo(
            sprintf(
                'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
                getenv('CINEMA_DB_HOST') ?: 'db',
                getenv('CINEMA_DB_PORT') ?: '3306'
            ),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD')
        );
        $pdo->failExecute($failing, 10, 1234);
        $log = (string) tempnam(sys_get_temp_dir(), 'p11-unmatched-');
        $previous = ini_set('error_log', $log);

        try {
            $response = $this->send($method, $uri, $session, true, $pdo);
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertGreaterThan(0, $pdo->executeCount($failing), 'Lỗi tiêm phải được chạm tới.');
        $this->assertStringNotContainsString('injected by', $logged, 'Log không được chứa message của lỗi.');
        // Cookie khi lỗi phụ thuộc chỗ lỗi nổ ra, không thuộc hợp đồng.
        $this->assertContract(['cookies' => null] + $expected, $response);
    }

    /** @return iterable<string, array{string, string, string, array<string,string>, array<string,string>, ?string, int}> */
    public static function tokenSources(): iterable
    {
        $form = 'application/x-www-form-urlencoded';
        $valid = '{token}';

        yield 'token ở query bị bỏ qua' => ['POST', '/api/holds/x', 'visitor', ['_token' => $valid], [], null, 403];
        yield 'token trong JSON bị bỏ qua' => ['POST', '/api/holds/x', 'visitor', [],
            ['CONTENT_TYPE' => 'application/json'], '{"_token":"{token}"}', 403];
        yield 'body rỗng đè header đúng' => ['POST', '/api/admin/movies/detail', 'admin', [],
            ['CONTENT_TYPE' => $form, 'HTTP_X_CSRF_TOKEN' => $valid], '_token=', 403];
        yield 'body đúng, không header' => ['POST', '/api/holds/x', 'visitor', [],
            ['CONTENT_TYPE' => $form], '_token={token}', 404];
        yield 'same-origin không token' => ['POST', '/api/holds/x', 'visitor', [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin'], null, 403];
        yield 'DELETE chỉ nhận header' => ['DELETE', '/api/admin/movies/archive', 'admin', [],
            ['HTTP_X_CSRF_TOKEN' => $valid], null, 405];
        yield 'DELETE same-origin không token' => ['DELETE', '/api/admin/movies/archive', 'admin', [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin'], null, 403];
        yield 'DELETE không đọc token trong body' => ['DELETE', '/api/admin/movies/archive', 'admin', [],
            ['CONTENT_TYPE' => $form], '_token={token}', 403];
        yield 'trang quản trị bỏ token ở query' => ['POST', '/admin/movies', 'admin', ['_token' => $valid], [], null, 403];
    }

    /**
     * @param array<string,string> $query
     * @param array<string,string> $server
     */
    #[DataProvider('tokenSources')]
    public function test_csrf_token_sources(
        string $method,
        string $path,
        string $actor,
        array $query,
        array $server,
        ?string $body,
        int $status
    ): void {
        $session = $this->session($actor);
        $fill = static fn (string $value): string => str_replace('{token}', (string) $session['token'], $value);
        $post = [];
        $attributes = [];
        if ($body !== null) {
            $attributes['__rawBody'] = $fill($body);
            if (($server['CONTENT_TYPE'] ?? '') === 'application/x-www-form-urlencoded') {
                parse_str($fill($body), $post);
            }
        }
        $server = array_map($fill, $server) + ['REMOTE_ADDR' => '192.0.2.20'];
        $request = new LegacyRequest(
            $method,
            $path,
            array_map($fill, $query),
            $post,
            $server,
            ['cinema_session' => $session['cookie']],
            $attributes + (isset($server['CONTENT_TYPE']) ? ['__contentType' => $server['CONTENT_TYPE']] : [])
        );

        $this->dispatchLegacy($request);

        $this->assertSame($status, $this->legacyLastKernelResponse?->getStatusCode());
    }

    /** @return array{cookie: ?string, token: ?string} */
    private function session(string $actor): array
    {
        if ($actor === 'anon') {
            return ['cookie' => null, 'token' => null];
        }
        if ($actor === 'visitor') {
            return $this->guestCookie($this->authPdo());
        }
        $userId = $this->seedUserFixture('unmatched-' . bin2hex(random_bytes(12)) . '@example.com', roleCode: $actor);
        $this->trackUserId($userId);

        return $this->loginCookie($userId, $this->authPdo());
    }

    /** @param array{cookie: ?string, token: ?string} $session */
    private function send(
        string $method,
        string $uri,
        array $session,
        bool $csrf,
        ?FaultInjectingPdo $pdo = null
    ): Response {
        [$path, $queryString] = array_pad(explode('?', $uri, 2), 2, '');
        parse_str($queryString, $query);
        $server = ['REMOTE_ADDR' => '192.0.2.20'];
        if ($csrf) {
            $server['HTTP_X_CSRF_TOKEN'] = (string) $session['token'];
        }
        $cookies = $session['cookie'] === null ? [] : ['cinema_session' => $session['cookie']];
        $this->dispatchLegacy(LegacyRequest::forTest($method, $path, $query, [], $server, $cookies), $pdo);
        $response = $this->legacyLastKernelResponse;
        $this->assertNotNull($response);

        return $response;
    }

    /** @param array<string, mixed> $expected */
    private function assertContract(array $expected, Response $response): void
    {
        $body = (string) $response->getContent();
        $this->assertSame($expected['status'], $response->getStatusCode(), $body);
        if (isset($expected['type'])) {
            $this->assertSame($expected['type'], strtolower((string) $response->headers->get('Content-Type')));
        }
        // Symfony tự thêm `no-cache, private` khi response không đặt Cache-Control.
        $cache = (string) $response->headers->get('Cache-Control');
        $cache = $cache === 'no-cache, private' ? null : preg_replace('/, private\z/', '', $cache);
        $this->assertSame($expected['cache'] ?? null, $cache, 'Cache-Control');
        $this->assertSame($expected['location'] ?? null, $response->headers->get('Location'), 'Location');
        // Controller không đặt thì SecurityHeaders đặt mặc định.
        $this->assertSame(
            $expected['referrer'] ?? 'strict-origin-when-cross-origin',
            $response->headers->get('Referrer-Policy'),
            'Referrer-Policy'
        );
        // 405 của trang HTML ngoài `/account` đặt `Allow` qua SAPI ở code cũ nên kernel không thấy: không kiểm ở đây.
        if (isset($expected['allow'])) {
            $this->assertSame($expected['allow'], $response->headers->get('Allow'), 'Allow');
        }
        // Bị guard chặn hoặc không tồn tại thì không được lộ method.
        if (in_array($expected['status'], [302, 401, 403, 404], true)) {
            $this->assertNull($response->headers->get('Allow'), 'Allow');
        }
        $cookies = array_key_exists('cookies', $expected) ? $expected['cookies'] : ['cinema_session'];
        if ($cookies !== null) {
            $names = array_map(static fn ($cookie): string => $cookie->getName(), $response->headers->getCookies());
            $this->assertSame($cookies, $names, 'cookie');
        }
        if (array_key_exists('body', $expected)) {
            $this->assertSame($expected['body'], $body);
        }
        if (isset($expected['contains'])) {
            $this->assertStringContainsString($expected['contains'], $body);
        }
        if (isset($expected['fragment'])) {
            $this->assertStringNotContainsString('<html', $body);
            $this->assertSame($expected['fragment'], $this->normalize($body));
        }
        if (isset($expected['page'])) {
            $this->assertSame(1, preg_match('#<title>(.*?)</title>#s', $body, $title), $body);
            $this->assertSame($expected['page']['title'], $title[1]);
            $this->assertSame(1, preg_match('#<nav class="navbar.*?</nav>#s', $body, $nav));
            preg_match_all('#href="([^"]*)"#', $nav[0], $links);
            $this->assertSame($expected['page']['nav'], $links[1], 'menu');
            $this->assertSame(1, preg_match('#<main[^>]*>(.*?)</main>#s', $body, $main));
            $this->assertSame($expected['page']['main'], $this->normalize($main[1]));
        }
    }

    private function normalize(string $html): string
    {
        $collapsed = (string) preg_replace('/\s+/u', ' ', $html);

        return trim(str_replace('> <', '><', $collapsed));
    }

    private static function label(string $method, string $uri, string $actor, bool $csrf): string
    {
        return $method . ' ' . $uri . ' [' . $actor . ($csrf ? ', csrf' : '') . ']';
    }

    /**
     * Request không thuộc nhóm `web`: không phát cookie phiên.
     *
     * @param array<string, mixed> $expected
     * @return array<string, mixed>
     */
    private static function noSession(array $expected): array
    {
        return ['cookies' => []] + $expected;
    }

    /**
     * @param array<string, mixed> $expected
     * @return array<string, mixed>
     */
    private static function withXsrf(array $expected): array
    {
        return ['cookies' => ['XSRF-TOKEN', 'cinema_session']] + $expected;
    }

    /** @return array<string, mixed> */
    private static function api(int $status, string $error): array
    {
        return ['status' => $status, 'type' => 'application/json; charset=utf-8', 'cache' => 'no-store',
            'body' => '{"ok":false,"error":"' . $error . '"}'];
    }

    /** @return array<string, mixed> */
    private static function api405(string $allow): array
    {
        return ['allow' => $allow] + self::api(405, 'method_not_allowed');
    }

    /** @return array<string, mixed> */
    private static function guard(int $status, string $error, ?string $cache = null): array
    {
        return ['cache' => $cache] + self::api($status, $error);
    }

    /** @return array<string, mixed> */
    private static function toLogin(): array
    {
        return ['status' => 302, 'cache' => 'no-store', 'location' => '/login'];
    }

    /** @return array<string, mixed> */
    private static function head(int $status, string $type, ?string $cache = null, ?string $allow = null): array
    {
        return ['status' => $status, 'type' => $type, 'cache' => $cache, 'allow' => $allow, 'body' => ''];
    }

    /**
     * @param list<string> $nav
     * @return array<string, mixed>
     */
    private static function page403(array $nav): array
    {
        return ['status' => 403, 'type' => 'text/html; charset=utf-8', 'cache' => 'no-store',
            'page' => ['title' => '403 — Không có quyền truy cập', 'nav' => $nav, 'main' => self::FRAGMENT_403]];
    }

    /**
     * @param list<string> $nav
     * @return array<string, mixed>
     */
    private static function page404(array $nav, ?string $cache = null): array
    {
        return ['status' => 404, 'type' => 'text/html; charset=utf-8', 'cache' => $cache,
            'page' => ['title' => '404 — Không tìm thấy trang', 'nav' => $nav, 'main' => self::FRAGMENT_404]];
    }

    /** @return array<string, mixed> */
    private static function fragment404(): array
    {
        return ['status' => 404, 'type' => 'text/html; charset=utf-8', 'fragment' => self::FRAGMENT_404];
    }

    /** @return array<string, mixed> */
    private static function fragment405(string $method, string $path, string $allow): array
    {
        return ['status' => 405, 'type' => 'text/html; charset=utf-8', 'fragment' => '<div class="text-center py-5">'
            . '<h1 class="display-1 text-warning">405</h1><h2>Phương thức không được phép</h2>'
            . '<p class="text-muted"> Phương thức <code>' . $method . '</code> không được phép tại <code>' . $path
            . '</code>. </p><p>Phương thức được phép: <code>' . $allow . '</code></p>'
            . '<a href="/" class="btn btn-primary">Về trang chủ</a></div>'];
    }
}
