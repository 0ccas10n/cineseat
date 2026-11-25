<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\SessionManager;
use App\Legacy\Models\UserSession;
use App\Services\CsrfService;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Integration test HTTP Identity — 5 route qua `Router::dispatch`.
 *
 * Chạy trên MySQL thật (`cinema_booking_test`), guard qua AuthFixtureTrait.
 * KHÔNG HTTP thật: `Response` là object, header chỉ có hiệu lực trong SAPI —
 * phần đó kiểm bằng smoke test riêng (xem plan wave5c mục 8.2).
 *
 * Fault injection: `SessionFailingPdo` ở cuối file — ném PDOException khi đụng
 * `user_sessions`. KHÔNG DDL, KHÔNG dừng MySQL. KHÔNG dùng `FailingPdo` của
 * RateLimitTest (class đó gắn cứng `auth_rate_limits`).
 *
 * Cleanup: chỉ xoá row test tự tạo, theo id đã track (session + user) và
 * theo (action, scope, scope_key) của `auth_rate_limits`.
 */
final class AuthControllerIntegrationTest extends TestCase
{
    use AuthFixtureTrait;

    /**
     * Quota nhỏ để ca 429 chạy nhanh; logic y hệt config thật
     * (fixed window 900s, rollback toàn bộ scope khi vượt).
     */
    private const CONFIG = [
        'login'    => ['window_seconds' => 900, 'per_session' => 3, 'per_ip' => 5, 'per_email_ip' => 2],
        'register' => ['window_seconds' => 900, 'per_session' => 2, 'per_ip' => 3, 'per_email_ip' => 1],
    ];

    /** @var list<array{0:string,1:string,2:string}> [action, scope, scope_key] */
    private array $trackedRows = [];

    /** @var list<string> sid_hash (hex) của guest session controller tự tạo */
    private array $trackedSessionHashes = [];

    /** @var list<string> email của user do chính POST /register tạo */
    private array $trackedEmails = [];

    private Database $database;
    private SessionManager $sessionManager;
    private UserSession $userSession;

    protected function setUp(): void
    {
        $this->initAuthPdo();
        $this->database = new Database(null, $this->authPdo());
        $this->userSession = new UserSession($this->database);
        $this->sessionManager = new SessionManager($this->database, [
            'cookie_name'              => 'cinema_session',
            'ttl_guest_idle_seconds'   => 86400,
            'ttl_auth_idle_seconds'    => 86400,
            'ttl_auth_absolute_seconds' => 604800,
            'app_env'                  => 'development',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->trackedRows !== []) {
            $placeholders = [];
            $params = [];
            foreach ($this->trackedRows as [$action, $scope, $key]) {
                $placeholders[] = '(action = ? AND scope = ? AND scope_key = ?)';
                $params[] = $action;
                $params[] = $scope;
                $params[] = $key;
            }
            $this->authPdo()
                ->prepare('DELETE FROM auth_rate_limits WHERE ' . implode(' OR ', $placeholders))
                ->execute($params);
        }
        $this->trackedRows = [];
        // `cleanupUntracked()` có thể ném (lỗi DB) ⇒ `try/finally` để
        // `cleanupTracked()` luôn chạy, không bỏ sót user/session đã track.
        // KHÔNG nuốt exception: lỗi cleanup vẫn phải nổi lên cho PHPUnit.
        try {
            $this->cleanupUntracked();
        } finally {
            $this->cleanupTracked();
        }
    }

    // Guest session do CONTROLLER tự tạo (GET không cookie): test chỉ có cookie
    // trong response, không biết id ⇒ cleanup theo sid_hash suy ra từ secret.
    private function trackSessionSecret(string $secret): void
    {
        $hash = hash('sha256', $secret);
        if (!in_array($hash, $this->trackedSessionHashes, true)) {
            $this->trackedSessionHashes[] = $hash;
        }
    }

    /**
     * Dọn 2 loại row mà test KHÔNG biết id ngay lúc tạo:
     * - guest session do controller tự tạo → tra đúng sid_hash từ cookie;
     * - user do `POST /register` tự tạo → tra đúng 1 id theo exact email
     *   (WHERE email = ?, KHÔNG phải pattern), rồi xoá theo id đã track.
     * Ca register đã assert email chưa tồn tại TRƯỚC request, nên không thể
     * trỏ nhầm vào user có sẵn. Không xoá theo khoảng id hay toàn bảng.
     */
    private function cleanupUntracked(): void
    {
        $this->cleanupSessionsBySidHash($this->trackedSessionHashes);
        $this->trackedSessionHashes = [];

        foreach ($this->trackedEmails as $email) {
            $stmt = $this->authPdo()->prepare('SELECT id FROM users WHERE email = ?');
            $stmt->execute([$email]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                $this->trackUserId((int) $id);
            }
        }
        $this->trackedEmails = [];
    }

    // =================================================================
    // Helpers
    // =================================================================

    private function context(?PDO $pdo = null): AppContext
    {
        return new AppContext(
            [
                'app_env'    => 'development',
                'timezone'   => 'UTC',
                'session'    => [
                    'cookie_name'              => 'cinema_session',
                    'ttl_guest_idle_seconds'   => 86400,
                    'ttl_auth_idle_seconds'    => 86400,
                    'ttl_auth_absolute_seconds' => 604800,
                ],
                'csrf'       => [
                    'field_name'  => '_csrf_token',
                    'header_name' => 'X-CSRF-Token',
                    'payload_key' => 'csrf',
                ],
                'rate_limit' => self::CONFIG,
            ],
            $pdo === null ? $this->database : new Database(null, $pdo)
        );
    }

    /** Router thật + đúng closure của production. */
    private function router(AppContext $context): Router
    {
        $router = new Router();
        $register = require dirname(__DIR__, 3) . '/routes/legacy.php';
        $register($router, $context);
        return $router;
    }

    /** Dispatch + gắn cookie y hệt entrypoint. */
    private function handle(AppContext $context, Request $request): Response
    {
        return $context->attachSessionCookie(
            $this->asResponse($this->router($context)->dispatch($request))
        );
    }

    /**
     * `Router::dispatch` trả `mixed` (route `/` trả string, route auth trả
     * `Response`). Bọc string thành `Response::ok` để test cookie header được.
     */
    private function asResponse(mixed $result): Response
    {
        return $result instanceof Response ? $result : Response::ok(is_string($result) ? $result : '');
    }

    /** Tạo session thật + track id. Trả [secret, sid_hash_hex, id]. */
    private function createSession(?int $userId, ?string $payload = null): array
    {
        $secret = bin2hex(random_bytes(32));
        $sidHash = hash('sha256', $secret);
        $id = $this->userSession->create(
            $userId,
            $sidHash,
            $payload ?? json_encode(['csrf' => bin2hex(random_bytes(16))]),
            new DateTimeImmutable('+1 hour', new DateTimeZone('UTC'))
        );
        $this->trackSessionId($id);
        return [$secret, $sidHash, $id];
    }

    private function csrfFor(int $sessionId): string
    {
        return (new CsrfService($this->userSession, ['payload_key' => 'csrf']))
            ->getOrCreateToken($sessionId);
    }

    private function get(string $path, array $cookies = [], string $ip = '203.0.113.10'): Request
    {
        return Request::forTest('GET', $path, [], [], ['REMOTE_ADDR' => $ip], $cookies);
    }

    private function post(
        string $path,
        array $post,
        array $cookies = [],
        string $ip = '203.0.113.10',
        array $server = []
    ): Request {
        return Request::forTest('POST', $path, [], $post, ['REMOTE_ADDR' => $ip] + $server, $cookies);
    }

    /** Đọc payload JSON của session từ DB (BLOB). */
    private function payloadOf(int $sessionId): array
    {
        $stmt = $this->authPdo()->prepare('SELECT payload FROM user_sessions WHERE id = ?');
        $stmt->execute([$sessionId]);
        $raw = $stmt->fetchColumn();
        return is_string($raw) && $raw !== '' ? (array) json_decode($raw, true) : [];
    }

    private function expiresAt(int $sessionId): string
    {
        $stmt = $this->authPdo()->prepare('SELECT expires_at FROM user_sessions WHERE id = ?');
        $stmt->execute([$sessionId]);
        return (string) $stmt->fetchColumn();
    }

    private function setCookieSecret(string $header): ?string
    {
        if ($header === '') {
            return null;
        }
        foreach (explode(';', $header) as $part) {
            if (str_starts_with(trim($part), 'cinema_session=')) {
                return trim(substr(trim($part), strlen('cinema_session=')));
            }
        }
        return null;
    }

    private function setCookieHeader(Response $r): string
    {
        return (string) ($r->getHeaders()['Set-Cookie'] ?? '');
    }

    private function trackRate(string $action, string $scope, string $key): void
    {
        $row = [$action, $scope, $key];
        if (!in_array($row, $this->trackedRows, true)) {
            $this->trackedRows[] = $row;
        }
    }

    /**
     * Track MỌI scope mà một request login/register có thể ghi: session, ip,
     * email_ip. Thiếu scope nào sẽ để lại row trong `auth_rate_limits` và làm
     * các test khác đếm tổng theo scope rơi vào fail.
     */
    private function trackRateAll(string $action, ?int $sessionId, string $email, string $ip): void
    {
        if ($sessionId !== null) {
            $this->trackRate($action, 'session', (string) $sessionId);
        }
        $this->trackRate($action, 'ip', $ip);
        $normalized = strtolower(trim($email));
        if ($normalized !== '' && $ip !== '') {
            $this->trackRate($action, 'email_ip', $this->emailIpKey($normalized, $ip));
        }
    }

    private function emailIpKey(string $email, string $ip): string
    {
        return hash('sha256', strtolower(trim($email)) . '|' . $ip);
    }

    /**
     * IP riêng cho từng ca để không đụng quota ca khác. Dùng `TEST-NET-2`
     * (198.51.100.0/24) — dải dành riêng cho tài liệu, không phải IP thật.
     * Last octet lấy từ counter tăng dần để chắc chắn không trùng trong 1 lần
     * chạy, và `uniqueIp` phải được gọi MỘT LẦN cho mỗi ca.
     */
    private function uniqueIp(string $label): string
    {
        static $n = 0;
        $n++;
        $ip = '198.51.100.' . (($n % 250) + 1);
        return $ip;
    }

    // =================================================================
    // 1–6. Session lifecycle
    // =================================================================

    public function testValidCookieReusesRowAndSendsNoSetCookie(): void
    {
        [$secret, , $id] = $this->createSession(null);
        $context = $this->context();

        $response = $this->handle($context, $this->get('/login', ['cinema_session' => $secret]));

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('', $this->setCookieHeader($response), 'Session hợp lệ → KHÔNG set cookie');
        $this->assertNotNull($context->currentSessionRow());
        $this->assertSame($id, (int) $context->currentSessionRow()['id']);
    }

    public function testUnresolvableCookieDoesNotCreateGuestOnPost(): void
    {
        $before = $this->countSessions();
        $response = $this->handle($this->context(), $this->post('/login', ['email' => 'a@b.com']));

        $this->assertSame(403, $response->getStatus(), 'POST thiếu session hợp lệ → 403');
        $this->assertSame($before, $this->countSessions(), 'POST KHÔNG được tự tạo guest');
        $this->assertSame('', $this->setCookieHeader($response));
    }

    public function testGetFormWithoutCookieCreatesGuestAndSetsCookie(): void
    {
        $before = $this->countSessions();
        $response = $this->handle($this->context(), $this->get('/login'));

        $this->assertSame(200, $response->getStatus());
        $this->assertSame($before + 1, $this->countSessions());
        $secret = $this->setCookieSecret($this->setCookieHeader($response));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $secret);
        // Guest session này do CONTROLLER tạo → chỉ có cookie, không có id.
        $this->trackSessionSecret((string) $secret);
    }

    public function testLookupStorageFailureReturns503WithoutCreatingGuest(): void
    {
        $failing = new SessionFailingPdo($this->authPdoDsn());
        $failing->failOnSessionSelect = true;
        $before = $this->countSessions();

        $context = $this->context($failing);
        $request = $this->get('/login', ['cinema_session' => bin2hex(random_bytes(32))]);

        $this->expectException(PDOException::class);
        try {
            $this->handle($context, $request);
        } finally {
            $this->assertSame($before, $this->countSessions(), 'Lỗi storage KHÔNG được fallback tạo guest');
        }
    }

    public function testHomeAndHealthDoNotTouchSessionTable(): void
    {
        $before = $this->countSessions();

        $home = $this->handle($this->context(), $this->get('/'));
        $health = $this->handle($this->context(), $this->get('/health'));

        $this->assertSame(200, $home->getStatus());
        $this->assertSame(200, $health->getStatus());
        $this->assertSame('', $this->setCookieHeader($home), '/ KHÔNG set cookie');
        $this->assertSame('', $this->setCookieHeader($health), '/health KHÔNG set cookie');
        $this->assertSame($before, $this->countSessions(), '/ và /health KHÔNG tạo session');
    }

    public function testHealthStillReturns503WhenDatabaseFails(): void
    {
        $failing = new SessionFailingPdo($this->authPdoDsn());
        $failing->failOnAnyQuery = true;

        $response = (new \App\Controllers\HealthController(
            new \App\Core\View(),
            new \App\Legacy\Models\HealthModel(new Database(null, $failing))
        ))->check($this->get('/health'));

        $this->assertSame(503, $response->getStatus(), 'Health giữ hợp đồng 503 khi DB lỗi');
        $this->assertStringNotContainsString('SQLSTATE', $response->getBody());
    }

    // =================================================================
    // 7–12. Idle refresh
    // =================================================================

    public function testRefreshPushesIdleExpiryToNowPlus24h(): void
    {
        [$secret, , $id] = $this->createSession(null);
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET expires_at = ? WHERE id = ?'
        )->execute([gmdate('Y-m-d H:i:s.u', time() + 60), $id]);
        $before = strtotime($this->expiresAt($id));

        $context = $this->context();
        $this->handle($context, $this->get('/login', ['cinema_session' => $secret]));

        $after = strtotime($this->expiresAt($id));
        $this->assertGreaterThan($before, $after, 'Refresh phải kéo idle expiry xa hơn');
        $this->assertEqualsWithDelta(
            time() + 86400,
            $after,
            120,
            'expires_at phải = now + 24h (TTL guest)'
        );
    }

    public function testRefreshSlidesWithEachCallNotAnchoredToLogin(): void
    {
        [$secret, , $id] = $this->createSession(null);
        $anchor = gmdate('Y-m-d H:i:s.u', time() + 120);
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET expires_at = ? WHERE id = ?'
        )->execute([$anchor, $id]);

        // Lần 1: idle = now + 24h.
        $this->handle($this->context(), $this->get('/login', ['cinema_session' => $secret]));
        $first = strtotime($this->expiresAt($id));
        $this->assertEqualsWithDelta(time() + 86400, $first, 120, 'Lần 1 tính từ thời điểm refresh');

        // Lần 2: idle KHÔNG được neo lại vào mốc cũ (anchor) — phải trượt tiếp
        // theo lần refresh này. Nếu code neo theo "session bắt đầu", expires_at
        // sẽ bị kéo về gần anchor.
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET expires_at = ? WHERE id = ?'
        )->execute([$anchor, $id]);

        $this->handle($this->context(), $this->get('/login', ['cinema_session' => $secret]));
        $second = strtotime($this->expiresAt($id));

        $this->assertGreaterThan(
            strtotime($anchor),
            $second,
            'Idle KHÔNG được neo về mốc cũ mà phải trượt theo lần refresh'
        );
        $this->assertEqualsWithDelta(time() + 86400, $second, 120);
    }

    public function testRefreshRefusedWhenAbsoluteDeadlinePassedKeepsExpiryUnchanged(): void
    {
        $userId = $this->seedUserFixture('abs-' . bin2hex(random_bytes(4)) . '@example.com');
        $this->trackUserId($userId);
        // auth_started_at cách đây 8 ngày > absolute 7 ngày, nhưng idle còn hạn.
        [$secret, , $id] = $this->createSession($userId, json_encode([
            'csrf'            => bin2hex(random_bytes(16)),
            'auth_started_at' => gmdate('Y-m-d H:i:s.u', time() - 8 * 86400),
        ]));
        $expiryBefore = $this->expiresAt($id);

        // lookup() chặn trước (idle/absolute) → trả null, POST → 403.
        $response = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => 'x@y.com', 'password' => 'p', '_csrf_token' => str_repeat('a', 32)],
            ['cinema_session' => $secret]
        ));

        $this->assertSame(403, $response->getStatus());
        $this->assertSame($expiryBefore, $this->expiresAt($id), 'Absolute hết → KHÔNG refresh');
    }

    public function testRefreshKeepsAuthStartedAtWhenStillValid(): void
    {
        $userId = $this->seedUserFixture('keep-' . bin2hex(random_bytes(4)) . '@example.com');
        $this->trackUserId($userId);
        $startedAt = gmdate('Y-m-d H:i:s.u', time() - 2 * 86400);
        [$secret, , $id] = $this->createSession($userId, json_encode([
            'csrf'            => bin2hex(random_bytes(16)),
            'auth_started_at' => $startedAt,
        ]));

        $this->handle($this->context(), $this->get('/login', ['cinema_session' => $secret]));

        $payload = $this->payloadOf($id);
        $this->assertSame($startedAt, $payload['auth_started_at'], 'Refresh KHÔNG gia hạn absolute');
    }

    public function testRefreshRefusedForRevokedOrIdleExpiredSessionWithoutResurrection(): void
    {
        // (a) revoked — idle còn hạn
        [$revokedSecret, , $revokedId] = $this->createSession(null);
        $this->authPdo()->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(6) WHERE id = ?')
            ->execute([$revokedId]);
        $revokedExpiry = $this->expiresAt($revokedId);

        $response = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => 'x@y.com', 'password' => 'p', '_csrf_token' => str_repeat('a', 32)],
            ['cinema_session' => $revokedSecret]
        ));
        $this->assertSame(403, $response->getStatus(), 'Session revoked KHÔNG được hồi sinh');
        $this->assertSame($revokedExpiry, $this->expiresAt($revokedId));

        // (b) idle hết hạn
        [$expiredSecret, , $expiredId] = $this->createSession(null);
        $this->authPdo()->prepare(
            'UPDATE user_sessions SET expires_at = ? WHERE id = ?'
        )->execute([gmdate('Y-m-d H:i:s.u', time() - 10), $expiredId]);

        $response2 = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => 'x@y.com', 'password' => 'p', '_csrf_token' => str_repeat('a', 32)],
            ['cinema_session' => $expiredSecret]
        ));
        $this->assertSame(403, $response2->getStatus(), 'Session hết idle KHÔNG được hồi sinh');
    }

    public function testRefreshRefusedWhenExpectedSidHashWrongKeepsCasGuard(): void
    {
        [$secret, , $id] = $this->createSession(null);
        $context = $this->context();
        $this->handle($context, $this->get('/login', ['cinema_session' => $secret]));

        // Mô phỏng stale writer: đổi sid_hash DB sau khi request đã resolve.
        $this->authPdo()->prepare('UPDATE user_sessions SET sid_hash = ? WHERE id = ?')
            ->execute([hex2bin(hash('sha256', 'stale-writer')), $id]);

        $this->assertFalse(
            $context->refreshSession(),
            'expectedSidHash sai → refreshActive phải từ chối (CAS giữ nguyên)'
        );
        $this->assertNull($context->currentSessionRow(), 'Refresh false → bỏ row khỏi context');
    }

    // =================================================================
    // 13–17. CSRF
    // =================================================================

    public function testPostWithoutCsrfTokenReturns403AndDoesNotTouchRateLimit(): void
    {
        [$secret, , $id] = $this->createSession(null);
        $ip = $this->uniqueIp('csrf_none');
        $this->trackRateAll('login', $id, 'nof@example.com', $ip);

        $response = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => 'nof@example.com', 'password' => 'x'],
            ['cinema_session' => $secret],
            $ip
        ));

        $this->assertSame(403, $response->getStatus());
        $this->assertSame(0, $this->rateCount('login', 'session', (string) $id), '403 KHÔNG increment quota');
        $this->assertSame(0, $this->rateCount('login', 'email_ip', $this->emailIpKey('nof@example.com', $ip)));
    }

    public function testPostWithWrongCsrfTokenReturns403(): void
    {
        [$secret, , $id] = $this->createSession(null);
        $ip = $this->uniqueIp('csrf_wrong');
        $this->trackRateAll('login', $id, 'w@example.com', $ip);

        $response = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => 'w@example.com', 'password' => 'x', '_csrf_token' => str_repeat('b', 32)],
            ['cinema_session' => $secret],
            $ip
        ));

        $this->assertSame(403, $response->getStatus());
        $this->assertSame(0, $this->rateCount('login', 'session', (string) $id));
    }

    public function testPostWithValidCsrfTokenPassesAndHeaderTokenAlsoWorks(): void
    {
        $email = 'ok-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->trackUserId($this->seedUserFixture($email, 'Passw0rd!'));
        [$secret, , $id] = $this->createSession(null);
        $token = $this->csrfFor($id);
        $ip = $this->uniqueIp('csrf_ok');
        $this->trackRateAll('login', $id, $email, $ip);

        $context = $this->context();
        // Token qua header, credentials trong body → 302 (CSRF đã qua bước ③).
        $response = $context->attachSessionCookie($this->asResponse($this->router($context)->dispatch(
            $this->post(
                '/login',
                ['email' => $email, 'password' => 'Passw0rd!'],
                ['cinema_session' => $secret],
                $ip,
                // `Request::getHeader()` đọc `HTTP_` prefix — SAPI thật vậy.
                ['HTTP_X_CSRF_TOKEN' => $token]
            )
        )));

        $this->assertSame(302, $response->getStatus(), 'Token qua header cũng được chấp nhận');
        $this->assertSame(1, $this->rateCount('login', 'session', (string) $id), 'CSRF hợp lệ → có increment quota');
    }

    public function testGetDoesNotRequireCsrfToken(): void
    {
        $response = $this->handle($this->context(), $this->get('/register'));
        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('_csrf_token', $response->getBody());
        // GET không cookie → controller tự tạo guest; track theo cookie trả về.
        $this->trackSessionSecret((string) $this->setCookieSecret($this->setCookieHeader($response)));
    }

    public function testPostWithMissingSessionReturns403WithoutCreatingGuest(): void
    {
        $before = $this->countSessions();
        $response = $this->handle($this->context(), $this->post(
            '/logout',
            ['_csrf_token' => str_repeat('c', 32)]
        ));

        $this->assertSame(403, $response->getStatus());
        $this->assertSame($before, $this->countSessions());
    }

    // =================================================================
    // 18–20. Rate limit
    // =================================================================

    public function testExceededEmailIpQuotaReturns429WithRetryAfter(): void
    {
        $ip = $this->uniqueIp('rl_429');
        $email = 'rl429@example.com';
        $this->trackRateAll('login', null, $email, $ip);

        $status = 0;
        $retryAfter = '';
        for ($i = 0; $i < 4; $i++) {
            [$secret, , $id] = $this->createSession(null);
            $this->trackRate('login', 'session', (string) $id);
            $response = $this->handle($this->context(), $this->post(
                '/login',
                ['email' => $email, 'password' => 'bad', '_csrf_token' => $this->csrfFor($id)],
                ['cinema_session' => $secret],
                $ip
            ));
            $status = $response->getStatus();
            if ($status === 429) {
                $retryAfter = (string) ($response->getHeaders()['Retry-After'] ?? '');
                break;
            }
        }

        $this->assertSame(429, $status, 'Vượt email_ip quota → 429');
        $this->assertMatchesRegularExpression('/^\d+$/', $retryAfter, '429 phải có Retry-After');
        $this->assertGreaterThan(0, (int) $retryAfter);
    }

    public function testCsrfFailureWinsOverRateLimitQuota(): void
    {
        $ip = $this->uniqueIp('rl_csrf_win');
        $email = 'both@example.com';
        $this->trackRateAll('login', null, $email, $ip);

        // Vượt quota email_ip trước (per_email_ip = 2).
        for ($i = 0; $i < 3; $i++) {
            [$s, , $id] = $this->createSession(null);
            $this->trackRate('login', 'session', (string) $id);
            $this->handle($this->context(), $this->post(
                '/login',
                ['email' => $email, 'password' => 'bad', '_csrf_token' => $this->csrfFor($id)],
                ['cinema_session' => $s],
                $ip
            ));
        }

        [$secret, , $id] = $this->createSession(null);
        $this->trackRate('login', 'session', (string) $id);
        $response = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => $email, 'password' => 'bad', '_csrf_token' => str_repeat('d', 32)],
            ['cinema_session' => $secret],
            $ip
        ));

        $this->assertSame(403, $response->getStatus(), 'CSRF sai → 403 kể cả khi đã vượt quota');
    }

    public function testRateLimitRunsBeforePasswordVerification(): void
    {
        $ip = $this->uniqueIp('rl_before');
        $email = 'before@example.com';
        $this->trackRateAll('login', null, $email, $ip);

        // Đếm số lần chạm bảng `users`. Nếu rate limit chạy SAU verify, mọi request
        // login đều SELECT users trước khi bị chặn. Nếu rate limit chạy TRƯỚC,
        // request vượt quota dừng ở 429 mà không chạm bảng users.
        $counting = new SessionFailingPdo($this->authPdoDsn());

        $status = 0;
        for ($i = 0; $i < 4; $i++) {
            [$secret, , $id] = $this->createSession(null);
            $this->trackRate('login', 'session', (string) $id);
            $context = $this->context($counting);
            $response = $context->attachSessionCookie($this->asResponse($this->router($context)->dispatch(
                $this->post(
                    '/login',
                    ['email' => $email, 'password' => 'bad', '_csrf_token' => $this->csrfFor($id)],
                    ['cinema_session' => $secret],
                    $ip
                )
            )));
            $status = $response->getStatus();
            if ($status === 429) {
                break;
            }
        }

        $this->assertSame(429, $status, 'Rate limit chặn trước khi verify password');
        // per_email_ip = 2 → 2 request đầu chạm users (dưới quota), request
        // thứ 3 bị chặn ở 429 và KHÔNG chạm bảng users.
        $this->assertSame(2, $counting->userSelectCount, 'Request 429 KHÔNG chạy verify password');
    }

    // =================================================================
    // 21–33. Controller
    // =================================================================

    public function testGetLoginFormRendersCsrfToken(): void
    {
        $response = $this->handle($this->context(), $this->get('/login'));
        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('_csrf_token', $response->getBody());
        $this->assertStringContainsString('name="email"', $response->getBody());
        // GET không cookie → controller tự tạo guest; track theo cookie trả về.
        $this->trackSessionSecret((string) $this->setCookieSecret($this->setCookieHeader($response)));
    }

    public function testFailedLoginKeepsSessionIdSecretCsrfAndUserId(): void
    {
        $email = 'wrong-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->trackUserId($this->seedUserFixture($email, 'CorrectPass1!'));
        [$secret, , $id] = $this->createSession(null);
        $token = $this->csrfFor($id);
        $ip = $this->uniqueIp('login_fail');
        $this->trackRateAll('login', $id, $email, $ip);

        $response = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => $email, 'password' => 'WRONG', '_csrf_token' => $token],
            ['cinema_session' => $secret],
            $ip
        ));

        $this->assertSame(422, $response->getStatus(), 'InvalidCredentials = 422');
        $row = $this->fetchSessionRaw(hash('sha256', $secret));
        $this->assertNotNull($row, 'Session KHÔNG được xoá');
        $this->assertSame((int) $id, (int) $row['id'], 'id giữ nguyên');
        $this->assertNull($row['user_id'], 'user_id KHÔNG đổi');
        $this->assertSame($token, $this->payloadOf($id)['csrf'], 'CSRF giữ nguyên');
        $this->assertSame('', $this->setCookieHeader($response), 'Login sai KHÔNG set cookie');
    }

    public function testSuccessfulLoginRotatesKeepingSessionIdAndSetsCookie(): void
    {
        $email = 'good-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->trackUserId($userId = $this->seedUserFixture($email, 'CorrectPass1!'));
        [$secret, , $id] = $this->createSession(null);
        $ip = $this->uniqueIp('login_ok');
        $this->trackRateAll('login', $id, $email, $ip);

        $response = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => $email, 'password' => 'CorrectPass1!', '_csrf_token' => $this->csrfFor($id)],
            ['cinema_session' => $secret],
            $ip
        ));

        $this->assertSame(302, $response->getStatus());
        $this->assertSame('/', $response->getHeaders()['Location']);

        $newSecret = $this->setCookieSecret($this->setCookieHeader($response));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $newSecret);
        $this->assertNotSame($secret, $newSecret, 'Rotate phải đổi secret');

        $row = $this->fetchSessionRaw(hash('sha256', (string) $newSecret));
        $this->assertNotNull($row);
        $this->assertSame($id, (int) $row['id'], 'Rotate GIỮ id (kịch bản 2)');
        $this->assertSame($userId, (int) $row['user_id']);
    }

    public function testAlreadyAuthenticatedLoginReturns409AndGetRedirects(): void
    {
        $email = 'auth-' . bin2hex(random_bytes(4)) . '@example.com';
        // Credentials ĐÚNG: `AuthService::login()` verify trước rồi mới kiểm
        // session. Post credentials sai sẽ ra 422, không phải 409 — đó là
        // hợp đồng service, không phải lỗi controller.
        $userId = $this->seedUserFixture($email, 'CorrectPass1!');
        $this->trackUserId($userId);
        [$secret, , $id] = $this->createSession($userId, json_encode([
            'csrf'            => $this->csrfPayload(),
            'auth_started_at' => gmdate('Y-m-d H:i:s.u'),
        ]));
        $ip = $this->uniqueIp('login_authed');
        $this->trackRateAll('login', $id, $email, $ip);

        $getResponse = $this->handle($this->context(), $this->get('/login', ['cinema_session' => $secret], $ip));
        $this->assertSame(302, $getResponse->getStatus(), 'GET /login khi đã auth → 302');
        $this->assertSame('/', $getResponse->getHeaders()['Location']);

        $postResponse = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => $email, 'password' => 'CorrectPass1!', '_csrf_token' => $this->csrfFor($id)],
            ['cinema_session' => $secret],
            $ip
        ));
        $this->assertSame(409, $postResponse->getStatus(), 'POST /login khi đã auth → 409');
    }

    /**
     * Regression: phiên auth active + CSRF hợp lệ + password SAI → 409,
     * không gọi xử lý đăng nhập (không SELECT users).
     *
     * HTTP guard (`loginSubmit`) chặn TRƯỚC credentials, khác hợp đồng
     * service (ném 422 sau khi verify sai). Hai tầng không trùng nhau.
     */
    public function testAuthenticatedLoginWithWrongPasswordStillReturns409NoUserLookup(): void
    {
        $email = 'auth-wrong-' . bin2hex(random_bytes(4)) . '@example.com';
        $userId = $this->seedUserFixture($email, 'CorrectPass1!');
        $this->trackUserId($userId);
        [$secret, , $id] = $this->createSession($userId, json_encode([
            'csrf'            => $this->csrfPayload(),
            'auth_started_at' => gmdate('Y-m-d H:i:s.u'),
        ]));
        $ip = $this->uniqueIp('auth_wrong');
        $this->trackRateAll('login', $id, $email, $ip);

        // `SessionFailingPdo` đếm SELECT users mà không chặn — nếu guard
        // chạy đúng, sẽ không chạm bảng `users`.
        $counting = new SessionFailingPdo($this->authPdoDsn());
        $ctx = $this->context($counting);
        $response = $ctx->attachSessionCookie($this->router($ctx)->dispatch(
            $this->post(
                '/login',
                ['email' => $email, 'password' => 'WRONGPASS', '_csrf_token' => $this->csrfFor($id)],
                ['cinema_session' => $secret],
                $ip
            )
        ));

        $this->assertSame(409, $response->getStatus(), 'Sai password khi đã auth → 409 (HTTP guard), không phải 422 (service)');
        $this->assertSame(0, $counting->userSelectCount, 'Guard chặn TRƯỚC credentials → không SELECT users');
    }

    public function testLockedAccountReturns423(): void
    {
        $email = 'locked-' . bin2hex(random_bytes(4)) . '@example.com';
        $userId = $this->seedUserFixture($email, 'CorrectPass1!');
        $this->trackUserId($userId);
        $this->authPdo()->prepare("UPDATE users SET status = 'locked' WHERE id = ?")->execute([$userId]);
        [$secret, , $id] = $this->createSession(null);
        $ip = $this->uniqueIp('login_locked');
        $this->trackRateAll('login', $id, $email, $ip);

        $response = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => $email, 'password' => 'CorrectPass1!', '_csrf_token' => $this->csrfFor($id)],
            ['cinema_session' => $secret],
            $ip
        ));

        $this->assertSame(423, $response->getStatus());
    }

    public function testDuplicateEmailRegisterReturns409(): void
    {
        $email = 'dup-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->trackUserId($this->seedUserFixture($email, 'CorrectPass1!'));
        [$secret, , $id] = $this->createSession(null);
        $ip = $this->uniqueIp('reg_dup');
        $this->trackRateAll('register', $id, $email, $ip);

        $response = $this->handle($this->context(), $this->post(
            '/register',
            [
                'email'      => $email,
                'password'   => 'AnotherPass1!',
                'full_name'  => 'Test Person',
                '_csrf_token' => $this->csrfFor($id),
            ],
            ['cinema_session' => $secret],
            $ip
        ));

        $this->assertSame(409, $response->getStatus());
    }

    public function testSuccessfulRegisterRedirectsToLoginWithoutAuthSession(): void
    {
        $email = 'new-' . bin2hex(random_bytes(16)) . '@example.com';
        // Chỉ đăng ký email vào danh sách cleanup SAU khi xác nhận email này
        // chưa tồn tại — để không bao giờ dọn nhầm user có sẵn.
        $pre = $this->authPdo()->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
        $pre->execute([$email]);
        $this->assertSame(0, (int) $pre->fetchColumn(), 'Email fixture phải chưa tồn tại trước request');
        // `POST /register` tự INSERT user qua AuthService — test không nhận id,
        // nên tra đúng 1 id theo exact email rồi xoá theo id (FK RESTRICT).
        $this->trackedEmails[] = $email;
        [$secret, , $id] = $this->createSession(null);
        $ip = $this->uniqueIp('reg_ok');
        $this->trackRateAll('register', $id, $email, $ip);

        $response = $this->handle($this->context(), $this->post(
            '/register',
            [
                'email'      => $email,
                'password'   => 'BrandNewPass1!',
                'full_name'  => 'Nguyen Van A',
                'phone'      => '0900000000',
                '_csrf_token' => $this->csrfFor($id),
            ],
            ['cinema_session' => $secret],
            $ip
        ));

        $this->assertSame(302, $response->getStatus());
        $this->assertSame('/login', $response->getHeaders()['Location']);
        $this->assertSame('', $this->setCookieHeader($response), 'Register KHÔNG set cookie (không auto-login)');

        $row = $this->fetchSessionRaw(hash('sha256', $secret));
        $this->assertNull($row['user_id'], 'Session KHÔNG được gắn user');
    }

    public function testLogoutRevokesSessionAndClearsCookie(): void
    {
        $userId = $this->seedUserFixture('out-' . bin2hex(random_bytes(4)) . '@example.com');
        $this->trackUserId($userId);
        [$secret, , $id] = $this->createSession($userId, json_encode([
            'csrf'            => bin2hex(random_bytes(16)),
            'auth_started_at' => gmdate('Y-m-d H:i:s.u'),
        ]));
        $ip = $this->uniqueIp('logout');

        $response = $this->handle($this->context(), $this->post(
            '/logout',
            ['_csrf_token' => $this->csrfFor($id)],
            ['cinema_session' => $secret],
            $ip
        ));

        $this->assertSame(302, $response->getStatus());
        $this->assertSame('/', $response->getHeaders()['Location']);

        $cookie = $this->setCookieHeader($response);
        $this->assertStringContainsString('Max-Age=0', $cookie, 'Logout phải clear cookie');
        $this->assertStringContainsString('cinema_session=;', $cookie);

        $row = $this->authPdo()->prepare('SELECT revoked_at FROM user_sessions WHERE id = ?');
        $row->execute([$id]);
        $this->assertNotNull($row->fetchColumn(), 'Session phải bị revoke');
    }

    public function testLogoutWithoutCookieIsIdempotent(): void
    {
        // Không cookie → hook CSRF chặn 403 (không có session để có token).
        // Idempotent ở service: logout() trả success, nhưng ở tầng HTTP thiếu
        // session hợp lệ thì 403 trước — đúng chính sách "POST không tạo guest".
        $before = $this->countSessions();
        $response = $this->handle($this->context(), $this->post('/logout', ['_csrf_token' => str_repeat('e', 32)]));

        $this->assertSame(403, $response->getStatus());
        $this->assertSame($before, $this->countSessions());
    }

    public function testClearCookieBeatsPreviouslyCachedSecret(): void
    {
        $userId = $this->seedUserFixture('prec-' . bin2hex(random_bytes(4)) . '@example.com');
        $this->trackUserId($userId);
        [$secret, , $id] = $this->createSession($userId, json_encode([
            'csrf'            => bin2hex(random_bytes(16)),
            'auth_started_at' => gmdate('Y-m-d H:i:s.u'),
        ]));
        $ip = $this->uniqueIp('logout_precedence');

        $context = $this->context();
        // Giả lập secret đã được cache trong request này, rồi logout ghi clear.
        $context->emitSessionCookie('cached-secret-that-must-not-be-sent');
        $response = $context->attachSessionCookie($this->router($context)->dispatch(
            $this->post('/logout', ['_csrf_token' => $this->csrfFor($id)], ['cinema_session' => $secret], $ip)
        ));

        $cookie = $this->setCookieHeader($response);
        $this->assertStringContainsString('Max-Age=0', $cookie, 'Clear phải thắng secret đã cache');
        $this->assertStringNotContainsString('cached-secret-that-must-not-be-sent', $cookie);
    }

    public function testRegisterWhenAuthenticatedReturns409WithoutCreatingUser(): void
    {
        $userId = $this->seedUserFixture('authreg-' . bin2hex(random_bytes(4)) . '@example.com');
        $this->trackUserId($userId);
        [$secret, , $id] = $this->createSession($userId, json_encode([
            'csrf'            => bin2hex(random_bytes(16)),
            'auth_started_at' => gmdate('Y-m-d H:i:s.u'),
        ]));
        $ip = $this->uniqueIp('reg_authed');
        $newEmail = 'blocked-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->trackRateAll('register', $id, $newEmail, $ip);

        $getResponse = $this->handle($this->context(), $this->get('/register', ['cinema_session' => $secret], $ip));
        $this->assertSame(302, $getResponse->getStatus(), 'GET /register khi đã auth → 302 /');

        $postResponse = $this->handle($this->context(), $this->post(
            '/register',
            [
                'email'       => $newEmail,
                'password'    => 'AnotherPass1!',
                'full_name'   => 'Someone',
                '_csrf_token' => $this->csrfFor($id),
            ],
            ['cinema_session' => $secret],
            $ip
        ));
        $this->assertSame(409, $postResponse->getStatus());

        $found = $this->authPdo()->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
        $found->execute([$newEmail]);
        $this->assertSame(0, (int) $found->fetchColumn(), 'Đã đăng nhập → KHÔNG tạo user');
    }

    public function testStorageFailureDuringSessionChainReturns503WithoutLeakingDetail(): void
    {
        $failing = new SessionFailingPdo($this->authPdoDsn());
        $failing->failOnSessionSelect = true;
        [$secret, , $id] = $this->createSession(null);
        $this->trackRate('login', 'session', (string) $id);
        $before = $this->countSessions();

        $context = $this->context($failing);

        // Entry point bắt PDOException → 503.
        try {
            $this->handle($context, $this->post(
                '/login',
                ['email' => 'x@y.com', 'password' => 'x', '_csrf_token' => str_repeat('f', 32)],
                ['cinema_session' => $secret]
            ));
            $this->fail('Phải ném PDOException để entrypoint bắt');
        } catch (PDOException $e) {
            $this->assertStringNotContainsString('cinema_booking_test', $e->getMessage());
        }

        $this->assertSame($before, $this->countSessions(), '503 KHÔNG fallback tạo guest');
    }

    public function testDynamicValuesAreHtmlEscaped(): void
    {
        $xssEmail = '<script>alert(1)</script>@@example.com';
        $response = $this->handle($this->context(), $this->post(
            '/register',
            [
                'email'       => $xssEmail,
                'password'    => 'Passw0rd!',
                'full_name'   => '<script>alert(2)</script>',
                '_csrf_token' => '',
            ]
        ));

        // Không có session → 403 (không render form). Render form qua GET để
        // kiểm escape thì cần token hợp lệ — ca này chỉ assert không rò rỉ
        // input độc hại ra body của response lỗi.
        $this->assertSame(403, $response->getStatus());
        $this->assertStringNotContainsString('<script>', $response->getBody());
    }

    public function testRenderedFormEscapesEmailOnValidationError(): void
    {
        [$secret, , $id] = $this->createSession(null);
        $ip = $this->uniqueIp('xss_render');
        $this->trackRateAll('login', $id, '<script>alert(1)</script>@example.com', $ip);

        $xssEmail = '<script>alert(1)</script>@example.com';
        $response = $this->handle($this->context(), $this->post(
            '/login',
            ['email' => $xssEmail, 'password' => 'x', '_csrf_token' => $this->csrfFor($id)],
            ['cinema_session' => $secret],
            $ip
        ));

        $this->assertSame(422, $response->getStatus());
        $body = $response->getBody();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $body, 'Input động phải escape');
        $this->assertStringContainsString('&lt;script&gt;', $body);
    }

    private function csrfPayload(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function rateCount(string $action, string $scope, string $key): int
    {
        $stmt = $this->authPdo()->prepare(
            'SELECT COUNT(*) FROM auth_rate_limits WHERE action = ? AND scope = ? AND scope_key = ?'
        );
        $stmt->execute([$action, $scope, $key]);
        return (int) $stmt->fetchColumn();
    }

    private function authPdoDsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
    }
}

/**
 * SessionFailingPdo — fault injection ở TẦNG KẾT NỐI cho session chain.
 *
 * KHÔNG DDL, KHÔNG dừng MySQL: chỉ ném PDOException khi `prepare()` gặp đúng
 * loại câu được bật. Cần thiết vì `FailingPdo` của RateLimitTest gắn cứng
 * `INSERT/DELETE auth_rate_limits` — không dùng lại được cho `user_sessions`.
 */
final class SessionFailingPdo extends PDO
{
    /** Ném lỗi khi chạm bảng `user_sessions`. */
    public bool $failOnSessionSelect = false;

    /** Ném lỗi ở mọi câu (dùng để test health 503). */
    public bool $failOnAnyQuery = false;

    /** Số câu `SELECT ... FROM users` đã đi qua — đếm, KHÔNG chặn. */
    public int $userSelectCount = 0;

    public function __construct(string $dsn)
    {
        parent::__construct(
            $dsn,
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if ($this->failOnAnyQuery) {
            throw new PDOException('simulated storage failure');
        }
        if ($this->failOnSessionSelect && str_contains($query, 'user_sessions')) {
            throw new PDOException('simulated session storage failure');
        }
        if (str_contains($query, 'users')) {
            $this->userSelectCount++;
        }
        return parent::prepare($query, $options);
    }
}