<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use App\Services\HoldService;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\DispatchesHttp;
use PHPUnit\Framework\TestCase;

/**
 * API giữ ghế qua route thật (Task 6): session server, CSRF, rate limit,
 * bảng mã lỗi, và ca A01/A03 của integration plan.
 *
 * @group integration
 */
final class HoldApiTest extends TestCase
{
    use HoldFixtureTrait;
    use DispatchesHttp;

    private const JSON = 'application/json; charset=utf-8';
    private const RFC3339 = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/';

    /** @var array<string,mixed> */
    private array $appConfig;
    private HoldService $service;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->appConfig = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $this->service = new HoldService(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('HoldApiTest');
    }

    // ==============================================================
    // current + guest session
    // ==============================================================

    public function testCurrentWithoutSessionDoesNotCreateOne(): void
    {
        $fx = $this->makeFixture();
        $before = $this->countSessions();

        $response = $this->dispatch(Request::forTest('GET', '/api/holds/current', query: ['showtime_id' => (string) $fx['showtimeId']]));

        $body = $this->json($response, 200);
        $this->assertTrue($body['ok']);
        $this->assertNull($body['csrf_token']);
        $this->assertSame('X-CSRF-Token', $body['csrf_header']);
        $this->assertNull($body['hold']);
        $this->assertMatchesRegularExpression(self::RFC3339, $body['server_now']);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        $this->assertSame($before, $this->countSessions());
    }

    public function testCurrentStartCreatesGuestAndToken(): void
    {
        $fx = $this->makeFixture();

        [$secret, $token] = $this->startGuest($fx['showtimeId']);

        $this->assertNotSame('', $secret);
        // Token CSRF là session()->token() của Laravel (Q-P4-3).
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{40}\z/', $token);
        // Gọi lại với cookie: cùng session, không tạo thêm.
        $before = $this->countSessions();
        $again = $this->json($this->dispatch($this->get('/api/holds/current', ['showtime_id' => (string) $fx['showtimeId']], $secret)), 200);
        $this->assertSame($token, $again['csrf_token']);
        $this->assertSame('X-CSRF-Token', $again['csrf_header']);
        $this->assertSame($before, $this->countSessions());
    }

    public function testCurrentRejectsBadShowtimeId(): void
    {
        foreach (['', '0', 'abc', '01', '9223372036854775808'] as $raw) {
            $this->assertError($this->dispatch(Request::forTest('GET', '/api/holds/current', query: ['showtime_id' => $raw])), 422, 'invalid_request');
        }
        $this->assertError($this->dispatch(Request::forTest('GET', '/api/holds/current', query: ['showtime_id' => '1', 'start' => 'yes'])), 422, 'invalid_request');
    }

    // ==============================================================
    // Guard: session + CSRF (A03)
    // ==============================================================

    public function testCreateWithoutSessionIsUnauthorized(): void
    {
        $fx = $this->makeFixture();

        $response = $this->dispatch(Request::forTest('POST', '/api/holds', post: ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][0]]]));

        $this->assertError($response, 401, 'no_session');
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    public function testCreateWithoutCsrfIsForbidden(): void
    {
        $fx = $this->makeFixture();
        [$secret] = $this->startGuest($fx['showtimeId']);

        foreach ([null, str_repeat('0', 32)] as $token) {
            $response = $this->dispatch($this->post('/api/holds', ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][0]]], $secret, $token));
            $this->assertError($response, 403, 'invalid_csrf');
        }
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    // ==============================================================
    // Vòng đời hold qua HTTP
    // ==============================================================

    public function testCreateReplaceReleaseRoundTrip(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);

        $created = $this->json($this->dispatch($this->post('/api/holds', [
            'showtime_id' => (string) $fx['showtimeId'],
            'seat_ids' => [(string) $fx['seats'][1], (string) $fx['seats'][0]],
        ], $secret, $token)), 201);
        $this->assertSame('created', $created['outcome']);
        $hold = $created['hold'];
        $this->assertSame(['code', 'showtime_id', 'seat_ids', 'status', 'expires_at', 'hard_expires_at'], array_keys($hold));
        $this->assertSame([$fx['seats'][0], $fx['seats'][1]], $hold['seat_ids']);
        $this->assertSame($fx['showtimeId'], $hold['showtime_id']);
        $this->assertSame('active', $hold['status']);
        $this->assertMatchesRegularExpression(self::RFC3339, $hold['expires_at']);
        $this->assertMatchesRegularExpression(self::RFC3339, $created['server_now']);
        $this->assertNoInternalIds($created);

        $existing = $this->json($this->dispatch($this->post('/api/holds', [
            'showtime_id' => (string) $fx['showtimeId'],
            'seat_ids' => [(string) $fx['seats'][0], (string) $fx['seats'][1]],
        ], $secret, $token)), 200);
        $this->assertSame('existing', $existing['outcome']);
        $this->assertSame($hold['expires_at'], $existing['hold']['expires_at']);

        $current = $this->json($this->dispatch($this->get('/api/holds/current', ['showtime_id' => (string) $fx['showtimeId']], $secret)), 200);
        $this->assertSame($hold['code'], $current['hold']['code']);

        $replaced = $this->json($this->dispatch($this->post('/api/holds/replace', [
            'code' => $hold['code'],
            'seat_ids' => [(string) $fx['seats'][2]],
        ], $secret, $token)), 200);
        $this->assertSame('replaced', $replaced['outcome']);
        $this->assertSame([$fx['seats'][2]], $replaced['hold']['seat_ids']);
        $this->assertSame($hold['expires_at'], $replaced['hold']['expires_at']);

        $released = $this->json($this->dispatch($this->post('/api/holds/release', ['code' => $hold['code']], $secret, $token)), 200);
        $this->assertSame(['ok' => true, 'status' => 'released', 'code' => $hold['code']], $released);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][2])['status']);
    }

    public function testErrorMapping(): void
    {
        $fx = $this->makeFixture();
        $draft = $this->makeFixture('draft');
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $this->pdo->prepare("UPDATE showtime_seats SET status = 'blocked' WHERE showtime_id = ? AND seat_id = ?")
            ->execute([$fx['showtimeId'], $fx['seats'][9]]);
        $create = fn (int $showtimeId, array $seats): Response => $this->dispatch($this->post('/api/holds', [
            'showtime_id' => (string) $showtimeId,
            'seat_ids' => array_map('strval', $seats),
        ], $secret, $token));

        $this->assertError($create($fx['showtimeId'], array_slice($fx['seats'], 0, 9)), 422, 'invalid_seats');
        $this->assertError($create($fx['showtimeId'], [$fx['seats'][0], $fx['seats'][0]]), 422, 'invalid_seats');
        $this->assertError($create($draft['showtimeId'], [$draft['seats'][0]]), 409, 'showtime_not_on_sale');
        $busy = $this->assertError($create($fx['showtimeId'], [$fx['seats'][8], $fx['seats'][9]]), 409, 'seats_unavailable');
        $this->assertSame([$fx['seats'][9]], $busy['seat_ids']);

        foreach ([
            ['showtime_id' => 'abc', 'seat_ids' => ['1']],
            ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => '1'],
            ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => ['1.5']],
            ['showtime_id' => (string) $fx['showtimeId']],
        ] as $post) {
            $this->assertError($this->dispatch($this->post('/api/holds', $post, $secret, $token)), 422, 'invalid_request');
        }

        $hold = $this->json($create($fx['showtimeId'], [$fx['seats'][0]]), 201)['hold'];
        $exists = $this->assertError($create($fx['showtimeId'], [$fx['seats'][1]]), 409, 'active_hold_exists');
        $this->assertSame($hold['code'], $exists['code']);
        $this->assertSame([$fx['seats'][0]], $exists['seat_ids']);

        $this->assertError($this->dispatch($this->post('/api/holds/replace', ['code' => str_repeat('0', 48), 'seat_ids' => ['1']], $secret, $token)), 404, 'hold_not_found');
        $this->assertError($this->dispatch($this->post('/api/holds/release', ['code' => ['x']], $secret, $token)), 422, 'invalid_request');

        $this->forceExpired($hold['code']);
        $this->assertError($this->dispatch($this->post('/api/holds/replace', ['code' => $hold['code'], 'seat_ids' => [(string) $fx['seats'][1]]], $secret, $token)), 410, 'hold_expired');
    }

    /** H08 qua HTTP: session khác dùng mã hold ⇒ 404, không đổi ghế. */
    public function testOtherSessionCannotTouchHold(): void
    {
        $fx = $this->makeFixture();
        [$ownerSecret, $ownerToken] = $this->startGuest($fx['showtimeId']);
        [$otherSecret, $otherToken] = $this->startGuest($fx['showtimeId']);
        $hold = $this->json($this->dispatch($this->post('/api/holds', ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][0]]], $ownerSecret, $ownerToken)), 201)['hold'];

        $this->assertError($this->dispatch($this->post('/api/holds/release', ['code' => $hold['code']], $otherSecret, $otherToken)), 404, 'hold_not_found');
        // Token của session này không dùng được với cookie của session kia.
        $this->assertError($this->dispatch($this->post('/api/holds/release', ['code' => $hold['code']], $otherSecret, $ownerToken)), 403, 'invalid_csrf');
        $this->assertSame('held', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
    }

    /** A01: guest giữ ghế rồi đăng nhập ⇒ hold vẫn thuộc khách; cookie cũ vô hiệu. */
    public function testHoldSurvivesLoginRotation(): void
    {
        $fx = $this->makeFixture();
        $email = 'holdtest-' . bin2hex(random_bytes(8)) . '@example.com';
        $this->trackUserId($this->seedUserFixture($email, 'Passw0rd!hold'));
        [$guestSecret, $token] = $this->startGuest($fx['showtimeId']);
        $hold = $this->json($this->dispatch($this->post('/api/holds', ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][3]]], $guestSecret, $token)), 201)['hold'];

        $login = $this->dispatch(Request::forTest('POST', '/login', post: [
            'email' => $email,
            'password' => 'Passw0rd!hold',
            '_token' => $token,
        ], cookies: ['cinema_session' => $guestSecret]));
        $this->assertSame(302, $login->getStatus(), $login->getBody());
        $userSecret = $this->cookieSecret($login);
        $this->assertNotNull($userSecret);
        $this->assertNotSame($guestSecret, $userSecret);

        $asUser = $this->json($this->dispatch($this->get('/api/holds/current', ['showtime_id' => (string) $fx['showtimeId']], $userSecret)), 200);
        $this->assertSame($hold['code'], $asUser['hold']['code'] ?? null, 'Hold vẫn thuộc session sau khi đăng nhập.');

        $asOldCookie = $this->json($this->dispatch($this->get('/api/holds/current', ['showtime_id' => (string) $fx['showtimeId']], $guestSecret)), 200);
        $this->assertNull($asOldCookie['csrf_token']);
        $this->assertNull($asOldCookie['hold']);
    }

    public function testCreateIsRateLimitedPerSession(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $post = ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][0]]];
        $limit = (int) $this->appConfig['rate_limit']['hold']['per_session'];

        for ($i = 1; $i <= $limit; $i++) {
            $status = $this->dispatch($this->post('/api/holds', $post, $secret, $token))->getStatus();
            $this->assertContains($status, [200, 201], "Request {$i} trong hạn mức.");
        }
        $blocked = $this->dispatch($this->post('/api/holds', $post, $secret, $token));

        $this->assertSame(429, $blocked->getStatus());
        $this->assertSame(self::JSON, $blocked->getHeaders()['Content-Type'] ?? null);
        $this->assertSame('too_many_requests', json_decode($blocked->getBody(), true)['error'] ?? null);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));

        // Request hợp lệ (ghế trống, key mới) vẫn bị chặn trước khi ghi hold, ghế hay key.
        $other = $this->makeFixture();
        $valid = $this->dispatch(Request::forTest(
            'POST',
            '/api/holds',
            post: ['showtime_id' => (string) $other['showtimeId'], 'seat_ids' => [(string) $other['seats'][0]]],
            server: ['HTTP_X_CSRF_TOKEN' => $token, 'HTTP_IDEMPOTENCY_KEY' => 'limit-' . bin2hex(random_bytes(8))],
            cookies: ['cinema_session' => $secret]
        ));

        $this->assertSame(429, $valid->getStatus());
        $this->assertSame(0, $this->holdCount($other['showtimeId']));
        $this->assertSame(count($other['seats']), $this->availableCount($other['showtimeId']));
        $keys = $this->pdo->prepare('SELECT COUNT(*) FROM idempotency_keys WHERE actor_scope_hash = ?');
        $keys->execute([hash('sha256', 'session:' . $this->visitorIdFromCookie($secret), true)]);
        $this->assertSame(0, (int) $keys->fetchColumn());
    }

    // ==============================================================
    // Helpers
    // ==============================================================

    /** Lỗi truy vấn mang mã hold trong binding: 503 và log không chứa mã. */
    public function testQueryFailureDoesNotLogHoldCode(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $code = $this->json($this->dispatch($this->post('/api/holds', [
            'showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][0]],
        ], $secret, $token)), 201)['hold']['code'];
        $fault = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $fault->query('SELECT DATABASE()')->fetchColumn());
        $lookup = '/from `seat_holds` where `public_code`/';
        $fault->failExecute($lookup, 1, 1205);
        $log = (string) tempnam(sys_get_temp_dir(), 'hold-log-');
        $previous = ini_set('error_log', $log);
        try {
            $response = $this->dispatchLegacy($this->post('/api/holds/release', ['code' => $code], $secret, $token), $fault);
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertError($response, 503, 'service_unavailable');
        $this->assertSame(1, $fault->executeCount($lookup), 'Lỗi phải được tiêm đúng một lần.');
        $this->assertContains($code, $fault->injectedBindings());
        $this->assertStringContainsString('[holds.', $logged);
        $this->assertStringNotContainsString($code, $logged);
        $this->assertFalse($fault->inTransaction());
        $this->assertSame('active', $this->holdByCode($code)['status']);
    }

    /** @return array{0:string,1:string} secret cookie và CSRF token của guest mới */
    private function startGuest(int $showtimeId): array
    {
        $response = $this->dispatch(Request::forTest('GET', '/api/holds/current', query: ['showtime_id' => (string) $showtimeId, 'start' => '1']));
        $body = $this->json($response, 200);
        $secret = $this->cookieSecret($response);
        $this->assertNotNull($secret, 'start=1 phải phát cookie session.');
        $this->trackSessionBySecret($secret);
        $this->assertIsString($body['csrf_token']);
        return [$secret, $body['csrf_token']];
    }

    /** @param array<string,mixed> $query */
    private function get(string $path, array $query, string $secret): Request
    {
        return Request::forTest('GET', $path, query: $query, cookies: ['cinema_session' => $secret]);
    }

    /** @param array<string,mixed> $post */
    private function post(string $path, array $post, string $secret, ?string $token): Request
    {
        $server = $token === null ? [] : ['HTTP_X_CSRF_TOKEN' => $token];
        return Request::forTest('POST', $path, post: $post, server: $server, cookies: ['cinema_session' => $secret]);
    }

    private function dispatch(Request $request): Response
    {
        $response = $this->dispatchLegacy($request, $this->pdo);

        // Giữ assertion cũ: Router cũ trả chuỗi (404/405 công khai) nghĩa là route không khớp.
        $this->assertFalse($this->legacyLastResultWasString, 'Router cũ trả chuỗi thay vì Response.');

        return $response;
    }

    /** @return array<string,mixed> */
    private function json(Response $response, int $status): array
    {
        $this->assertSame($status, $response->getStatus(), $response->getBody());
        $this->assertSame(self::JSON, $response->getHeaders()['Content-Type'] ?? null);
        $decoded = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    /** @return array<string,mixed> */
    private function assertError(Response $response, int $status, string $error): array
    {
        $body = $this->json($response, $status);
        $this->assertFalse($body['ok']);
        $this->assertSame($error, $body['error']);
        return $body;
    }

    /** @param array<string,mixed> $payload */
    private function assertNoInternalIds(array $payload): void
    {
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach (['hold_id', 'session_id', 'public_code', 'user_id'] as $key) {
            $this->assertStringNotContainsString('"' . $key . '"', $encoded);
        }
    }

    private function cookieSecret(Response $response): ?string
    {
        $header = (string) ($response->getHeaders()['Set-Cookie'] ?? '');
        foreach (explode(';', $header) as $part) {
            if (str_starts_with(trim($part), 'cinema_session=')) {
                $value = trim(substr(trim($part), strlen('cinema_session=')));
                return $value === '' ? null : $value;
            }
        }
        return null;
    }
}
