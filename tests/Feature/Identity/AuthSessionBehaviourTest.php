<?php

declare(strict_types=1);

namespace App\Tests\Feature\Identity;

use App\Models\User;
use App\Models\UserSession;
use App\Services\VisitorService;
use App\Tests\Integration\Hold\HoldFixtureTrait;
use App\Tests\TestCase;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use PDO;

/**
 * Mọi route (kể cả fallback) dùng chung một phiên, user và CSRF (P4 Task 3).
 *
 * Không bọc transaction: fixture dùng PDO riêng nên dữ liệu phải commit thật. Mọi hàng do test
 * tạo được dọn theo id (user, visitor, hàng `sessions`, key `cache` theo prefix riêng), rồi
 * so số dòng của mọi bảng trước và sau.
 */
final class AuthSessionBehaviourTest extends TestCase
{
    use HoldFixtureTrait;

    /** Q-P4-3 r3: nhánh Sec-Fetch-Site same-origin chỉ dành cho route Laravel; route cũ vẫn đòi token. */
    public function test_post_same_origin_without_token_is_403_invalid_csrf(): void
    {
        $fx = $this->makeFixture();
        $cookie = $this->login($this->createUser(), $this->guestCookie());

        $response = $this->browse($cookie)
            ->withHeader('Sec-Fetch-Site', 'same-origin')
            ->post('/api/holds', [
                'showtime_id' => (string) $fx['showtimeId'],
                'seat_ids' => [(string) $fx['seats'][0]],
            ]);

        $response->assertForbidden();
        $response->assertHeader('Content-Type', 'application/json; charset=utf-8');
        $response->assertJsonPath('error', 'invalid_csrf');
        self::assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    private const PASSWORD = 'Test1234?';
    private const COOKIE = 'cinema_session';
    // Không chốt phần đuôi thẻ: trang khách thêm thuộc tính mở popup xác nhận đăng xuất.
    private const LOGOUT_LINK = '<a class="nav-link" href="/logout"';

    private string $cachePrefix;
    /** @var array<string,int> */
    private array $tableCounts = [];
    /** @var list<string> giá trị cookie thô do response phát (để dọn cả phiên Laravel lẫn phiên cũ) */
    private array $issuedCookies = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->cachePrefix = 'p4-bridge-' . bin2hex(random_bytes(8)) . ':';
        config([
            'app.debug' => false,
            'session.lottery' => [0, 100],
            'cache.prefix' => $this->cachePrefix,
        ]);

        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
        $this->tableCounts = $this->countAllTables();
    }

    protected function tearDown(): void
    {
        try {
            $this->trackCreatedVisitors();
            try {
                $this->tearDownHoldFixture('AuthSessionBehaviourTest');
            } finally {
                $this->deleteLaravelSessions();
                $this->pdo->prepare('DELETE FROM cache WHERE `key` LIKE ?')->execute([$this->cachePrefix . '%']);
                $this->pdo->prepare('DELETE FROM cache_locks WHERE `key` LIKE ?')->execute([$this->cachePrefix . '%']);
                if ($this->tableCounts !== []) {
                    self::assertSame($this->tableCounts, $this->countAllTables(), 'Số dòng các bảng phải như trước test.');
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_routes_see_laravel_auth_user(): void
    {
        $user = $this->createUser();
        $cookie = $this->login($user, $this->guestCookie());

        $page = $this->browse($cookie)->get('/account/bookings');

        $page->assertOk();
        $page->assertSee(self::LOGOUT_LINK, false);
    }

    public function test_hold_created_as_guest_belongs_to_user_after_login(): void
    {
        $fx = $this->makeFixture();
        $user = $this->createUser();
        $cookie = $this->guestCookie();
        $showtime = (string) $fx['showtimeId'];

        $started = $this->browse($cookie)->get('/api/holds/current?showtime_id=' . $showtime . '&start=1');
        $started->assertOk();
        $cookie = $this->latestCookie($started, $cookie);
        self::assertNotNull(
            $this->laravelSessionId($cookie),
            'Route cũ không được phát cookie phiên riêng thay cho cookie phiên Laravel.',
        );
        self::assertSame(
            $this->csrfFor($cookie),
            $started->json('csrf_token'),
            'Route cũ phải trả token CSRF của phiên Laravel.',
        );
        $visitorId = $this->sessionDataFor($cookie)[VisitorService::SESSION_KEY] ?? null;
        self::assertIsInt($visitorId, 'start=1 phải gắn visitor vào phiên Laravel.');

        $created = $this->browse($cookie)->post(
            '/api/holds',
            ['showtime_id' => $showtime, 'seat_ids' => [(string) $fx['seats'][0]]],
            ['X-CSRF-Token' => $this->csrfFor($cookie)],
        );
        $created->assertCreated();
        $code = $created->json('hold.code');
        self::assertIsString($code);
        self::assertSame($visitorId, (int) $this->holdByCode($code)['session_id']);

        $cookie = $this->login($user, $this->latestCookie($created, $cookie));

        $current = $this->browse($cookie)->get('/api/holds/current?showtime_id=' . $showtime);
        $current->assertOk();
        self::assertSame($code, $current->json('hold.code'), 'Hold của khách vẫn thuộc phiên sau khi đăng nhập.');
        self::assertSame($user->id, UserSession::query()->findOrFail($visitorId)->user_id);
        self::assertSame($visitorId, (int) $this->holdByCode($code)['session_id']);
    }

    public function test_post_without_token_is_403_invalid_csrf(): void
    {
        $fx = $this->makeFixture();
        $cookie = $this->login($this->createUser(), $this->guestCookie());
        self::assertIsInt($this->sessionDataFor($cookie)[VisitorService::SESSION_KEY] ?? null);

        $response = $this->browse($cookie)->post('/api/holds', [
            'showtime_id' => (string) $fx['showtimeId'],
            'seat_ids' => [(string) $fx['seats'][0]],
        ]);

        $response->assertForbidden();
        $response->assertHeader('Content-Type', 'application/json; charset=utf-8');
        $response->assertJsonPath('error', 'invalid_csrf');
        self::assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    public function test_locked_after_login_is_unauthenticated_on_next_request(): void
    {
        $user = $this->createUser();
        $cookie = $this->login($user, $this->guestCookie());
        // Đối chứng: trước khi khóa, route cũ thấy user đã đăng nhập.
        $this->browse($cookie)->get('/account/bookings')->assertOk();

        $this->pdo->prepare("UPDATE users SET status = 'locked' WHERE id = ?")->execute([$user->id]);

        $page = $this->browse($cookie)->get('/account/bookings');
        $page->assertStatus(302);
        self::assertSame('/login', $page->headers->get('Location'));
        // Request vừa rồi đăng xuất và xoay phiên (A-01): đi tiếp bằng cookie mới để tearDown dọn đúng hàng `sessions`.
        $cookie = $this->latestCookie($page, $cookie);
        $this->browse($cookie)->get('/api/admin/showtimes')
            ->assertUnauthorized()
            ->assertJsonPath('error', 'unauthenticated');
    }

    /** A-01: user bị khóa giữa phiên cũng bị đăng xuất trên route Laravel (Blade, guest, Gate), không chỉ route cũ. */
    public function test_locked_after_login_is_logged_out_on_laravel_route(): void
    {
        $user = $this->createUser();
        $cookie = $this->login($user, $this->guestCookie());
        // Đối chứng: trước khi khóa, GET /login của user đã đăng nhập redirect về trang chủ.
        $before = $this->browse($cookie)->get('/login');
        $before->assertStatus(302);
        self::assertSame('/', $before->headers->get('Location'));
        $cookie = $this->latestCookie($before, $cookie);

        $this->pdo->prepare("UPDATE users SET status = 'locked' WHERE id = ?")->execute([$user->id]);

        $page = $this->browse($cookie)->get('/login');
        $page->assertOk();
        $page->assertDontSee(self::LOGOUT_LINK, false);
        $cookie = $this->latestCookie($page, $cookie);
        self::assertArrayNotHasKey(
            Auth::guard()->getName(),
            $this->sessionDataFor($cookie),
            'Phiên sau request không được giữ user đã bị khóa.',
        );
    }

    /** A-03: lỗi storage của rate limit trên route cũ vẫn trả 503 nhưng phải có log đã che, như route Laravel. */
    public function test_rate_limit_storage_failure_is_logged(): void
    {
        $fx = $this->makeFixture();
        $cookie = $this->guestCookie();
        $started = $this->browse($cookie)->get('/api/holds/current?showtime_id=' . $fx['showtimeId'] . '&start=1');
        $started->assertOk();
        $cookie = $this->latestCookie($started, $cookie);
        $token = $this->csrfFor($cookie);

        $privateDetail = 'p4-rl-private-' . bin2hex(random_bytes(8));
        $fired = false;
        // Chỉ giả lỗi một lần ở bảng `cache` (không chạm `cache_locks`, `sessions`).
        DB::connection('mysql')->beforeExecuting(static function (string $sql, array $bindings) use (&$fired, $privateDetail): void {
            if (!$fired && preg_match('/\b(?:from|into|update)\s+[\x60"]?cache[\x60"]?(?=\s|$)/i', $sql) === 1) {
                $fired = true;
                throw new QueryException('mysql', $sql, $bindings, new PDOException($privateDetail));
            }
        });
        $log = (string) tempnam(sys_get_temp_dir(), 'p4-rl-log-');
        $previous = ini_set('error_log', $log);

        try {
            $response = $this->browse($cookie)->post(
                '/api/holds',
                ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][0]]],
                ['X-CSRF-Token' => $token],
            );
        } finally {
            ini_set('error_log', (string) $previous);
            $content = (string) file_get_contents($log);
            unlink($log);
        }

        self::assertTrue($fired, 'Ca phải đi qua câu đọc cache của rate limit.');
        $response->assertServiceUnavailable();
        $response->assertJsonPath('error', 'service_unavailable');
        self::assertSame(0, $this->holdCount($fx['showtimeId']));
        self::assertStringContainsString('[rate_limit] storage failure:', $content);
        self::assertStringNotContainsString($privateDetail, $content);
    }

    /** F1 (review T3): lỗi storage hoãn cho route cũ vẫn phải có log đã che (D6), kể cả route không đọc visitor. */
    public function test_deferred_visitor_storage_failure_is_logged(): void
    {
        $cookie = $this->login($this->createUser(), $this->guestCookie());
        $fired = false;
        DB::connection('mysql')->beforeExecuting(static function (string $sql, array $bindings) use (&$fired): void {
            if (!$fired && preg_match('/^select \* from `user_sessions`/i', $sql) === 1) {
                $fired = true;
                throw new QueryException('mysql', $sql, $bindings, new PDOException('simulated visitor read failure'));
            }
        });
        $log = (string) tempnam(sys_get_temp_dir(), 'p4-visitor-log-');
        $previous = ini_set('error_log', $log);

        try {
            // Route cũ không tự đọc visitor nên vẫn trả lời; lỗi của middleware chỉ được log.
            $response = $this->browse($cookie)->get('/api/khong-ton-tai');
        } finally {
            ini_set('error_log', (string) $previous);
            $content = (string) file_get_contents($log);
            unlink($log);
        }

        self::assertTrue($fired, 'Ca phải đi qua câu đọc visitor của middleware.');
        $response->assertNotFound();
        self::assertStringContainsString('[visitor] storage failure', $content);
        self::assertStringNotContainsString('simulated visitor read failure', $content);
        self::assertStringNotContainsString('user_sessions', $content);
    }

    private function createUser(): User
    {
        $user = User::query()->create([
            'email' => 'p4-bridge-' . bin2hex(random_bytes(8)) . '@example.com',
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'full_name' => 'Khách kiểm thử',
            'status' => 'active',
        ]);
        $this->trackUserId($user->id);

        return $user;
    }

    /** Phiên guest Laravel mới (GET /login phát cookie và token). */
    private function guestCookie(): string
    {
        $response = $this->browse()->get('/login');
        $response->assertOk();

        return $this->latestCookie($response, null);
    }

    /** Đăng nhập qua route Laravel; trả cookie của phiên đã đăng nhập. */
    private function login(User $user, string $cookie): string
    {
        $response = $this->browse($cookie)->post('/login', [
            'email' => $user->email,
            'password' => self::PASSWORD,
            '_token' => $this->csrfFor($cookie),
        ]);
        $response->assertStatus(302);
        self::assertSame('/', $response->headers->get('Location'));

        return $this->latestCookie($response, $cookie);
    }

    /** Trình duyệt mới: kernel test dùng lại singleton session/auth trong cùng tiến trình. */
    private function browse(?string $cookie = null): static
    {
        Auth::forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $store = $this->app['session']->driver();
        $store->flush();
        $store->setExists(false);
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->flushHeaders();
        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.20',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ]);

        return $cookie === null ? $this : $this->withUnencryptedCookie(self::COOKIE, $cookie);
    }

    /** Cookie mới nhất response phát; không phát thì giữ cookie cũ. Mọi cookie phát ra đều được ghi để dọn. */
    private function latestCookie(TestResponse $response, ?string $previous): string
    {
        $latest = $previous;
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === self::COOKIE && (string) $cookie->getValue() !== '') {
                $this->issuedCookies[] = (string) $cookie->getValue();
                $latest = (string) $cookie->getValue();
            }
        }
        self::assertNotNull($latest, 'Request phải phát cookie cinema_session.');

        return $latest;
    }

    /** ID phiên Laravel từ giá trị cookie đã mã hóa; null nếu không phải cookie Laravel. */
    private function laravelSessionId(string $cookie): ?string
    {
        try {
            $value = $this->app['encrypter']->decrypt($cookie, false);
        } catch (DecryptException) {
            return null;
        }
        $parts = explode('|', (string) $value, 2);

        return $parts[1] ?? $parts[0];
    }

    /** @return array<string,mixed> */
    private function sessionDataFor(string $cookie): array
    {
        $id = $this->laravelSessionId($cookie);
        self::assertNotNull($id, 'Cookie phải là cookie phiên Laravel.');
        $statement = $this->pdo->prepare('SELECT payload FROM sessions WHERE id = ?');
        $statement->execute([$id]);
        $payload = $statement->fetchColumn();
        self::assertIsString($payload, 'Cookie phải trỏ đến hàng sessions đã lưu.');
        $data = unserialize(base64_decode($payload), ['allowed_classes' => false]);
        self::assertIsArray($data);

        return $data;
    }

    private function csrfFor(string $cookie): string
    {
        $token = $this->sessionDataFor($cookie)['_token'] ?? null;
        self::assertIsString($token);

        return $token;
    }

    /** Ghi nhận visitor do phiên Laravel, phiên cũ (sid_hash) hoặc login tạo, để HoldFixtureTrait dọn. */
    private function trackCreatedVisitors(): void
    {
        foreach (array_unique($this->issuedCookies) as $cookie) {
            $id = $this->laravelSessionId($cookie);
            if ($id !== null) {
                $statement = $this->pdo->prepare('SELECT payload FROM sessions WHERE id = ?');
                $statement->execute([$id]);
                $payload = $statement->fetchColumn();
                $data = is_string($payload) ? @unserialize(base64_decode($payload), ['allowed_classes' => false]) : null;
                $visitorId = is_array($data) ? ($data[VisitorService::SESSION_KEY] ?? null) : null;
                if (is_int($visitorId)) {
                    $this->trackSessionId($visitorId);
                }
                continue;
            }
            $statement = $this->pdo->prepare('SELECT id FROM user_sessions WHERE sid_hash = ?');
            $statement->execute([hash('sha256', $cookie, true)]);
            $legacyId = $statement->fetchColumn();
            if ($legacyId !== false) {
                $this->trackSessionId((int) $legacyId);
            }
        }
        if ($this->authUserIds !== []) {
            $placeholders = implode(',', array_fill(0, count($this->authUserIds), '?'));
            $statement = $this->pdo->prepare("SELECT id FROM user_sessions WHERE user_id IN ({$placeholders})");
            $statement->execute($this->authUserIds);
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $this->trackSessionId((int) $id);
            }
        }
    }

    private function deleteLaravelSessions(): void
    {
        $ids = array_values(array_unique(array_filter(array_map(
            fn (string $cookie): ?string => $this->laravelSessionId($cookie),
            $this->issuedCookies,
        ))));
        if ($ids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $this->pdo->prepare("DELETE FROM sessions WHERE id IN ({$placeholders})")->execute($ids);
    }

    /** @return array<string,int> số dòng của mọi bảng trong DB verify */
    private function countAllTables(): array
    {
        $tables = $this->pdo->query(
            "SELECT table_name FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name"
        )->fetchAll(PDO::FETCH_COLUMN);
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = (int) $this->pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        }

        return $counts;
    }
}
