<?php

declare(strict_types=1);

namespace App\Tests\Feature\Booking;

use App\Http\Responses\UnavailableResponse;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\DispatchesHttp;
use App\Services\VisitorService;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hợp đồng HTTP của API giữ ghế, đặt vé và `/checkout`, ghim trên Router cũ trước khi chuyển route
 * sang Laravel (P7): thứ tự guard, nguồn token CSRF, sai method, path không đúng nguyên văn, rate limit
 * và lỗi lưu trữ. Không ca nào ghi hold, đơn hay key idempotency; chỉ chạy trên verify stack.
 */
final class BookingHttpContractTest extends TestCase
{
    use AuthFixtureTrait;
    use DispatchesHttp;

    private const NO_SESSION = '{"ok":false,"error":"no_session"}';
    private const INVALID_CSRF = '{"ok":false,"error":"invalid_csrf"}';
    private const INVALID_REQUEST = '{"ok":false,"error":"invalid_request"}';
    private const NOT_FOUND = '{"ok":false,"error":"not_found"}';
    private const JSON = 'application/json; charset=utf-8';

    private bool $identityVerified = false;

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
        $this->assertSame($this->baseline, $this->rowCounts(), 'Không ca nào được để lại dữ liệu.');
    }

    // ==============================================================
    // Sai method
    // ==============================================================

    /** Danh sách verb viết cứng theo Router cũ. */
    public static function wrongMethods(): iterable
    {
        yield 'hold current PUT' => ['PUT', '/api/holds/current', 'GET'];
        yield 'hold current HEAD' => ['HEAD', '/api/holds/current?showtime_id=1&start=1', 'GET'];
        yield 'hold GET' => ['GET', '/api/holds', 'POST'];
        yield 'hold HEAD' => ['HEAD', '/api/holds', 'POST'];
        yield 'hold OPTIONS' => ['OPTIONS', '/api/holds', 'POST'];
        yield 'replace DELETE' => ['DELETE', '/api/holds/replace', 'POST'];
        yield 'replace HEAD' => ['HEAD', '/api/holds/replace', 'POST'];
        yield 'release HEAD' => ['HEAD', '/api/holds/release', 'POST'];
        yield 'booking create HEAD' => ['HEAD', '/api/bookings', 'POST'];
        yield 'cancel HEAD' => ['HEAD', '/api/bookings/cancel', 'POST'];
        yield 'release GET' => ['GET', '/api/holds/release', 'POST'];
        yield 'booking current PATCH' => ['PATCH', '/api/bookings/current', 'GET'];
        yield 'booking current HEAD' => ['HEAD', '/api/bookings/current?code=x', 'GET'];
        yield 'booking GET' => ['GET', '/api/bookings', 'POST'];
        yield 'booking PUT' => ['PUT', '/api/bookings', 'POST'];
        yield 'cancel GET' => ['GET', '/api/bookings/cancel', 'POST'];
    }

    #[DataProvider('wrongMethods')]
    public function test_wrong_method_is_json_405_with_allow(string $method, string $uri, string $allow): void
    {
        $visitors = $this->countSessions();

        $response = $this->send($method, $uri);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame($allow, $response->headers->get('Allow'));
        $this->assertSame($method === 'HEAD' ? '' : '{"ok":false,"error":"method_not_allowed"}', (string) $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame($visitors, $this->countSessions(), 'Sai method không được tạo visitor.');
    }

    /** Override method bị tắt: POST kèm `_method`/header vẫn là POST, không lọt vào handler GET. */
    public function test_method_override_cannot_reach_read_handler(): void
    {
        $guest = $this->guest();

        foreach (['/api/holds/current', '/api/bookings/current'] as $path) {
            $response = $this->send(
                'POST',
                $path,
                post: ['_method' => 'GET', 'showtime_id' => '1'],
                server: ['HTTP_X_CSRF_TOKEN' => $guest['token'], 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET'],
                cookie: $guest['cookie']
            );

            $this->assertSame(405, $response->getStatusCode(), $path);
            $this->assertSame('{"ok":false,"error":"method_not_allowed"}', (string) $response->getContent(), $path);
        }
    }

    /** `Allow` của trang HTML do `header()` của SAPI phát nên CLI không thấy; kiểm danh sách trong body. */
    public function test_post_checkout_is_405_html(): void
    {
        $response = $this->send('POST', '/checkout');

        $this->assertSame(405, $response->getStatusCode());
        $this->assertStringContainsString('405', (string) $response->getContent());
        $this->assertStringContainsString('GET', (string) $response->getContent());
    }

    /** Q-P7-9: Router cũ trả 405, route Laravel trả như GET nhưng không có body. Ca 200 và path không nguyên văn ở CheckoutPageTest. */
    public function test_head_checkout_follows_get(): void
    {
        $get = $this->send('GET', '/checkout');
        $head = $this->send('HEAD', '/checkout');

        $this->assertSame([404, 404], [$get->getStatusCode(), $head->getStatusCode()]);
        $this->assertSame('', (string) $head->getContent());
    }

    // ==============================================================
    // Guard: phiên → CSRF → định tuyến, kể cả path không khai báo
    // ==============================================================

    public static function guardedPosts(): iterable
    {
        // [path, status khi đã qua guard, body khi đã qua guard]
        yield 'hold create' => ['/api/holds', 422, self::INVALID_REQUEST];
        yield 'hold replace' => ['/api/holds/replace', 422, self::INVALID_REQUEST];
        yield 'hold release' => ['/api/holds/release', 422, self::INVALID_REQUEST];
        yield 'booking create' => ['/api/bookings', 422, self::INVALID_REQUEST];
        yield 'booking cancel' => ['/api/bookings/cancel', 422, self::INVALID_REQUEST];
        yield 'hold current POST' => ['/api/holds/current', 405, '{"ok":false,"error":"method_not_allowed"}'];
        yield 'booking current POST' => ['/api/bookings/current', 405, '{"ok":false,"error":"method_not_allowed"}'];
        yield 'hold trailing slash' => ['http://localhost/api/holds/?v=1', 404, self::NOT_FOUND];
        yield 'replace trailing slash' => ['http://localhost/api/holds/replace/?v=1', 404, self::NOT_FOUND];
        yield 'release percent-encoded' => ['/api/holds/%72elease', 404, self::NOT_FOUND];
        yield 'booking trailing slash' => ['http://localhost/api/bookings/?v=1', 404, self::NOT_FOUND];
        yield 'cancel percent-encoded' => ['/api/bookings/%63ancel', 404, self::NOT_FOUND];
        yield 'hold unknown child' => ['/api/holds/unknown', 404, self::NOT_FOUND];
        yield 'booking unknown child' => ['/api/bookings/unknown', 404, self::NOT_FOUND];
    }

    #[DataProvider('guardedPosts')]
    public function test_post_checks_session_then_csrf_then_route(string $uri, int $status, string $body): void
    {
        $anonymous = $this->send('POST', $uri);
        $this->assertSame([401, self::NO_SESSION], [$anonymous->getStatusCode(), $anonymous->getContent()]);

        $guest = $this->guest();
        $noToken = $this->send('POST', $uri, cookie: $guest['cookie']);
        $this->assertSame([403, self::INVALID_CSRF], [$noToken->getStatusCode(), $noToken->getContent()]);
        $this->assertSame(self::JSON, $noToken->headers->get('Content-Type'));

        $passed = $this->send('POST', $uri, cookie: $guest['cookie'], server: ['HTTP_X_CSRF_TOKEN' => $guest['token']]);
        $this->assertSame([$status, $body], [$passed->getStatusCode(), $passed->getContent()]);
    }

    public static function inexactReads(): iterable
    {
        yield 'hold current trailing slash' => ['http://localhost/api/holds/current/?showtime_id=1'];
        yield 'hold current percent-encoded' => ['/api/holds/%63urrent?showtime_id=1'];
        yield 'hold root trailing slash' => ['http://localhost/api/holds/?v=1'];
        yield 'hold unknown child' => ['/api/holds/unknown'];
        yield 'booking current trailing slash' => ['http://localhost/api/bookings/current/?code=x'];
        yield 'booking current percent-encoded' => ['/api/bookings/%63urrent?code=x'];
        yield 'booking unknown child' => ['/api/bookings/unknown'];
    }

    #[DataProvider('inexactReads')]
    public function test_inexact_api_read_is_json_404(string $uri): void
    {
        $response = $this->send('GET', $uri);

        $this->assertSame([404, self::NOT_FOUND], [$response->getStatusCode(), $response->getContent()]);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    // ==============================================================
    // Nguồn token CSRF
    // ==============================================================

    public static function csrfSources(): iterable
    {
        foreach (['hold' => '/api/holds/release', 'booking' => '/api/bookings/cancel'] as $name => $path) {
            // [path, post, server, query, được qua]; `{token}` = token đúng, `{other}` = token của phiên khác.
            yield "$name header" => [$path, [], ['HTTP_X_CSRF_TOKEN' => '{token}'], '', true];
            yield "$name body field" => [$path, ['_token' => '{token}'], [], '', true];
            yield "$name body wins over header" => [$path, ['_token' => 'wrong'], ['HTTP_X_CSRF_TOKEN' => '{token}'], '', false];
            yield "$name empty body field" => [$path, ['_token' => ''], ['HTTP_X_CSRF_TOKEN' => '{token}'], '', false];
            yield "$name array body field" => [$path, ['_token' => ['{token}']], ['HTTP_X_CSRF_TOKEN' => '{token}'], '', false];
            yield "$name query token" => [$path, [], [], '?_token={token}', false];
            yield "$name same-origin header" => [$path, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin'], '', false];
            yield "$name other session token" => [$path, [], ['HTTP_X_CSRF_TOKEN' => '{other}'], '', false];
        }
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,string> $server
     */
    #[DataProvider('csrfSources')]
    public function test_csrf_token_sources(string $path, array $post, array $server, string $query, bool $passes): void
    {
        $guest = $this->guest();
        $other = $this->guest();
        $swap = static fn (string $value): string => strtr($value, ['{token}' => $guest['token'], '{other}' => $other['token']]);
        array_walk_recursive($post, static function (mixed &$value) use ($swap): void {
            $value = $swap((string) $value);
        });

        $response = $this->send('POST', $path . $swap($query), $post, array_map($swap, $server), $guest['cookie']);

        $this->assertSame(
            $passes ? [422, self::INVALID_REQUEST] : [403, self::INVALID_CSRF],
            [$response->getStatusCode(), $response->getContent()]
        );
    }

    public function test_json_body_is_ignored(): void
    {
        $guest = $this->guest();
        $type = ['CONTENT_TYPE' => 'application/json'];
        $json = json_encode(['_token' => $guest['token'], 'price_vnd' => 1, 'hold_code' => 'x'], JSON_THROW_ON_ERROR);

        $noHeader = $this->send('POST', '/api/bookings', server: $type, cookie: $guest['cookie'], content: $json);
        $this->assertSame([403, self::INVALID_CSRF], [$noHeader->getStatusCode(), $noHeader->getContent()]);

        // Đọc được JSON thì đã là 400 forbidden_field.
        $withHeader = $this->send(
            'POST',
            '/api/bookings',
            server: $type + ['HTTP_X_CSRF_TOKEN' => $guest['token']],
            cookie: $guest['cookie'],
            content: $json
        );
        $this->assertSame([422, self::INVALID_REQUEST], [$withHeader->getStatusCode(), $withHeader->getContent()]);
    }

    public static function inputErrors(): iterable
    {
        yield 'forbidden field first' => ['/api/bookings', ['price_vnd' => '1'], [], 400,
            '{"ok":false,"error":"forbidden_field","field":"price_vnd"}'];
        yield 'hold key empty' => ['/api/holds', ['showtime_id' => '1', 'seat_ids' => ['1']], ['HTTP_IDEMPOTENCY_KEY' => ''], 422,
            '{"ok":false,"error":"invalid_idempotency_key"}'];
        yield 'booking key short' => ['/api/bookings', ['hold_code' => 'x'], ['HTTP_IDEMPOTENCY_KEY' => 'short'], 422,
            '{"ok":false,"error":"invalid_idempotency_key"}'];
        yield 'too many seats' => ['/api/holds', ['showtime_id' => '1', 'seat_ids' => ['1', '2', '3', '4', '5', '6', '7', '8', '9']], [], 422,
            '{"ok":false,"error":"invalid_seats"}'];
        yield 'contact not array' => ['/api/bookings', ['hold_code' => 'x', 'contact' => 'x'], [], 422, self::INVALID_REQUEST];
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,string> $server
     */
    #[DataProvider('inputErrors')]
    public function test_input_errors_after_guard(string $path, array $post, array $server, int $status, string $body): void
    {
        $guest = $this->guest();

        $response = $this->send('POST', $path, $post, $server + ['HTTP_X_CSRF_TOKEN' => $guest['token']], $guest['cookie']);

        $this->assertSame([$status, $body], [$response->getStatusCode(), $response->getContent()]);
        $this->assertSame(self::JSON, $response->headers->get('Content-Type'));
        $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));
    }

    public function test_reads_without_and_with_session(): void
    {
        $visitors = $this->countSessions();
        $holds = $this->send('GET', '/api/holds/current?showtime_id=1');
        $this->assertSame(200, $holds->getStatusCode());
        $this->assertSame(self::JSON, $holds->headers->get('Content-Type'));
        $this->assertSame('no-cache, private', $holds->headers->get('Cache-Control'));
        $body = json_decode((string) $holds->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['ok', 'csrf_token', 'csrf_header', 'hold', 'server_now'], array_keys($body));
        $this->assertNull($body['csrf_token']);

        $anonymous = $this->send('GET', '/api/bookings/current?code=x');
        $this->assertSame([401, self::NO_SESSION], [$anonymous->getStatusCode(), $anonymous->getContent()]);
        $noCode = $this->send('GET', '/api/bookings/current');
        $this->assertSame([422, self::INVALID_REQUEST], [$noCode->getStatusCode(), $noCode->getContent()]);
        $this->assertSame($visitors, $this->countSessions(), 'Đọc không có start=1 không tạo visitor.');

        $guest = $this->guest();
        $unknown = $this->send('GET', '/api/bookings/current?code=x', cookie: $guest['cookie']);
        $this->assertSame([404, '{"ok":false,"error":"booking_not_found"}'], [$unknown->getStatusCode(), $unknown->getContent()]);
    }

    // ==============================================================
    // Rate limit
    // ==============================================================

    public function test_only_create_hold_after_csrf_counts_toward_rate_limit(): void
    {
        $guest = $this->guest();
        $limit = (int) (require dirname(__DIR__, 3) . '/config/cinema/app.php')['rate_limit']['hold']['per_session'];
        $headers = ['HTTP_X_CSRF_TOKEN' => $guest['token']];

        for ($i = 0; $i <= $limit; $i++) {
            $this->assertSame(403, $this->send('POST', '/api/holds', cookie: $guest['cookie'])->getStatusCode());
        }
        for ($i = 1; $i <= $limit; $i++) {
            $status = $this->send('POST', '/api/holds', server: $headers, cookie: $guest['cookie'])->getStatusCode();
            $this->assertSame(422, $status, "Request {$i} còn trong hạn mức.");
        }
        $blocked = $this->send('POST', '/api/holds', server: $headers, cookie: $guest['cookie']);

        $this->assertSame(429, $blocked->getStatusCode());
        $this->assertSame(self::JSON, $blocked->headers->get('Content-Type'));
        $retryAfter = (int) $blocked->headers->get('Retry-After');
        $this->assertGreaterThan(0, $retryAfter);
        $this->assertSame('{"error":"too_many_requests","retry_after":' . $retryAfter . '}', $blocked->getContent());

        foreach (['/api/holds/replace', '/api/holds/release', '/api/bookings'] as $path) {
            $this->assertSame(422, $this->send('POST', $path, server: $headers, cookie: $guest['cookie'])->getStatusCode(), $path);
        }
    }

    public function test_booking_create_is_limited_per_session_after_csrf(): void
    {
        $guest = $this->guest();
        $limit = (int) (require dirname(__DIR__, 3) . '/config/cinema/app.php')['rate_limit']['booking_create']['per_session'];
        $headers = ['HTTP_X_CSRF_TOKEN' => $guest['token']];

        for ($i = 0; $i <= $limit; $i++) {
            $this->assertSame(403, $this->send('POST', '/api/bookings', cookie: $guest['cookie'])->getStatusCode());
        }
        for ($i = 1; $i <= $limit; $i++) {
            $status = $this->send('POST', '/api/bookings', server: $headers, cookie: $guest['cookie'])->getStatusCode();
            $this->assertSame(422, $status, "Request {$i} còn trong hạn mức.");
        }
        // Request bị chặn không được claim key idempotency (rowCounts kiểm ở tearDown).
        $blocked = $this->send(
            'POST',
            '/api/bookings',
            server: $headers + ['HTTP_IDEMPOTENCY_KEY' => 'm8a-' . bin2hex(random_bytes(8))],
            cookie: $guest['cookie']
        );

        $this->assertSame(429, $blocked->getStatusCode());
        $this->assertSame(self::JSON, $blocked->headers->get('Content-Type'));
        $retryAfter = (int) $blocked->headers->get('Retry-After');
        $this->assertGreaterThan(0, $retryAfter);
        $this->assertSame('{"error":"too_many_requests","retry_after":' . $retryAfter . '}', $blocked->getContent());
        // Bucket riêng: giữ ghế và hủy đơn không bị ảnh hưởng.
        foreach (['/api/holds', '/api/bookings/cancel'] as $path) {
            $this->assertSame(422, $this->send('POST', $path, server: $headers, cookie: $guest['cookie'])->getStatusCode(), $path);
        }
    }

    public function test_booking_create_is_limited_per_ip_across_sessions(): void
    {
        $config = [
            'cinema.app.rate_limit.booking_create.per_session' => 100,
            'cinema.app.rate_limit.booking_create.per_ip' => 2,
        ];
        $send = function (array $guest, string $ip) use ($config): int {
            return $this->send(
                'POST',
                '/api/bookings',
                server: ['HTTP_X_CSRF_TOKEN' => $guest['token'], 'REMOTE_ADDR' => $ip],
                cookie: $guest['cookie'],
                config: $config
            )->getStatusCode();
        };
        $first = $this->guest();
        $second = $this->guest();

        $this->assertSame([422, 422], [$send($first, '192.0.2.31'), $send($second, '192.0.2.31')]);
        $this->assertSame(429, $send($this->guest(), '192.0.2.31'));
        $this->assertSame(422, $send($first, '192.0.2.32'), 'IP khác có bucket riêng.');
    }

    public function test_booking_create_rate_limit_storage_failure_is_json_503(): void
    {
        $guest = $this->guest();
        $fault = $this->faultPdo();
        $fault->failExecute('/`cache`/', 1, 2013);

        $response = $this->quietly(fn (): Response => $this->send(
            'POST',
            '/api/bookings',
            server: ['HTTP_X_CSRF_TOKEN' => $guest['token']],
            cookie: $guest['cookie'],
            pdo: $fault
        ));

        $this->assertGreaterThan(0, $fault->executeCount('/`cache`/'), 'Lỗi phải thật sự được tiêm.');
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(
            '{"error":"service_unavailable","message":"Rate limit service unavailable"}',
            $response->getContent()
        );
    }

    public function test_rate_limit_storage_failure_is_json_503(): void
    {
        $guest = $this->guest();
        $fault = $this->faultPdo();
        $fault->failExecute('/`cache`/', 1, 2013);

        $response = $this->quietly(fn (): Response => $this->send(
            'POST',
            '/api/holds',
            server: ['HTTP_X_CSRF_TOKEN' => $guest['token']],
            cookie: $guest['cookie'],
            pdo: $fault
        ));

        $this->assertGreaterThan(0, $fault->executeCount('/`cache`/'), 'Lỗi phải thật sự được tiêm.');
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(
            '{"error":"service_unavailable","message":"Rate limit service unavailable"}',
            $response->getContent()
        );
    }

    // ==============================================================
    // Lỗi lưu trữ visitor
    // ==============================================================

    public static function visitorReads(): iterable
    {
        yield 'hold current' => ['GET', '/api/holds/current?showtime_id=1'];
        yield 'hold create' => ['POST', '/api/holds'];
        yield 'booking current' => ['GET', '/api/bookings/current?code=x'];
        yield 'booking create' => ['POST', '/api/bookings'];
        yield 'checkout' => ['GET', '/checkout?showtime_id=1'];
    }

    /** Body 503 là trang HTML chung; header cache được phép khác giữa Router cũ và Laravel (Q-P7-9). */
    #[DataProvider('visitorReads')]
    public function test_visitor_storage_failure_is_shared_html_503(string $method, string $uri): void
    {
        $guest = $this->guest();
        $fault = $this->faultPdo();
        $fault->failExecute('/`user_sessions`/', 1, 2013);

        $response = $this->quietly(fn (): Response => $this->send(
            $method,
            $uri,
            server: ['HTTP_X_CSRF_TOKEN' => $guest['token']],
            cookie: $guest['cookie'],
            pdo: $fault
        ));

        $this->assertGreaterThan(0, $fault->executeCount('/`user_sessions`/'), 'Lỗi phải thật sự được tiêm.');
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(UnavailableResponse::HTML, $response->getContent());
        $this->assertStringContainsStringIgnoringCase('text/html', (string) $response->headers->get('Content-Type'));
    }

    // ==============================================================
    // Helpers
    // ==============================================================

    /** @return array{cookie:string,token:string,visitorId:int} */
    private function guest(): array
    {
        return $this->guestCookie($this->authPdo());
    }

    /**
     * Một request qua kernel thật, trả response gốc.
     *
     * @param array<string,mixed> $post
     * @param array<string,string> $server
     */
    private function send(
        string $method,
        string $uri,
        array $post = [],
        array $server = [],
        ?string $cookie = null,
        ?string $content = null,
        ?PDO $pdo = null,
        array $config = []
    ): Response {
        $app = $this->bootLegacyApp($pdo ?? $this->authPdo());
        foreach ($config as $key => $value) {
            $app['config']->set($key, $value);
        }
        // Dựng như front controller (`Request::capture()`): body JSON được nạp vào bag input của Laravel.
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
    }

    private function faultPdo(): FaultInjectingPdo
    {
        $pdo = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());

        return $pdo;
    }

    /** @param callable():Response $work */
    private function quietly(callable $work): Response
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'booking-http-log-');
        $previous = ini_set('error_log', $file);
        try {
            return $work();
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($file);
        }
    }

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['users', 'user_sessions', 'seat_holds', 'bookings', 'idempotency_keys'] as $table) {
            $counts[$table] = (int) $this->authPdo()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }

        return $counts;
    }
}
