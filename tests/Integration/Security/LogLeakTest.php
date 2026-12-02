<?php

declare(strict_types=1);

namespace App\Tests\Integration\Security;

use App\Tests\Integration\Hold\HoldFixtureTrait;
use App\Tests\Support\DispatchesHttp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Harness log leak (F1c, R42): gửi request qua Apache thật của verify stack với sentinel
 * trong query/Referer/User-Agent/body rồi đọc log capture (-DCINEMA_LOG_CAPTURE) và assert
 * sentinel không xuất hiện. Positive control bắt buộc: dòng access log chứa correlation
 * marker của chính request + status (không có đường pass thay thế). Trước mọi assert vắng
 * sentinel, errorLogBarrier() bảo đảm error log (qua piped sed) đã ghi xong.
 *
 * M2b (applyVerified) không thêm route nên không thêm ca thật ở ĐÂY — log-leak của M2b là
 * test mức DB/file log trực tiếp trong `PaymentServiceApplyVerifiedTest.php` (không qua Apache,
 * vì chưa có route — xem D3, plan docs/plans/2026-11-16-m2b-payment-confirm-core.md). Batch có
 * route thật đầu tiên (dự kiến M2d) + M3a/M4a/M5b/M8a mới thêm ca thật bằng sendRequest +
 * waitForMarkedLine + assertSentinelAbsentFromLogs.
 *
 * M8a: route có tham số của khách, tài khoản và quản trị (M2–M7) gọi bằng phiên thật qua Apache; webhook payOS
 * mang dữ liệu người chuyển; IPN giả lập bị 429 (D7).
 */
final class LogLeakTest extends TestCase
{
    use HoldFixtureTrait;
    use DispatchesHttp;

    private const ACCESS_LOG = '/var/log/apache2/cinema-capture-access.log';
    private const ERROR_LOG = '/var/log/apache2/cinema-capture-error.log';

    /** @var array<string, int> */
    private array $offsets = [];

    /** @var array<string, true> Giá trị bí mật của phiên do Apache phát trong ca. */
    private array $sessionSecrets = [];

    /** Key rate limit mà Apache (prefix mặc định) ghi cho IPN bị từ chối từ 127.0.0.1; dọn ở tearDown. */
    private const APACHE_IPN_BUCKETS = ['fake', 'vnpay', 'payos'];

    /**
     * @return iterable<string, array{string, string, string}> vai, path, tham số mang sentinel (`{s}`)
     */
    public static function parameterisedRoutes(): iterable
    {
        yield 'checkout' => ['anon', '/checkout', 'code={s}'];
        yield 'trạng thái thanh toán' => ['anon', '/api/bookings/payment-status', 'code={s}'];
        yield 'đơn hiện tại' => ['anon', '/api/bookings/current', 'code={s}'];
        yield 'vé của tôi' => ['customer', '/account/bookings', 'page={s}'];
        yield 'chi tiết vé' => ['customer', '/account/bookings/show', 'code={s}'];
        yield 'admin đơn theo email' => ['admin', '/api/admin/bookings', 'q={s}%40example.com'];
        yield 'admin chi tiết đơn' => ['admin', '/api/admin/bookings/detail', 'code={s}'];
        yield 'admin thanh toán' => ['admin', '/api/admin/payments/detail', 'code={s}'];
        yield 'admin audit' => ['admin', '/api/admin/audit-logs', 'entity_type=booking&entity_id={s}'];
        yield 'admin mail lỗi' => ['admin', '/api/admin/failed-mails', 'q={s}'];
        yield 'admin TMDB tìm' => ['admin', '/api/admin/tmdb/search', 'q={s}'];
        yield 'admin TMDB xem trước' => ['admin', '/api/admin/tmdb/preview', 'tmdb_id={s}'];
        yield 'admin chi tiết phim' => ['admin', '/api/admin/movies/detail', 'movie_id={s}'];
        yield 'staff check-in' => ['staff', '/staff/checkin', 'token={s}'];
    }

    #[DataProvider('parameterisedRoutes')]
    public function testParameterisedRouteDoesNotLogQueryValue(string $actor, string $path, string $query): void
    {
        $this->setUpHoldFixture();

        try {
            $this->lockAndSnapshot();
            $sentinel = self::sentinel();
            $headers = [];
            if ($actor !== 'anon') {
                $userId = $this->seedUserFixture('m8a-leak-' . bin2hex(random_bytes(8)) . '@example.com', roleCode: $actor);
                $this->trackUserId($userId);
                $login = $this->loginCookie($userId, $this->pdo);
                $this->trackSessionId($login['visitorId']);
                $this->sessionSecrets[$login['cookie']] = true;
                $this->sessionSecrets[$login['token']] = true;
                $headers[] = 'Cookie: cinema_session=' . rawurlencode($login['cookie']);
            }
            $start = self::newMarker();
            $end = self::newMarker();
            $this->sendRequest('GET', '/__f1c-probe-' . $start);
            $this->waitForMarkedLine($start, 404);

            $response = $this->sendRequest('GET', $path . '?' . str_replace('{s}', $sentinel, $query), $headers);

            $this->sendRequest('GET', '/__f1c-probe-' . $end);
            $this->waitForMarkedLine($end, 404);
            $window = $this->logWindow($start, $end);
            $this->assertSame(
                1,
                substr_count($window, '"GET ' . $path . ' HTTP/1.1" ' . $response['status'] . ' '),
                "Không thấy đúng một dòng access log của {$path}:\n{$window}"
            );
            $this->assertSentinelAbsentFromLogs($sentinel);
        } finally {
            $this->tearDownHoldFixture('LogLeakTest ' . $path);
        }
    }

    /** Body webhook payOS có tên, số tài khoản người chuyển: không bao giờ vào log. */
    public function testPayosWebhookBodyNotLogged(): void
    {
        [$name, $account, $memo, $signature] = [self::sentinel(), self::sentinel(), self::sentinel(), self::sentinel()];
        $body = json_encode([
            'code' => '00', 'desc' => 'success', 'success' => true, 'signature' => $signature,
            'data' => ['orderCode' => 123, 'amount' => 1000, 'description' => $memo,
                'counterAccountName' => $name, 'counterAccountNumber' => $account],
        ], JSON_THROW_ON_ERROR);
        $start = self::newMarker();
        $end = self::newMarker();
        $this->sendRequest('GET', '/__f1c-probe-' . $start);
        $this->waitForMarkedLine($start, 404);

        $response = $this->sendRequest('POST', '/api/payments/payos/webhook', ['Content-Type: application/json'], $body);

        $this->sendRequest('GET', '/__f1c-probe-' . $end);
        $this->waitForMarkedLine($end, 404);
        $this->assertNoCookie($response);
        $this->assertSame(1, substr_count(
            $this->logWindow($start, $end),
            '"POST /api/payments/payos/webhook HTTP/1.1" ' . $response['status'] . ' '
        ));
        $this->assertSentinelAbsentFromLogs($name, $account, $memo, $signature);
    }

    /** IPN giả lập bị từ chối tới khi 429 (M8a D7): chữ ký, mã giao dịch và Retry-After không vào log. */
    public function testRateLimitedIpnDoesNotLogPayload(): void
    {
        $this->forgetApacheIpnBuckets();
        [$ref, $signature] = [self::sentinel(), self::sentinel()];
        $payload = http_build_query(['merchant_ref' => $ref, 'amount_vnd' => '1', 'result' => 'success', 'sig' => $signature]);
        // Apache của verify stack chậm (vài giây mỗi request) nên gửi đủ 30 lượt sẽ vượt cửa sổ 60 giây:
        // ghi sẵn bộ đếm ở đúng hạn mức theo định dạng của RateLimiter, rồi gửi một request.
        $limit = (int) (require dirname(__DIR__, 3) . '/config/cinema/app.php')['rate_limit']['ipn_rejected']['per_ip'];
        $key = 'laravel-cache-ipn_rejected:fake:ip:127.0.0.1';
        $resetAt = time() + 60;
        $insert = $this->authPdo()->prepare('INSERT INTO cache (`key`, value, expiration) VALUES (?, ?, ?)');
        $insert->execute([$key, serialize($limit), $resetAt]);
        $insert->execute([$key . ':timer', serialize($resetAt), $resetAt]);

        $response = $this->sendRequest(
            'POST',
            '/api/payments/fake/ipn?sig=' . $signature,
            ['Content-Type: application/x-www-form-urlencoded'],
            $payload
        );

        $this->assertSame(429, $response['status'], $response['body']);
        $this->assertNoCookie($response);
        $this->assertSentinelAbsentFromLogs($ref, $signature);
        $this->assertStringContainsString('"POST /api/payments/fake/ipn HTTP/1.1" 429 ', $this->newLogBytes(self::ACCESS_LOG));
    }

    #[DataProvider('paymentTargets')]
    public function testPaymentRoutesDoNotLogPaymentUrlSignatureRefOrSecret(string $method, string $path, int $status): void
    {
        [$ref, $signature, $secret, $urlToken] = [self::sentinel(), self::sentinel(), self::sentinel(), self::sentinel()];
        $beforeMarker = self::newMarker();
        $afterMarker = self::newMarker();
        $this->sendRequest('GET', '/__f1c-probe-' . $beforeMarker);
        $this->waitForMarkedLine($beforeMarker, 404);
        $payload = http_build_query([
            'merchant_ref' => $ref, 'sig' => $signature, 'secret' => $secret,
            'redirect_url' => 'https://payment.example/pay?token=' . $urlToken,
            'amount_vnd' => '75000', 'result' => 'success',
            'provider' => 'vnpay', 'vnp_SecureHash' => $signature, 'vnp_TxnRef' => $ref,
        ]);
        $response = $this->sendRequest($method, $path . '?' . $payload,
            ['Content-Type: application/x-www-form-urlencoded', 'Referer: https://payment.example/pay?sig=' . $signature],
            $method === 'POST' ? $payload : null);
        $this->assertSame($status, $response['status']);
        $this->assertNoCookie($response);
        $this->sendRequest('GET', '/__f1c-probe-' . $afterMarker);
        $this->waitForMarkedLine($afterMarker, 404);
        // Hai marker bao chính request route cố định; không cần đưa marker hay test seam vào production.
        $bytes = $this->newLogBytes(self::ACCESS_LOG);
        $begin = strpos($bytes, $beforeMarker);
        $end = strpos($bytes, $afterMarker);
        $this->assertNotFalse($begin);
        $this->assertNotFalse($end);
        $window = substr($bytes, $begin, $end - $begin);
        $this->assertSame(1, substr_count($window, '"' . $method . ' ' . $path . ' HTTP/1.1" ' . $status . ' '));
        $this->assertSentinelAbsentFromLogs($ref, $signature, $secret, $urlToken);
        $this->assertStringNotContainsString('payment.example', $this->newLogBytes(self::ERROR_LOG));
    }

    public static function paymentTargets(): array
    {
        return [
            'pay' => ['POST', '/api/bookings/pay', 401],
            'IPN' => ['POST', '/api/payments/fake/ipn', 400],
            'fake page' => ['GET', '/payments/fake/pay', 401],
            // Apache của stack verify không bật vnpay nên cả hai trả 404; điều kiểm ở đây là query không được log.
            'VNPay IPN' => ['GET', '/api/payments/vnpay/ipn', 404],
            'VNPay return' => ['GET', '/payments/return', 404],
            'payOS webhook' => ['POST', '/api/payments/payos/webhook', 404],
        ];
    }

    protected function setUp(): void
    {
        if (getenv('CINEMA_VERIFY_STACK') !== '1') {
            $this->markTestSkipped('Chỉ chạy trong verify stack (Apache có log capture).');
        }
        if (!is_file(self::ACCESS_LOG) || !is_file(self::ERROR_LOG)) {
            $this->fail('Log capture chưa bật (-DCINEMA_LOG_CAPTURE)');
        }
        clearstatcache();
        $this->offsets = [
            self::ACCESS_LOG => (int) filesize(self::ACCESS_LOG),
            self::ERROR_LOG => (int) filesize(self::ERROR_LOG),
        ];
    }

    public function testQueryStringSentinelsNotInAccessLog(): void
    {
        [$s1, $s2, $s3] = [self::sentinel(), self::sentinel(), self::sentinel()];
        $m = self::newMarker();

        $res = $this->sendRequest('GET', "/__f1c-probe-{$m}?token={$s1}&vnp_SecureHash={$s2}&signature={$s3}");

        $this->assertSame(404, $res['status']);
        $this->assertNoCookie($res);
        $line = $this->waitForMarkedLine($m, 404);
        $this->assertStringNotContainsString('?', $line);
        $this->assertSentinelAbsentFromLogs($s1, $s2, $s3);
        $this->assertNoFullClientIp();
    }

    public function testRefererSentinelNotInLogs(): void
    {
        $s4 = self::sentinel();
        $m = self::newMarker();

        $res = $this->sendRequest('GET', "/__f1c-probe-{$m}", ["Referer: https://ref.example/back?token={$s4}"]);

        $this->assertSame(404, $res['status']);
        $this->assertNoCookie($res);
        $this->waitForMarkedLine($m, 404);
        // Có dòng [boot] warning của chính request ⇒ phần "referer:" của error log cũng được kiểm.
        $this->waitForErrorLine('[boot] warning:');
        $this->assertSentinelAbsentFromLogs($s4);
        $this->assertStringNotContainsString('ref.example', $this->newLogBytes(self::ACCESS_LOG));
        $this->assertStringNotContainsString('ref.example', $this->newLogBytes(self::ERROR_LOG));
        $this->assertNoFullClientIp();
    }

    public function testJsonBodySentinelNotLoggedOn4xx(): void
    {
        [$s5, $s6] = [self::sentinel(), self::sentinel()];
        $m = self::newMarker();

        $res = $this->sendRequest(
            'POST',
            "/__f1c-probe-{$m}",
            ['Content-Type: application/json'],
            json_encode(['token' => $s5, 'signature' => $s6], JSON_THROW_ON_ERROR)
        );

        $this->assertSame(404, $res['status']);
        $this->assertNoCookie($res);
        $this->waitForMarkedLine($m, 404);
        $this->waitForErrorLine('[boot] warning:');
        $this->assertSentinelAbsentFromLogs($s5, $s6);
        $this->assertNoFullClientIp();
    }

    public function testGuestViewTokenNotLoggedViaApache(): void
    {
        $this->setUpHoldFixture();

        try {
            $this->lockAndSnapshot();
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $start = self::newMarker();
            $end = self::newMarker();
            $this->sendRequest('GET', '/__f1c-probe-' . $start);
            $this->waitForMarkedLine($start, 404);

            $page = $this->sendRequest('GET', '/bookings/view?token=' . $token);
            $hasCookie = preg_match('/^Set-Cookie:\s*cinema_session=([^;\r\n]+)/mi', $page['headers'], $cookie);
            if ($hasCookie === 1) {
                $this->trackSessionBySecret(rawurldecode($cookie[1]));
            }
            $this->assertSame(200, $page['status']);
            $this->assertSame(1, $hasCookie);
            $this->assertSame(1, preg_match('/data-csrf-token="([^"]+)"/', $page['body'], $csrf));

            $response = $this->sendRequest('POST', '/api/bookings/view', [
                'Content-Type: application/x-www-form-urlencoded',
                'Cookie: cinema_session=' . $cookie[1],
                'X-CSRF-Token: ' . html_entity_decode($csrf[1], ENT_QUOTES, 'UTF-8'),
                'Referer: http://localhost/bookings/view#token=' . $token,
            ], http_build_query(['token' => $token]));
            $this->assertSame(404, $response['status']);
            $this->assertSame('{"ok":false,"error":"booking_not_found"}', $response['body']);

            $this->sendRequest('GET', '/__f1c-probe-' . $end);
            $this->waitForMarkedLine($end, 404);
            $access = $this->newLogBytes(self::ACCESS_LOG);
            $from = strpos($access, $start);
            $to = strpos($access, $end);
            $this->assertNotFalse($from);
            $this->assertNotFalse($to);
            $this->assertGreaterThan($from, $to);
            $window = substr($access, $from, $to - $from);
            $this->assertSame(1, substr_count($window, '"GET /bookings/view HTTP/1.1" 200 '));
            $this->assertSame(1, substr_count($window, '"POST /api/bookings/view HTTP/1.1" 404 '));
            $this->assertSentinelAbsentFromLogs($token, html_entity_decode($csrf[1], ENT_QUOTES, 'UTF-8'));
        } finally {
            $this->tearDownHoldFixture('LogLeakTest guest view');
        }
    }

    public function testStaffCheckinTokenNotLoggedViaApache(): void
    {
        $this->setUpHoldFixture();

        try {
            $this->lockAndSnapshot();
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $start = self::newMarker();
            $end = self::newMarker();
            $this->sendRequest('GET', '/__f1c-probe-' . $start);
            $this->waitForMarkedLine($start, 404);

            $api = $this->sendRequest(
                'POST',
                '/api/staff/checkins',
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                http_build_query(['token' => $token])
            );
            $this->trackCheckinSessionCookie($api['headers']);
            $page = $this->sendRequest('GET', '/staff/checkin?token=' . $token);
            $this->trackCheckinSessionCookie($page['headers']);
            $this->assertSame(401, $api['status']);
            $this->assertSame(302, $page['status']);
            $this->assertNoCookie($api);
            $this->assertNoCookie($page);

            $this->sendRequest('GET', '/__f1c-probe-' . $end);
            $this->waitForMarkedLine($end, 404);
            $access = $this->newLogBytes(self::ACCESS_LOG);
            $from = strpos($access, $start);
            $to = strpos($access, $end);
            $this->assertNotFalse($from);
            $this->assertNotFalse($to);
            $this->assertGreaterThan($from, $to);
            $window = substr($access, $from, $to - $from);
            $this->assertSame(1, substr_count($window, '"POST /api/staff/checkins HTTP/1.1" 401 '));
            $this->assertSame(1, substr_count($window, '"GET /staff/checkin HTTP/1.1" 302 '));
            $this->assertSentinelAbsentFromLogs($token);
        } finally {
            $this->tearDownHoldFixture('LogLeakTest staff check-in');
        }
    }

    private function trackCheckinSessionCookie(string $headers): void
    {
        // Hàng `sessions` và visitor (nếu có) đã được sendRequest() ghi nhận để dọn; ở đây chỉ còn
        // giữ việc ghi nhận visitor cho baseline của HoldFixtureTrait.
        if (preg_match('/^Set-Cookie:\s*cinema_session=([^;\r\n]+)/mi', $headers, $cookie) === 1
            && $this->visitorIdFromCookie(rawurldecode($cookie[1])) !== null
        ) {
            $this->trackSessionBySecret(rawurldecode($cookie[1]));
        }
    }

    public function testUserAgentSentinelNotLoggedAndLineFormatIsExact(): void
    {
        $s7 = self::sentinel();
        $m = self::newMarker();

        $res = $this->sendRequest('GET', "/__f1c-probe-{$m}", ["User-Agent: f1c-ua-{$s7}"]);

        $this->assertSame(404, $res['status']);
        $this->assertNoCookie($res);
        $line = $this->waitForMarkedLine($m, 404);
        $this->assertMatchesRegularExpression(
            '#^127\.0\.0\.0 \[[^\]]+\] "GET /__f1c-probe-' . $m . ' HTTP/1\.1" 404 (\d+|-)$#',
            rtrim($line)
        );
        $this->assertSentinelAbsentFromLogs($s7);
        $this->assertNoFullClientIp();
    }

    /**
     * Request mà chính Apache từ chối (4xx trước PHP). Positive control BẮT BUỘC: một dòng
     * access log chứa cả marker và status; mất marker ⇒ fail (unverifiable), không đường thay thế.
     * Ca Apache ghi error log (AH10244): bắt buộc chờ đúng dòng error chứa marker, dòng đó phải
     * đã redact (?[redacted], D9) — không dựa vào việc đọc log trước khi piped logger kịp ghi.
     */
    #[DataProvider('apacheRejectedTargets')]
    public function testApacheRejectedRequestDoesNotLeakSentinel(string $requestLineTemplate, bool $expectErrorLine): void
    {
        $s = self::sentinel();
        $m = self::newMarker();
        $raw = sprintf($requestLineTemplate, $m, $s)
            . "\r\nHost: localhost\r\nUser-Agent: f1c-ua-{$s}\r\nConnection: close\r\n\r\n";

        $response = $this->sendRawRequest($raw);

        $this->assertSame(1, preg_match('#^HTTP/1\.[01] (4\d\d) #', $response, $st), "Apache không trả 4xx:\n{$response}");
        $this->waitForMarkedLine($m, (int) $st[1]);
        if ($expectErrorLine) {
            $errorLine = $this->waitForErrorLine($m);
            $this->assertStringContainsString('?[redacted]', $errorLine);
            $this->assertStringNotContainsString($s, $errorLine);
        }
        $this->assertSentinelAbsentFromLogs($s);
        $this->assertStringNotContainsString('127.0.0.1', $this->newLogBytes(self::ERROR_LOG));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function apacheRejectedTargets(): array
    {
        // %1$s = marker, %2$s = sentinel; cột 2 = Apache ghi dòng error log (AH10244) cho request này.
        return [
            'bad percent escape' => ['GET /__f1c-probe-%1$s%%zz?token=%2$s HTTP/1.1', true],
            'path above root' => ['GET /../../__f1c-probe-%1$s?token=%2$s HTTP/1.1', true],
            'encoded NUL' => ['GET /__f1c-probe-%1$s%%00?token=%2$s HTTP/1.1', false],
            'control char' => ["GET /__f1c-probe-%1\$s?token=%2\$s\x01 HTTP/1.1", false],
        ];
    }

    private function sendRawRequest(string $raw): string
    {
        $socket = fsockopen('127.0.0.1', 80, $errno, $errstr, 5);
        $this->assertIsResource($socket, "fsockopen lỗi: {$errno} {$errstr}");
        try {
            stream_set_timeout($socket, 5);
            fwrite($socket, $raw);
            $response = '';
            while (!feof($socket)) {
                $chunk = fread($socket, 8192);
                if ($chunk === false || stream_get_meta_data($socket)['timed_out']) {
                    break;
                }
                $response .= $chunk;
            }
            return $response;
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, headers: string, body: string}
     */
    private function sendRequest(string $method, string $pathAndQuery, array $headers = [], ?string $body = null): array
    {
        $ch = curl_init('http://127.0.0.1' . $pathAndQuery);
        $this->assertNotFalse($ch);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            // Full suite trên Docker Desktop có lúc mất ~10 s cho một request; curl bỏ cuộc sớm thì mất
            // cookie, hàng `sessions` Apache đã ghi không được dọn.
            CURLOPT_TIMEOUT => 30,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $this->assertIsString($response, 'curl lỗi: ' . curl_error($ch));
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        $headers = substr($response, 0, $headerSize);
        $this->trackApacheSessions($headers);

        return [
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'headers' => $headers,
            'body' => substr($response, $headerSize),
        ];
    }

    /**
     * Mọi request nhóm web qua Apache ghi một hàng `sessions` (Q-P4-5): ghi nhận để dọn theo id
     * kể cả khi ca đỏ; visitor (nếu có) giao cho cleanup theo id của AuthFixtureTrait.
     */
    private function trackApacheSessions(string $headers): void
    {
        if (preg_match_all('/^Set-Cookie:\s*cinema_session=([^;\r\n]+)/mi', $headers, $matches) < 1) {
            return;
        }
        foreach ($matches[1] as $raw) {
            $cookie = rawurldecode($raw);
            $sessionId = $this->sessionIdFromCookie($cookie);
            $this->assertNotNull($sessionId, 'Không giải mã được cookie của Apache: APP_KEY test và verify phải trùng.');
            // Cookie, ID phiên và token CSRF của phiên cũng là bí mật không được vào log.
            $secrets = [$raw, $cookie, $sessionId, $this->csrfTokenFromCookie($cookie)];
            foreach (array_filter($secrets, static fn (?string $s): bool => $s !== null && $s !== '') as $secret) {
                $this->sessionSecrets[$secret] = true;
            }
            $visitorId = $this->visitorIdFromCookie($cookie);
            if ($visitorId !== null) {
                $this->trackSessionId($visitorId);
            }
        }
        $this->rememberSessionsFromHeaders($headers);
    }

    protected function tearDown(): void
    {
        // Ca có fixture hold đã dọn trong tearDownHoldFixture(); ca còn lại chỉ có thể có visitor lỡ tạo.
        if (!$this->lockHeld) {
            $this->cleanupTracked();
        }
        // IPN bị từ chối qua Apache (mọi ca gửi tới route IPN) ghi bucket rate limit theo IP.
        $this->forgetApacheIpnBuckets();
    }

    private function forgetApacheIpnBuckets(): void
    {
        $keys = [];
        foreach (self::APACHE_IPN_BUCKETS as $provider) {
            $key = 'laravel-cache-ipn_rejected:' . $provider . ':ip:127.0.0.1';
            array_push($keys, $key, $key . ':timer');
        }
        $this->authPdo()->prepare('DELETE FROM cache WHERE `key` IN (' . implode(',', array_fill(0, count($keys), '?')) . ')')
            ->execute($keys);
    }

    /** Phần access log giữa hai marker (không gồm marker cuối). */
    private function logWindow(string $start, string $end): string
    {
        $access = $this->newLogBytes(self::ACCESS_LOG);
        $from = strpos($access, $start);
        $to = strpos($access, $end);
        $this->assertNotFalse($from);
        $this->assertNotFalse($to);
        $this->assertGreaterThan($from, $to);

        return substr($access, $from, $to - $from);
    }

    private function waitForMarkedLine(string $marker, int $status, int $timeoutMs = 2000): string
    {
        $deadline = hrtime(true) + $timeoutMs * 1_000_000;
        do {
            $bytes = $this->newLogBytes(self::ACCESS_LOG);
            foreach (preg_split('/\R/', $bytes) ?: [] as $line) {
                if (str_contains($line, $marker) && str_contains($line, "\" {$status} ")) {
                    $this->assertMatchesRegularExpression('/^(127\.0\.0\.0|-) \[/', $line, 'IP phải đã cắt hoặc "-"');
                    return $line;
                }
            }
            usleep(50_000);
        } while (hrtime(true) < $deadline);

        $this->fail("Không thấy dòng access log chứa marker {$marker} + status {$status}. Log mới:\n{$bytes}");
    }

    private function waitForErrorLine(string $needle, int $timeoutMs = 2000): string
    {
        $deadline = hrtime(true) + $timeoutMs * 1_000_000;
        do {
            $bytes = $this->newLogBytes(self::ERROR_LOG);
            foreach (preg_split('/\R/', $bytes) ?: [] as $line) {
                if (str_contains($line, $needle)) {
                    return $line;
                }
            }
            usleep(50_000);
        } while (hrtime(true) < $deadline);

        $this->fail("Không thấy dòng error log chứa {$needle}. Log mới:\n{$bytes}");
    }

    /**
     * Barrier cho error log (D9 piped sed ghi bất đồng bộ): gửi một request mà chính Apache
     * từ chối với AH10244 (luôn sinh đúng một dòng error log), mang marker riêng. Dòng của
     * request mục tiêu đã được ghi vào pipe trước khi Apache ghi access log của nó, và pipe là
     * FIFO ⇒ khi dòng barrier (đúng marker + "?[redacted]") đã xuất hiện trong file thì mọi
     * dòng error log của request mục tiêu cũng đã được sed xử lý xong. Chờ có hạn, không sleep cố định.
     */
    private function errorLogBarrier(): void
    {
        $barrier = 'b' . bin2hex(random_bytes(8));
        $response = $this->sendRawRequest(
            "GET /__f1c-barrier-{$barrier}%zz?barrier=1 HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n"
        );
        $this->assertSame(1, preg_match('#^HTTP/1\.[01] 400 #', $response), "barrier không nhận 400:\n{$response}");

        $line = $this->waitForErrorLine("/__f1c-barrier-{$barrier}");
        $this->assertStringContainsString('?[redacted]', $line, 'dòng barrier phải đã qua redactor');
        $this->assertStringNotContainsString('barrier=1', $line);
    }

    /**
     * Luôn chạy errorLogBarrier() trước để không đọc error log khi piped logger chưa ghi xong.
     * Kèm mọi cookie `cinema_session` (và ID phiên, token CSRF) mà ca đã nhận qua sendRequest().
     */
    private function assertSentinelAbsentFromLogs(string ...$sentinels): void
    {
        $sentinels = [...$sentinels, ...array_map('strval', array_keys($this->sessionSecrets))];
        $this->errorLogBarrier();
        foreach ([self::ACCESS_LOG, self::ERROR_LOG] as $file) {
            $bytes = $this->newLogBytes($file);
            foreach ($sentinels as $sentinel) {
                $this->assertStringNotContainsString($sentinel, $bytes, "sentinel lộ trong {$file}");
            }
        }
    }

    private function assertNoFullClientIp(): void
    {
        foreach ([self::ACCESS_LOG, self::ERROR_LOG] as $file) {
            $this->assertStringNotContainsString('127.0.0.1', $this->newLogBytes($file), "IP đầy đủ trong {$file}");
        }
    }

    /**
     * @param array{status: int, headers: string} $res
     */
    private function assertNoCookie(array $res): void
    {
        // P4 (Q-P4-5): nhóm web luôn phát cookie phiên Laravel; điều phải giữ là không tạo visitor
        // và không có cookie nào khác.
        $this->assertSame(
            0,
            preg_match('/^Set-Cookie:(?!\s*cinema_session=)/mi', $res['headers']),
            'Không được phát cookie nào ngoài cookie phiên.'
        );
        if (preg_match('/^Set-Cookie:\s*cinema_session=([^;\r\n]+)/mi', $res['headers'], $cookie) === 1) {
            $value = rawurldecode($cookie[1]);
            // Không thấy hàng sessions thì payload rỗng và assertNull bên dưới luôn qua.
            $this->assertNotNull($this->csrfTokenFromCookie($value), 'Cookie phải trỏ tới hàng sessions có _token.');
            $this->assertNull($this->visitorIdFromCookie($value), 'Request không được tạo visitor.');
        }
    }

    private function newLogBytes(string $file): string
    {
        clearstatcache();
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            $this->fail("Không mở được log {$file}");
        }
        try {
            fseek($handle, $this->offsets[$file]);
            return (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
    }

    private static function sentinel(): string
    {
        return 'f1c' . bin2hex(random_bytes(12));
    }

    private static function newMarker(): string
    {
        return 'm' . bin2hex(random_bytes(8));
    }
}
