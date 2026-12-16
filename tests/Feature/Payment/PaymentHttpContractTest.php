<?php

declare(strict_types=1);

namespace App\Tests\Feature\Payment;

use App\Services\Payment\FakeGateway;
use App\Services\VisitorService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\DispatchesHttp;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hợp đồng HTTP của năm route thanh toán, ghim trên Router cũ trước khi chuyển sang Laravel (P8): sai
 * method, path không đúng nguyên văn, nguồn token CSRF, IPN không cần phiên và route fake vắng mặt ở
 * production. Chỉ chạy trên verify stack.
 */
final class PaymentHttpContractTest extends TestCase
{
    use BookingFixtureTrait;
    use DispatchesHttp;

    private const NO_SESSION = '{"ok":false,"error":"no_session"}';
    private const INVALID_CSRF = '{"ok":false,"error":"invalid_csrf"}';
    private const INVALID_PROVIDER = '{"ok":false,"error":"invalid_provider"}';
    private const NOT_FOUND = '{"ok":false,"error":"not_found"}';
    private const NOT_ALLOWED = '{"ok":false,"error":"method_not_allowed"}';
    private const JSON = 'application/json; charset=utf-8';
    private const SECRET = 'contract-secret';

    private string $appKeys = '';

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
        $this->appKeys = 'k1:' . base64_encode(random_bytes(32));
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('PaymentHttpContractTest');
    }

    // ==============================================================
    // Sai method
    // ==============================================================

    public static function wrongApiMethods(): iterable
    {
        yield 'pay GET' => ['GET', '/api/bookings/pay', 'POST'];
        yield 'pay PUT' => ['PUT', '/api/bookings/pay', 'POST'];
        yield 'pay HEAD' => ['HEAD', '/api/bookings/pay', 'POST'];
        yield 'status POST' => ['POST', '/api/bookings/payment-status', 'GET'];
        yield 'status HEAD' => ['HEAD', '/api/bookings/payment-status?code=x', 'GET'];
        yield 'status DELETE' => ['DELETE', '/api/bookings/payment-status', 'GET'];
        yield 'ipn GET' => ['GET', '/api/payments/fake/ipn', 'POST'];
        yield 'ipn PUT' => ['PUT', '/api/payments/fake/ipn', 'POST'];
        yield 'ipn HEAD' => ['HEAD', '/api/payments/fake/ipn', 'POST'];
        yield 'ipn OPTIONS' => ['OPTIONS', '/api/payments/fake/ipn', 'POST'];
    }

    #[DataProvider('wrongApiMethods')]
    public function test_wrong_api_method_is_json_405_with_allow(string $method, string $uri, string $allow): void
    {
        $before = $this->databaseState();
        $visitors = $this->countSessions();

        $response = $this->send($method, $uri);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame($allow, $response->headers->get('Allow'));
        $this->assertSame($method === 'HEAD' ? '' : self::NOT_ALLOWED, (string) $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame($visitors, $this->countSessions());
        $this->assertSame($before, $this->databaseState());
    }

    public static function wrongPageMethods(): iterable
    {
        yield 'return POST' => ['POST', '/payments/return'];
        yield 'return PUT' => ['PUT', '/payments/return'];
        yield 'fake page POST' => ['POST', '/payments/fake/pay'];
    }

    /** `Allow` của trang HTML do `header()` của SAPI phát nên CLI không thấy; kiểm status và body. */
    #[DataProvider('wrongPageMethods')]
    public function test_wrong_page_method_is_html_405(string $method, string $uri): void
    {
        $response = $this->send($method, $uri);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertStringContainsString('405', (string) $response->getContent());
    }

    public static function pageHeads(): iterable
    {
        yield 'return without provider' => ['/payments/return', 404];
        yield 'return without session' => ['/payments/return?provider=fake', 401];
        yield 'fake page without session' => ['/payments/fake/pay', 401];
    }

    /** Q-P8-6: Router cũ trả 405, route Laravel trả như GET nhưng không có body. */
    #[DataProvider('pageHeads')]
    public function test_head_page_follows_get(string $uri, int $status): void
    {
        $get = $this->send('GET', $uri);
        $head = $this->send('HEAD', $uri);

        $this->assertSame([$status, $status], [$get->getStatusCode(), $head->getStatusCode()]);
        $this->assertSame('', (string) $head->getContent());
    }

    // ==============================================================
    // Path không đúng nguyên văn
    // ==============================================================

    public static function inexactApiReads(): iterable
    {
        yield 'status trailing slash' => ['http://localhost/api/bookings/payment-status/?code=x'];
        yield 'status percent-encoded' => ['/api/bookings/%70ayment-status?code=x'];
        yield 'ipn GET trailing slash' => ['http://localhost/api/payments/fake/ipn/?v=1'];
        yield 'unknown payment api' => ['/api/payments/unknown'];
    }

    #[DataProvider('inexactApiReads')]
    public function test_inexact_api_read_is_json_404(string $uri): void
    {
        $response = $this->send('GET', $uri);

        $this->assertSame([404, self::NOT_FOUND], [$response->getStatusCode(), $response->getContent()]);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public static function inexactPages(): iterable
    {
        yield 'return trailing slash' => ['http://localhost/payments/return/?provider=fake'];
        yield 'return percent-encoded' => ['/payments/%72eturn?provider=fake'];
        yield 'fake page trailing slash' => ['http://localhost/payments/fake/pay/?v=1'];
        yield 'fake page percent-encoded' => ['/payments/fake/%70ay'];
        yield 'unknown page' => ['/payments/unknown'];
    }

    #[DataProvider('inexactPages')]
    public function test_inexact_page_is_html_404(string $uri): void
    {
        $response = $this->send('GET', $uri);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('404', (string) $response->getContent());
    }

    public static function inexactPayPosts(): iterable
    {
        yield 'pay trailing slash' => ['http://localhost/api/bookings/pay/?v=1'];
        yield 'pay percent-encoded' => ['/api/bookings/%70ay'];
        yield 'pay unknown child' => ['/api/bookings/pay/unknown'];
    }

    #[DataProvider('inexactPayPosts')]
    public function test_inexact_pay_post_checks_session_then_csrf_then_route(string $uri): void
    {
        $anonymous = $this->send('POST', $uri);
        $this->assertSame([401, self::NO_SESSION], [$anonymous->getStatusCode(), $anonymous->getContent()]);

        $guest = $this->guest();
        $noToken = $this->send('POST', $uri, cookie: $guest['cookie']);
        $this->assertSame([403, self::INVALID_CSRF], [$noToken->getStatusCode(), $noToken->getContent()]);

        $passed = $this->send('POST', $uri, server: ['HTTP_X_CSRF_TOKEN' => $guest['token']], cookie: $guest['cookie']);
        $this->assertSame([404, self::NOT_FOUND], [$passed->getStatusCode(), $passed->getContent()]);
    }

    public static function inexactIpnPosts(): iterable
    {
        yield 'ipn trailing slash' => ['http://localhost/api/payments/fake/ipn/?v=1'];
        yield 'ipn percent-encoded' => ['/api/payments/fake/%69pn'];
    }

    #[DataProvider('inexactIpnPosts')]
    public function test_inexact_ipn_post_is_json_404_without_session(string $uri): void
    {
        $response = $this->send('POST', $uri);

        $this->assertSame([404, self::NOT_FOUND], [$response->getStatusCode(), $response->getContent()]);
    }

    // ==============================================================
    // Guard của pay
    // ==============================================================

    public static function csrfSources(): iterable
    {
        // [post, server, query, được qua]; `{token}` = token đúng, `{other}` = token của phiên khác.
        yield 'header' => [[], ['HTTP_X_CSRF_TOKEN' => '{token}'], '', true];
        yield 'body field' => [['_token' => '{token}'], [], '', true];
        yield 'body wins over header' => [['_token' => 'wrong'], ['HTTP_X_CSRF_TOKEN' => '{token}'], '', false];
        yield 'empty body field' => [['_token' => ''], ['HTTP_X_CSRF_TOKEN' => '{token}'], '', false];
        yield 'array body field' => [['_token' => ['{token}']], ['HTTP_X_CSRF_TOKEN' => '{token}'], '', false];
        yield 'query token' => [[], [], '?_token={token}', false];
        yield 'same-origin header' => [[], ['HTTP_SEC_FETCH_SITE' => 'same-origin'], '', false];
        yield 'other session token' => [[], ['HTTP_X_CSRF_TOKEN' => '{other}'], '', false];
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,string> $server
     */
    #[DataProvider('csrfSources')]
    public function test_pay_csrf_token_sources(array $post, array $server, string $query, bool $passes): void
    {
        $guest = $this->guest();
        $other = $this->guest();
        $swap = static fn (string $value): string => strtr($value, ['{token}' => $guest['token'], '{other}' => $other['token']]);
        array_walk_recursive($post, static function (mixed &$value) use ($swap): void {
            $value = $swap((string) $value);
        });

        $response = $this->send(
            'POST',
            '/api/bookings/pay' . $swap($query),
            $post,
            array_map($swap, $server),
            $guest['cookie']
        );

        $this->assertSame(
            $passes ? [422, self::INVALID_PROVIDER] : [403, self::INVALID_CSRF],
            [$response->getStatusCode(), $response->getContent()]
        );
        $this->assertSame(self::JSON, $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_pay_ignores_json_body_and_method_override(): void
    {
        $guest = $this->guest();
        $json = json_encode(['_token' => $guest['token'], 'provider' => 'fake'], JSON_THROW_ON_ERROR);
        $type = ['CONTENT_TYPE' => 'application/json'];

        $noHeader = $this->send('POST', '/api/bookings/pay', server: $type, cookie: $guest['cookie'], content: $json);
        $this->assertSame([403, self::INVALID_CSRF], [$noHeader->getStatusCode(), $noHeader->getContent()]);

        // Đọc được JSON thì đã qua `provider`.
        $withHeader = $this->send(
            'POST',
            '/api/bookings/pay',
            server: $type + ['HTTP_X_CSRF_TOKEN' => $guest['token']],
            cookie: $guest['cookie'],
            content: $json
        );
        $this->assertSame([422, self::INVALID_PROVIDER], [$withHeader->getStatusCode(), $withHeader->getContent()]);

        // F1: `GET` bị Symfony bỏ qua kể cả khi bật override; `PATCH` mới chứng minh override bị tắt.
        foreach ([
            [['_method' => 'PATCH'], []],
            [[], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'PATCH']],
        ] as [$post, $headers]) {
            $patched = $this->send(
                'POST',
                '/api/bookings/pay',
                $post + ['provider' => 'nope', '_token' => $guest['token']],
                $headers,
                $guest['cookie']
            );
            $expected = $post === [] ? [422, self::INVALID_PROVIDER] : [400, '{"ok":false,"error":"forbidden_field"}'];
            $this->assertSame($expected, [$patched->getStatusCode(), $patched->getContent()]);
        }

        $override = $this->send(
            'POST',
            '/api/bookings/payment-status',
            ['_method' => 'GET'],
            ['HTTP_X_CSRF_TOKEN' => $guest['token'], 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET'],
            $guest['cookie']
        );
        $this->assertSame([405, self::NOT_ALLOWED], [$override->getStatusCode(), $override->getContent()]);
    }

    // ==============================================================
    // Rate limit bắt đầu thanh toán
    // ==============================================================

    public function test_pay_is_limited_per_session_after_session_csrf_and_input_checks(): void
    {
        $guest = $this->guest();
        $config = ['cinema.app.rate_limit.payment_start.per_session' => 2];
        $headers = ['HTTP_X_CSRF_TOKEN' => $guest['token']];
        $valid = ['booking_code' => str_repeat('a', 48), 'provider' => 'fake'];
        $before = $this->databaseState();

        // Thiếu CSRF hoặc input sai không bị tính.
        for ($i = 0; $i < 3; $i++) {
            $noCsrf = $this->send('POST', '/api/bookings/pay', $valid, [], $guest['cookie'], config: $config);
            $this->assertSame(403, $noCsrf->getStatusCode());
            $badInput = $this->send('POST', '/api/bookings/pay', ['provider' => 'nope'], $headers, $guest['cookie'], config: $config);
            $this->assertSame(422, $badInput->getStatusCode());
        }
        for ($i = 1; $i <= 2; $i++) {
            $response = $this->send('POST', '/api/bookings/pay', $valid, $headers, $guest['cookie'], config: $config);
            $this->assertSame(404, $response->getStatusCode(), "Request {$i} còn trong hạn mức.");
        }
        $blocked = $this->send(
            'POST',
            '/api/bookings/pay',
            $valid,
            $headers + ['HTTP_IDEMPOTENCY_KEY' => 'm8a-' . bin2hex(random_bytes(8))],
            $guest['cookie'],
            config: $config
        );

        $this->assertSame(429, $blocked->getStatusCode());
        $retryAfter = (int) $blocked->headers->get('Retry-After');
        $this->assertGreaterThan(0, $retryAfter);
        $this->assertSame('{"error":"too_many_requests","retry_after":' . $retryAfter . '}', $blocked->getContent());
        $this->assertSame(self::JSON, $blocked->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $blocked->headers->get('Cache-Control'));
        $this->assertSame($before, $this->databaseState(), 'Không claim key, không tạo attempt.');
        // Đọc trạng thái không bị giới hạn.
        $status = $this->send('GET', '/api/bookings/payment-status?code=' . str_repeat('a', 48), [], [], $guest['cookie'], config: $config);
        $this->assertNotSame(429, $status->getStatusCode());
    }

    /** Request bị chặn với hold, đơn và key thật không đổi gì; hết chặn thì cùng request thành công. */
    public function test_blocked_create_and_pay_leave_real_rows_untouched(): void
    {
        [$guest, $hold] = $this->heldSeat();
        $headers = ['HTTP_X_CSRF_TOKEN' => $guest['token'], 'HTTP_IDEMPOTENCY_KEY' => 'm8a-' . bin2hex(random_bytes(8))];
        $create = ['hold_code' => $hold, 'contact' => ['name' => 'Khách 429', 'email' => 'm8a429@example.com']];
        $limit = ['cinema.app.rate_limit.booking_create.per_session' => 1];
        // Tiêu hết hạn mức bằng request qua được limiter nhưng không ghi gì (thiếu hold_code ⇒ 422).
        $this->assertSame(422, $this->send('POST', '/api/bookings', [], ['HTTP_X_CSRF_TOKEN' => $guest['token']], $guest['cookie'], config: $limit)->getStatusCode());
        $before = $this->databaseState();

        $blocked = $this->send('POST', '/api/bookings', $create, $headers, $guest['cookie'], config: $limit);

        $this->assertSame(429, $blocked->getStatusCode(), (string) $blocked->getContent());
        $this->assertSame($before, $this->databaseState(), 'Hold, đơn, key idempotency không đổi.');
        $code = $this->jsonBody($this->send('POST', '/api/bookings', $create, $headers, $guest['cookie']), 201)['booking']['code'];

        $pay = ['booking_code' => $code, 'provider' => 'fake'];
        $payHeaders = ['HTTP_X_CSRF_TOKEN' => $guest['token'], 'HTTP_IDEMPOTENCY_KEY' => 'm8a-' . bin2hex(random_bytes(8))];
        $limit = ['cinema.app.rate_limit.payment_start.per_session' => 1];
        // Mã đơn không tồn tại: qua limiter, trả 404, không ghi gì.
        $missing = ['booking_code' => str_repeat('c', 48), 'provider' => 'fake'];
        $this->assertSame(404, $this->send('POST', '/api/bookings/pay', $missing, ['HTTP_X_CSRF_TOKEN' => $guest['token']], $guest['cookie'], config: $limit)->getStatusCode());
        $before = $this->databaseState();
        $blocked = $this->send('POST', '/api/bookings/pay', $pay, $payHeaders, $guest['cookie'], config: $limit);

        $this->assertSame(429, $blocked->getStatusCode(), (string) $blocked->getContent());
        $this->assertSame($before, $this->databaseState(), 'Đơn, attempt, key idempotency không đổi.');
        $this->jsonBody($this->send('POST', '/api/bookings/pay', $pay, $payHeaders, $guest['cookie']), 201);
    }

    public function test_pay_rate_limit_storage_failure_is_json_503(): void
    {
        [$guest, $code] = $this->pendingBooking();
        $before = $this->databaseState();
        $log = (string) tempnam(sys_get_temp_dir(), 'm8a-pay-');
        $previous = ini_set('error_log', $log);
        try {
            $response = $this->send(
                'POST',
                '/api/bookings/pay',
                ['booking_code' => $code, 'provider' => 'fake'],
                ['HTTP_X_CSRF_TOKEN' => $guest['token']],
                $guest['cookie'],
                config: self::unreachableCache()
            );
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertSame(503, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('{"error":"service_unavailable","message":"Rate limit service unavailable"}', $response->getContent());
        $this->assertStringContainsString('[rate_limit] storage failure', $logged);
        $this->assertSame($before, $this->databaseState());
    }

    public function test_pay_is_limited_per_ip_across_sessions(): void
    {
        $config = [
            'cinema.app.rate_limit.payment_start.per_session' => 100,
            'cinema.app.rate_limit.payment_start.per_ip' => 1,
        ];
        $valid = ['booking_code' => str_repeat('b', 48), 'provider' => 'fake'];
        $send = function (array $guest, string $ip) use ($config, $valid): int {
            return $this->send(
                'POST',
                '/api/bookings/pay',
                $valid,
                ['HTTP_X_CSRF_TOKEN' => $guest['token'], 'REMOTE_ADDR' => $ip],
                $guest['cookie'],
                config: $config
            )->getStatusCode();
        };

        $this->assertSame(404, $send($this->guest(), '192.0.2.41'));
        $this->assertSame(429, $send($this->guest(), '192.0.2.41'));
        $this->assertSame(404, $send($this->guest(), '192.0.2.42'));
    }

    // ==============================================================
    // IPN và route fake
    // ==============================================================

    public function test_ipn_accepts_without_csrf_and_without_session_cookie(): void
    {
        $fx = $this->makeFixture();
        $guest = $this->guest();
        $headers = ['HTTP_X_CSRF_TOKEN' => $guest['token']];
        $held = $this->jsonBody($this->send(
            'POST',
            '/api/holds',
            ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][0]]],
            $headers,
            $guest['cookie']
        ), 201);
        $created = $this->jsonBody($this->send(
            'POST',
            '/api/bookings',
            ['hold_code' => $held['hold']['code'], 'contact' => ['name' => 'Khách IPN', 'email' => 'ipn@example.com']],
            $headers,
            $guest['cookie']
        ), 201);
        $code = $created['booking']['code'];
        $this->jsonBody($this->send(
            'POST',
            '/api/bookings/pay',
            ['booking_code' => $code, 'provider' => 'fake'],
            $headers,
            $guest['cookie']
        ), 201);
        $query = $this->pdo->prepare('SELECT p.merchant_ref, p.amount_vnd FROM payment_transactions p'
            . ' JOIN bookings b ON b.id = p.booking_id WHERE b.public_code = ?');
        $query->execute([$code]);
        $attempt = $query->fetch();
        $fields = (new FakeGateway(self::SECRET))
            ->notificationFields($attempt['merchant_ref'], (int) $attempt['amount_vnd'], 'success');
        $sessions = $this->laravelSessionCount();

        $response = $this->send(
            'POST',
            '/api/payments/fake/ipn',
            $fields,
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            content: http_build_query($fields)
        );

        $this->assertSame([200, '{"ok":true}'], [$response->getStatusCode(), $response->getContent()]);
        $this->assertSame([], $response->headers->getCookies());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame($sessions, $this->laravelSessionCount(), 'IPN không được ghi phiên.');
        $this->assertSame('confirmed', $this->bookingByCode($code)['status']);
    }

    /** M8a D7: thông báo bị từ chối đếm theo IP và cổng; thông báo đúng chữ ký vẫn được xử lý. */
    public function test_rejected_ipn_is_limited_per_ip_but_signed_ipn_still_confirms(): void
    {
        $config = ['cinema.app.rate_limit.ipn_rejected.per_ip' => 2];
        $code = $this->pendingBookingWithFakeAttempt();
        $attempt = $this->fakeAttempt($code);
        $forged = ['merchant_ref' => $attempt['merchant_ref'], 'amount_vnd' => '1', 'result' => 'success', 'sig' => 'bad'];
        $ipn = fn (array $fields, string $ip, string $type = 'application/x-www-form-urlencoded'): Response => $this->send(
            'POST',
            '/api/payments/fake/ipn',
            $fields,
            ['CONTENT_TYPE' => $type, 'REMOTE_ADDR' => $ip],
            content: http_build_query($fields),
            config: $config
        );
        $sessions = $this->laravelSessionCount();

        $this->assertSame(400, $ipn($forged, '192.0.2.51')->getStatusCode());
        $this->assertSame(415, $ipn($forged, '192.0.2.51', 'text/plain')->getStatusCode(), 'Body hỏng cũng được tính.');
        $blocked = $ipn($forged, '192.0.2.51');
        $this->assertSame(429, $blocked->getStatusCode());
        $retryAfter = (int) $blocked->headers->get('Retry-After');
        $this->assertGreaterThan(0, $retryAfter);
        $this->assertSame('{"error":"too_many_requests","retry_after":' . $retryAfter . '}', $blocked->getContent());
        $this->assertStringContainsString('no-store', (string) $blocked->headers->get('Cache-Control'));
        $this->assertSame(400, $ipn($forged, '192.0.2.52')->getStatusCode(), 'IP khác có bucket riêng.');
        // Đã ký nhưng không có giao dịch: không bị tính, không bị chặn.
        $unknownRef = bin2hex(random_bytes(24));
        $unknown = (new FakeGateway(self::SECRET))->notificationFields($unknownRef, 1000, 'success');
        $this->assertSame(404, $ipn($unknown, '192.0.2.51')->getStatusCode());
        // Thông báo không khớp giao dịch nào được lưu làm audit mồ côi: dọn đúng dòng đó.
        $this->pdo->prepare('DELETE FROM payment_notifications WHERE merchant_ref = ? AND transaction_id IS NULL')
            ->execute([$unknownRef]);

        $signed = (new FakeGateway(self::SECRET))
            ->notificationFields($attempt['merchant_ref'], (int) $attempt['amount_vnd'], 'success');
        $accepted = $ipn($signed, '192.0.2.51');

        $this->assertSame([200, '{"ok":true}'], [$accepted->getStatusCode(), $accepted->getContent()]);
        $this->assertSame('confirmed', $this->bookingByCode($code)['status']);
        $this->assertSame($sessions, $this->laravelSessionCount(), 'IPN không được ghi phiên.');
    }

    public function test_rejected_ipn_is_acknowledged_when_rate_limit_storage_fails(): void
    {
        $config = ['cinema.app.rate_limit.ipn_rejected.per_ip' => 1];
        $forged = ['merchant_ref' => 'x', 'amount_vnd' => '1', 'result' => 'success', 'sig' => 'bad'];
        $server = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => '192.0.2.53'];
        $this->assertSame(400, $this->send('POST', '/api/payments/fake/ipn', $forged, $server, content: http_build_query($forged), config: $config)->getStatusCode());
        $log = (string) tempnam(sys_get_temp_dir(), 'm8a-ipn-');
        $previous = ini_set('error_log', $log);
        try {
            $response = $this->send(
                'POST',
                '/api/payments/fake/ipn',
                $forged,
                $server,
                content: http_build_query($forged),
                // Bảng cache nằm trên connection không tới được: mọi lệnh rate limit ném PDOException.
                config: $config + self::unreachableCache()
            );
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertSame(400, $response->getStatusCode(), 'Lỗi bảng cache không chặn thông báo.');
        $this->assertStringContainsString('[rate_limit] storage failure', $logged);
    }

    public function test_fake_routes_absent_in_production(): void
    {
        $production = ['CINEMA_APP_ENV' => 'production', 'CINEMA_PAYMENT_PROVIDERS' => ''];
        $before = $this->databaseState();

        $page = $this->send('GET', '/payments/fake/pay?provider=fake', env: $production);
        $this->assertSame(404, $page->getStatusCode());
        $ipn = $this->send('POST', '/api/payments/fake/ipn', env: $production);
        $this->assertSame([404, self::NOT_FOUND], [$ipn->getStatusCode(), $ipn->getContent()]);
        $this->assertSame([], $ipn->headers->getCookies(), 'Cổng giả tắt: IPN vẫn ngoài vòng đời phiên.');
        $wrongMethod = $this->send('PUT', '/api/payments/fake/ipn', env: $production);
        $this->assertSame([404, self::NOT_FOUND], [$wrongMethod->getStatusCode(), $wrongMethod->getContent()]);
        $this->assertSame($before, $this->databaseState());
    }

    /** Ngoài production, tắt cổng `fake` cũng làm route fake vắng mặt; IPN vẫn không mở phiên. */
    public function test_fake_routes_absent_when_provider_disabled(): void
    {
        $disabled = ['CINEMA_PAYMENT_PROVIDERS' => ''];
        $before = $this->databaseState();
        $sessions = $this->laravelSessionCount();

        $ipn = $this->send('POST', '/api/payments/fake/ipn', env: $disabled);
        $this->assertSame([404, self::NOT_FOUND], [$ipn->getStatusCode(), $ipn->getContent()]);
        $this->assertSame([], $ipn->headers->getCookies());
        $this->assertSame($sessions, $this->laravelSessionCount());
        $page = $this->send('GET', '/payments/fake/pay?code=x', env: $disabled);
        $this->assertSame(404, $page->getStatusCode());
        $this->assertSame($before, $this->databaseState());
    }

    /** @return array<string,array{array<string,string>,array<string,string>,int,int}> */
    public static function togglesAfterRegistration(): array
    {
        $on = ['CINEMA_PAYMENT_PROVIDERS' => 'fake'];
        $off = ['CINEMA_PAYMENT_PROVIDERS' => ''];

        return [
            'tắt cổng sau khi đăng ký route' => [$on, $off, 404, 404],
            'sang production sau khi đăng ký route' => [$on, ['CINEMA_APP_ENV' => 'production'] + $off, 404, 404],
            // Cổng bật: IPN rỗng tới được controller và bị từ chối vì thiếu chữ ký.
            'bật cổng sau khi đăng ký lúc tắt' => [$off, $on, 400, 401],
        ];
    }

    /**
     * Route đăng ký theo một cấu hình (như `route:cache`) vẫn phải trả lời theo cấu hình lúc chạy.
     *
     * @param array<string,string> $atBoot
     * @param array<string,string> $atRuntime
     */
    #[DataProvider('togglesAfterRegistration')]
    public function test_fake_gateway_follows_the_runtime_configuration(array $atBoot, array $atRuntime, int $ipn, int $page): void
    {
        $before = $this->databaseState();

        $response = $this->send('POST', '/api/payments/fake/ipn', env: $atBoot, envAfterBoot: $atRuntime);
        $this->assertSame($ipn, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame([], $response->headers->getCookies());
        $response = $this->send('GET', '/payments/fake/pay?code=x', env: $atBoot, envAfterBoot: $atRuntime);
        $this->assertSame($page, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($before, $this->databaseState());
    }

    // ==============================================================
    // Helpers
    // ==============================================================

    /**
     * Khách đang giữ một ghế, qua route thật.
     *
     * @return array{0:array{cookie:string,token:string,visitorId:int},1:string} phiên, mã hold
     */
    private function heldSeat(): array
    {
        $fx = $this->makeFixture();
        $guest = $this->guest();
        $held = $this->jsonBody($this->send(
            'POST',
            '/api/holds',
            ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][0]]],
            ['HTTP_X_CSRF_TOKEN' => $guest['token']],
            $guest['cookie']
        ), 201);

        return [$guest, $held['hold']['code']];
    }

    /** @return array{0:array{cookie:string,token:string,visitorId:int},1:string} phiên, mã đơn chờ thanh toán */
    private function pendingBooking(): array
    {
        [$guest, $hold] = $this->heldSeat();
        $code = $this->jsonBody($this->send(
            'POST',
            '/api/bookings',
            ['hold_code' => $hold, 'contact' => ['name' => 'Khách IPN', 'email' => 'ipn@example.com']],
            ['HTTP_X_CSRF_TOKEN' => $guest['token']],
            $guest['cookie']
        ), 201)['booking']['code'];

        return [$guest, $code];
    }

    /** Đơn chờ thanh toán có một attempt `fake`, tạo qua route thật; trả mã đơn. */
    private function pendingBookingWithFakeAttempt(): string
    {
        [$guest, $code] = $this->pendingBooking();
        $this->jsonBody($this->send(
            'POST',
            '/api/bookings/pay',
            ['booking_code' => $code, 'provider' => 'fake'],
            ['HTTP_X_CSRF_TOKEN' => $guest['token']],
            $guest['cookie']
        ), 201);

        return $code;
    }

    /** @return array<string,mixed> cấu hình đưa bảng cache sang connection không tới được */
    private static function unreachableCache(): array
    {
        return [
            'database.connections.m8a-unreachable' => [
                'driver' => 'mysql', 'host' => 'invalid.invalid', 'port' => '3306',
                'database' => 'cinema_booking_test', 'username' => 'x', 'password' => 'x',
            ],
            'cache.stores.database.connection' => 'm8a-unreachable',
            'cache.stores.database.lock_connection' => 'm8a-unreachable',
        ];
    }

    /** @return array{merchant_ref:string,amount_vnd:int|string} */
    private function fakeAttempt(string $code): array
    {
        $query = $this->pdo->prepare('SELECT p.merchant_ref, p.amount_vnd FROM payment_transactions p'
            . ' JOIN bookings b ON b.id = p.booking_id WHERE b.public_code = ?');
        $query->execute([$code]);

        return $query->fetch();
    }

    /** @return array{cookie:string,token:string,visitorId:int} */
    private function guest(): array
    {
        $guest = $this->guestCookie($this->pdo);
        $this->trackSessionId($guest['visitorId']);

        return $guest;
    }

    private function laravelSessionCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
    }

    /** @return array<string,mixed> */
    private function jsonBody(Response $response, int $status): array
    {
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Một request qua kernel thật, trả response gốc.
     *
     * @param array<string,mixed> $post
     * @param array<string,string> $server
     * @param array<string,string> $env đè cấu hình mặc định của ca
     * @param array<string,string> $envAfterBoot đổi sau khi app đã đăng ký route
     */
    private function send(
        string $method,
        string $uri,
        array $post = [],
        array $server = [],
        ?string $cookie = null,
        ?string $content = null,
        array $env = [],
        array $envAfterBoot = [],
        array $config = []
    ): Response {
        $env += [
            'CINEMA_APP_ENV' => 'test',
            'CINEMA_APP_KEYS' => $this->appKeys,
            'CINEMA_PAYMENT_PROVIDERS' => 'fake',
            'CINEMA_PAYMENT_FAKE_SECRET' => self::SECRET,
        ];

        return $this->withLegacyEnv($env, function () use ($method, $uri, $post, $server, $cookie, $content, $env, $envAfterBoot, $config): Response {
            $app = $this->bootLegacyApp($this->pdo);
            foreach ($config as $key => $value) {
                $app['config']->set($key, $value);
            }
            if ($envAfterBoot !== []) {
                // Router cũ đọc env, controller đọc config của app: đổi cả hai.
                $runtime = $envAfterBoot + $env;
                foreach ($runtime as $name => $value) {
                    putenv("{$name}={$value}");
                }
                $app['config']->set('cinema.app.app_env', $runtime['CINEMA_APP_ENV']);
                $app['config']->set(
                    'cinema.app.payment.enabled_providers',
                    array_values(array_filter(explode(',', $runtime['CINEMA_PAYMENT_PROVIDERS'])))
                );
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
            // Cả route ngoài nhóm `web`: nếu nó lọt vào `web` thì hàng phiên vẫn được dọn.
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
