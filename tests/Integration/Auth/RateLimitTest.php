<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use App\Core\Database;
use App\Core\Request;
use App\Legacy\Models\AuthRateLimit;
use App\Legacy\Models\UserSession;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\TooManyRequestsException;
use App\Services\RateLimitService;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Integration test RateLimitService — chạy trên MySQL thật (cinema_booking_test).
 *
 * Chính sách repo: "Unit mock không là bằng chứng thay đổi DB" — quota, rollback,
 * caller transaction, concurrency chứng minh ở đây.
 *
 * Guard: ghi DB đi qua trait (assert SELECT DATABASE()).
 * Cleanup: chỉ xoá row test tự tạo, theo (action, scope, scope_key) đã track.
 */
final class RateLimitTest extends TestCase
{
    use AuthFixtureTrait;

    /** Quota nhỏ để test nhanh; logic y hệt config thật. */
    private const CONFIG = [
        'login'    => ['window_seconds' => 900, 'per_session' => 3, 'per_ip' => 5, 'per_email_ip' => 2],
        'register' => ['window_seconds' => 900, 'per_session' => 2, 'per_ip' => 3, 'per_email_ip' => 1],
    ];

    /** @var list<array{0:string,1:string,2:string}> [action, scope, scope_key] */
    private array $trackedRows = [];

    private Database $database;

    protected function setUp(): void
    {
        $this->initAuthPdo();
        $this->database = new Database(null, $this->authPdo());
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
            $where = implode(' OR ', $placeholders);
            $this->authPdo()->prepare("DELETE FROM auth_rate_limits WHERE {$where}")
                ->execute($params);
        }
        $this->trackedRows = [];
        $this->cleanupTracked();
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    private function service(array $overrides = []): RateLimitService
    {
        return new RateLimitService(
            $this->database,
            $overrides === [] ? self::CONFIG : $overrides
        );
    }

    /** @param array<string,string> $post */
    private function request(?string $ip = null, array $post = []): Request
    {
        $server = $ip !== null ? ['REMOTE_ADDR' => $ip] : [];
        return Request::forTest('POST', '/login', [], $post, $server);
    }

    private function createRealSession(): array
    {
        $sidHash = $this->makeSidHash();
        $expiresAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+1 hour');
        $model = new UserSession($this->database);
        $id = $model->create(
            null,
            $sidHash,
            json_encode(['csrf' => bin2hex(random_bytes(16))], JSON_THROW_ON_ERROR),
            $expiresAt
        );
        $this->trackSessionId($id);

        $stmt = $this->authPdo()->prepare('SELECT * FROM user_sessions WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'Tạo session không thành công');
        return $row;
    }

    private function track(string $action, string $scope, string $scopeKey): void
    {
        $tuple = [$action, $scope, $scopeKey];
        if (!in_array($tuple, $this->trackedRows, true)) {
            $this->trackedRows[] = $tuple;
        }
    }

    private function countIn(string $action, string $scope, string $scopeKey): int
    {
        $model = new AuthRateLimit($this->database);
        return $model->countIn($action, $scope, $scopeKey, $this->currentWindowStart());
    }

    private function currentWindowStart(): DateTimeImmutable
    {
        $raw = (string) $this->authPdo()
            ->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        $now = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $raw, new DateTimeZone('UTC'));
        $this->assertInstanceOf(DateTimeImmutable::class, $now);
        $unix = (int) $now->format('U');
        return (new DateTimeImmutable('@' . (intdiv($unix, 900) * 900)))
            ->setTimezone(new DateTimeZone('UTC'));
    }

    private static function uniqueIp(string $seed): string
    {
        // 198.51.100.0/24 — TEST-NET-2, sinh giá trị deterministic từ hash của $seed.
        $val = ((int) (crc32($seed) & 0xFF)) + 1;
        return "198.51.100.{$val}";
    }

    // =====================================================================
    // Threshold — quota bị chặn đúng ngưỡng
    // =====================================================================

    public function testLoginSessionScopeBlocksOnEleventhRequest(): void
    {
        $session = $this->createRealSession();
        $ip = self::uniqueIp('login_session_11');
        $this->track('login', 'session', (string) $session['id']);
        $this->track('login', 'ip', $ip);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 10, 'per_ip' => 50, 'per_email_ip' => 5],
        ]);
        $request = $this->request($ip);

        for ($i = 1; $i <= 10; $i++) {
            $service->check($request, 'login', $session);
        }
        $this->assertSame(10, $this->countIn('login', 'session', (string) $session['id']));

        try {
            $service->check($request, 'login', $session);
            $this->fail('Request thứ 11 phải bị chặn');
        } catch (TooManyRequestsException $e) {
            $this->assertSame(429, $e->statusCode());
            $this->assertGreaterThan(0, $e->retryAfter);
            $this->assertLessThanOrEqual(900, $e->retryAfter);
        }
    }

    public function testRegisterSessionScopeBlocksOnSixthRequest(): void
    {
        $session = $this->createRealSession();
        $ip = self::uniqueIp('register_session_6');
        $this->track('register', 'session', (string) $session['id']);
        $this->track('register', 'ip', $ip);

        $service = $this->service([
            'register' => ['window_seconds' => 900, 'per_session' => 5, 'per_ip' => 20, 'per_email_ip' => 3],
        ]);

        for ($i = 1; $i <= 5; $i++) {
            $service->check($this->request($ip), 'register', $session);
        }
        $this->assertSame(5, $this->countIn('register', 'session', (string) $session['id']));

        $this->expectException(TooManyRequestsException::class);
        $service->check($this->request($ip), 'register', $session);
    }

    public function testLoginEmailIpScopeBlocksOnSixthRequest(): void
    {
        $email = 'login.email.ip@example.com';
        $ip = self::uniqueIp('login_email_ip_6');
        $key = (string) RateLimitService::emailIpKey($email, $ip);
        $this->assertNotSame('', $key);
        $this->track('login', 'email_ip', $key);
        $this->track('login', 'ip', $ip);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 1000, 'per_ip' => 1000, 'per_email_ip' => 5],
        ]);
        $request = $this->request($ip, ['email' => $email]);

        for ($i = 1; $i <= 5; $i++) {
            $service->check($request, 'login', null);
        }
        $this->assertSame(5, $this->countIn('login', 'email_ip', $key));

        $this->expectException(TooManyRequestsException::class);
        $service->check($request, 'login', null);
    }

    public function testRegisterEmailIpScopeBlocksOnSecondRequest(): void
    {
        $email = 'register.email.ip@example.com';
        $ip = self::uniqueIp('register_email_ip_2');
        $key = (string) RateLimitService::emailIpKey($email, $ip);
        $this->track('register', 'email_ip', $key);
        $this->track('register', 'ip', $ip);

        $service = $this->service([
            'register' => ['window_seconds' => 900, 'per_session' => 1000, 'per_ip' => 1000, 'per_email_ip' => 1],
        ]);
        $request = $this->request($ip, ['email' => $email]);

        $service->check($request, 'register', null);

        $this->expectException(TooManyRequestsException::class);
        $service->check($request, 'register', null);
    }

    // =====================================================================
    // Action độc lập — login quota không ảnh hưởng register quota
    // =====================================================================

    public function testLoginAndRegisterIndependentBuckets(): void
    {
        $ip = self::uniqueIp('indep');
        $this->track('login', 'ip', $ip);
        $this->track('register', 'ip', $ip);

        $config = [
            'login'    => ['window_seconds' => 900, 'per_session' => 2, 'per_ip' => 2, 'per_email_ip' => 2],
            'register' => ['window_seconds' => 900, 'per_session' => 2, 'per_ip' => 2, 'per_email_ip' => 2],
        ];
        $service = $this->service($config);
        $request = $this->request($ip);

        $service->check($request, 'login', null);
        $service->check($request, 'login', null);
        $service->check($request, 'register', null);
        $service->check($request, 'register', null);

        $this->assertSame(2, $this->countIn('login', 'ip', $ip));
        $this->assertSame(2, $this->countIn('register', 'ip', $ip));

        // Login đã đầy
        try {
            $service->check($request, 'login', null);
            $this->fail('login lần 3 phải bị chặn');
        } catch (TooManyRequestsException) {
            // expected
        }
        // Register đã đầy
        $this->expectException(TooManyRequestsException::class);
        $service->check($request, 'register', null);
    }

    // =====================================================================
    // Session rotate giữ bucket
    // =====================================================================

    public function testSessionRotateKeepsBucket(): void
    {
        $session = $this->createRealSession();
        $id = (string) $session['id'];
        $ip = self::uniqueIp('rotate');
        $this->track('login', 'session', $id);
        $this->track('login', 'ip', $ip);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 5, 'per_ip' => 50, 'per_email_ip' => 5],
        ]);

        $service->check($this->request($ip), 'login', $session);

        // Rotate: sid_hash đổi, id giữ nguyên
        $rotated = $session;
        $rotated['sid_hash'] = hash('sha256', 'new_secret_' . bin2hex(random_bytes(8)));
        $service->check($this->request($ip), 'login', $rotated);

        $this->assertSame(2, $this->countIn('login', 'session', $id), 'Rotate không được reset bucket');
    }

    // =====================================================================
    // null session → skip session scope
    // =====================================================================

    public function testNullSessionRowSkipsSessionScope(): void
    {
        $ip = self::uniqueIp('null_session');
        $this->track('login', 'ip', $ip);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 1, 'per_ip' => 50, 'per_email_ip' => 5],
        ]);
        $request = $this->request($ip);

        // 20 lần → session scope bị skip → qua
        for ($i = 0; $i < 20; $i++) {
            $service->check($request, 'login', null);
        }

        $rows = (int) $this->authPdo()
            ->query("SELECT COUNT(*) FROM auth_rate_limits WHERE action='login' AND scope='session'")
            ->fetchColumn();
        $this->assertSame(0, $rows, 'Không có session scope nào được tạo khi session_row null');
    }

    // =====================================================================
    // Invalid / missing IP — bảo vệ không mất
    // =====================================================================

    public function testInvalidIpKeepsSessionAndEmailProtection(): void
    {
        $session = $this->createRealSession();
        $this->track('login', 'session', (string) $session['id']);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 2, 'per_ip' => 1, 'per_email_ip' => 1],
        ]);
        // REMOTE_ADDR = 'garbage' → skip IP + email_ip, session vẫn áp dụng
        $request = new Request(
            'POST', '/login', [], ['email' => 'x@example.com'],
            ['REMOTE_ADDR' => 'garbage'], []
        );

        $service->check($request, 'login', $session);
        $service->check($request, 'login', $session);
        $this->assertSame(2, $this->countIn('login', 'session', (string) $session['id']));

        $this->expectException(TooManyRequestsException::class);
        $service->check($request, 'login', $session);
    }

    public function testMissingRemoteAddrDoesNotWriteIpOrEmailIpRows(): void
    {
        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 100, 'per_email_ip' => 100],
        ]);
        // Không có REMOTE_ADDR
        $request = new Request('POST', '/login', [], ['email' => 'x@example.com'], [], []);

        $service->check($request, 'login', null);

        $rows = (int) $this->authPdo()
            ->query("SELECT COUNT(*) FROM auth_rate_limits WHERE action='login' AND scope IN ('ip','email_ip')")
            ->fetchColumn();
        $this->assertSame(0, $rows, 'Không ghi ip / email_ip scope khi thiếu IP');
    }

    public function testIpv4MappedIpv6SharesBucketWithIpv4(): void
    {
        $email = 'mapped.user@example.com';
        $ipv4 = '203.0.113.42';
        $key = (string) RateLimitService::emailIpKey($email, $ipv4);
        $this->track('login', 'email_ip', $key);
        $this->track('login', 'ip', $ipv4);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 100, 'per_email_ip' => 100],
        ]);

        $service->check($this->request($ipv4, ['email' => $email]), 'login', null);
        $service->check($this->request('::ffff:' . $ipv4, ['email' => $email]), 'login', null);

        $this->assertSame(2, $this->countIn('login', 'ip', $ipv4), 'IPv4 và IPv4-mapped phải cùng bucket');
        $this->assertSame(2, $this->countIn('login', 'email_ip', $key));
    }

    public function testNormalizedEmailVariantsShareEmailIpBucket(): void
    {
        $email = 'Mixed.Case@Example.COM';
        $ip = self::uniqueIp('email_norm');
        $key = (string) RateLimitService::emailIpKey($email, $ip);
        $this->track('login', 'email_ip', $key);
        $this->track('login', 'ip', $ip);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 100, 'per_email_ip' => 100],
        ]);

        $service->check($this->request($ip, ['email' => '  Mixed.Case@Example.COM  ']), 'login', null);
        $service->check($this->request($ip, ['email' => 'mixed.case@example.com']), 'login', null);

        $this->assertSame(2, $this->countIn('login', 'email_ip', $key));
    }

    // =====================================================================
    // Rollback toàn bộ khi scope sau chặn
    // =====================================================================

    public function testRollbackAllScopesWhenEmailIpBlocksAfterSessionAndIpIncrement(): void
    {
        $session = $this->createRealSession();
        $sessionId = (string) $session['id'];
        $email = 'rollback.user@example.com';
        $ip = self::uniqueIp('rollback');
        $key = (string) RateLimitService::emailIpKey($email, $ip);
        $this->track('login', 'session', $sessionId);
        $this->track('login', 'ip', $ip);
        $this->track('login', 'email_ip', $key);

        // email_ip chỉ cho 1 hit; session/ip rất cao
        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 100, 'per_email_ip' => 1],
        ]);
        $request = $this->request($ip, ['email' => $email]);

        // Request 1 ok, tất cả = 1
        $service->check($request, 'login', $session);
        $this->assertSame(1, $this->countIn('login', 'session', $sessionId));
        $this->assertSame(1, $this->countIn('login', 'ip', $ip));
        $this->assertSame(1, $this->countIn('login', 'email_ip', $key));

        // Request 2: email_ip chặn → rollback cả 3 scope
        try {
            $service->check($request, 'login', $session);
            $this->fail('Phải bị chặn bởi email_ip scope');
        } catch (TooManyRequestsException) {
            // expected
        }

        // Increment phía trước bị rollback → giữ nguyên giá trị 1
        $this->assertSame(1, $this->countIn('login', 'session', $sessionId), 'session scope rollback');
        $this->assertSame(1, $this->countIn('login', 'ip', $ip), 'ip scope rollback');
        $this->assertSame(1, $this->countIn('login', 'email_ip', $key), 'email_ip scope vẫn ở count = 1 (pre-block)');
    }

    public function testBlockedRequestDoesNotIncrementEarlierScope(): void
    {
        $ip = self::uniqueIp('blocked_no_increment');
        $this->track('login', 'ip', $ip);

        // per_ip = 1, session rất cao
        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 1, 'per_email_ip' => 100],
        ]);
        $session = $this->createRealSession();
        $this->track('login', 'session', (string) $session['id']);

        $service->check($this->request($ip), 'login', $session);
        $this->assertSame(1, $this->countIn('login', 'ip', $ip));

        try {
            $service->check($this->request($ip), 'login', $session);
            $this->fail('Phải bị chặn ở ip scope');
        } catch (TooManyRequestsException) {
            // expected
        }

        // Counter ip vẫn = 1 (không tăng thành 2 sau khi rollback)
        $this->assertSame(1, $this->countIn('login', 'ip', $ip));
    }

    // =====================================================================
    // Caller transaction không bị đụng
    // =====================================================================

    public function testRefusesWhenCallerHasOpenTransactionAndLeavesItOpen(): void
    {
        $ip = self::uniqueIp('caller_tx');
        $this->track('login', 'ip', $ip);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 100, 'per_email_ip' => 100],
        ]);
        $pdo = $this->authPdo();
        $pdo->beginTransaction();

        try {
            $service->check($this->request($ip), 'login', null);
            $this->fail('Phải từ chối khi caller đang giữ transaction');
        } catch (ServiceUnavailableException) {
            // expected
        }

        // Transaction caller PHẢI còn active (service không đụng)
        $this->assertTrue($pdo->inTransaction(), 'Transaction của caller không được đụng');

        $pdo->commit();
        $this->assertFalse($pdo->inTransaction());

        $rows = (int) $this->authPdo()
            ->query("SELECT COUNT(*) FROM auth_rate_limits WHERE action='login' AND scope='ip' AND scope_key='{$ip}'")
            ->fetchColumn();
        $this->assertSame(0, $rows, 'Không ghi khi caller giữ transaction');
    }

    public function testCallerTransactionWithUncommittedWriteSurvivesRateLimitRefusal(): void
    {
        $ip = self::uniqueIp('caller_uncommitted');
        $this->track('login', 'ip', $ip);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 100, 'per_email_ip' => 100],
        ]);

        $userId = $this->seedUserFixture('txn.survivor@example.com');
        $this->trackUserId($userId);

        $this->authPdo()->beginTransaction();
        $this->authPdo()->prepare('UPDATE users SET full_name = ? WHERE id = ?')
            ->execute(['Modified In Txn', $userId]);

        try {
            $service->check($this->request($ip), 'login', null);
            $this->fail('Phải từ chối');
        } catch (ServiceUnavailableException) {
            // expected
        }

        $this->authPdo()->rollBack();

        $stmt = $this->authPdo()->prepare('SELECT full_name FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $this->assertSame(
            'Test User',
            (string) $stmt->fetchColumn(),
            'Caller rollback có hiệu lực — service không commit thay caller'
        );
    }

    // =====================================================================
    // Storage lỗi → 503
    // =====================================================================

    public function testStorageFailureReturnsServiceUnavailableAndRollsBack(): void
    {
        // Fault injection ở TẦNG PDO — KHÔNG đụng DDL bảng thật.
        // `FailingPdo` cho phép `session` increment thành công, rồi ném
        // PDOException ở scope `ip`. Đây là storage hỏng giữa lúc
        // transaction đang mở — đúng tình huống 503 phải bảo vệ.
        $ip = self::uniqueIp('storage_fail');
        $email = 'sf@example.com';
        $emailIpKey = (string) RateLimitService::emailIpKey($email, $ip);
        $this->track('login', 'session', '1');
        $this->track('login', 'ip', $ip);
        $this->track('login', 'email_ip', $emailIpKey);

        $failing = new FailingPdo(
            $this->pdoDsn(),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        // LOCK_ORDER: session → ip → email_ip. Insert thứ 2 = scope `ip`,
        // sau khi scope `session` đã increment thật → kiểm tra rollback phủ cả.
        $failing->failOnNthInsert = 2;

        $database = new Database(null, $failing);
        $service = new RateLimitService($database, [
            'login' => ['window_seconds' => 900, 'per_session' => 10, 'per_ip' => 50, 'per_email_ip' => 5],
        ]);

        $before = $this->countRow('login', 'session', '1');

        try {
            $service->check(
                $this->request($ip, ['email' => $email]),
                'login',
                ['id' => 1]
            );
            $this->fail('Phải ném ServiceUnavailableException khi storage lỗi');
        } catch (ServiceUnavailableException $e) {
            $this->assertSame(503, $e->statusCode());
        }        // Scope `session` CHẮC CHẮN đã increment trước khi `ip` ném lỗi
        // (lock order: session → ip → email_ip). `insertCount` là 2 vì
        // counter tăng trước khi throw.
        $this->assertGreaterThanOrEqual(1, $failing->insertCount, 'scope `session` đã đi qua PDO wrapper');
        $this->assertTrue($failing->didFail, 'Fault injection phải thực sự kích hoạt');

        // Mọi increment của lần admission đó phải rollback — kể cả scope
        // `session` đã chạy trước khi `ip` ném lỗi.
        $this->assertSame(
            0,
            $this->countRow('login', 'session', '1'),
            'Increment của scope `session` phải bị rollback'
        );
        $this->assertFalse(
            $failing->inTransaction(),
            'Transaction của service phải được rollback khi ném 503'
        );
    }

    /**
     * Regression: fault injection KHÔNG được để lại schema lệch so với
     * migration 005. Lỗi cũ: test tạo bản sao bằng `CREATE TABLE ... AS SELECT`
     * rồi restore — `AS SELECT` không copy PK/AUTO_INCREMENT/index, nên
     * `uq_auth_rate_limits_window` biến mất, `ON DUPLICATE KEY UPDATE`
     * thành no-op và rate limit rơi thành pass-through.
     */
    public function testSuiteDoesNotAlterAuthRateLimitsSchema(): void
    {
        $expected = [
            'primary'                           => 1,
            'uq_auth_rate_limits_window'        => 4,
            'idx_auth_rate_limits_window_start' => 1,
        ];
        $actual = [];
        $stmt = $this->authPdo()->query(
            'SELECT LOWER(index_name) AS index_name, COUNT(*) AS cols
             FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = "auth_rate_limits"
             GROUP BY index_name'
        );
        foreach ($stmt->fetchAll() as $row) {
            $key = is_array($row) ? ($row['index_name'] ?? $row['INDEX_NAME'] ?? null) : null;
            if ($key === null || $key === '') {
                continue;
            }
            $cols = (int) (is_array($row) ? ($row['cols'] ?? $row['COLS'] ?? 0) : 0);
            $actual[$key] = $cols;
        }
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual, 'Schema index phải khớp migration 005');
    }

    // =====================================================================
    // Cleanup — không xoá bucket còn hiệu lực, lỗi không ảnh hưởng admission
    // =====================================================================

    /**
     * Lỗi cleanup SAU khi admission đã commit KHÔNG được biến thành 503.
     *
     * `RateLimitService::maybeCleanup()` chạy sau `$pdo->commit()` và nuốt
     * `\Throwable`. Test này ép `cleanupExpired()` ném PDOException rồi assert:
     * - `check()` không ném exception (admission thành công)
     * - quota đã commit (đọc lại qua connection chính)
     * - transaction đã kết thúc trước khi cleanup chạy
     *
     * Fault injection ở tầng PDO (FailingPdo) — KHÔNG đụng DDL bảng thật.
     *
     * Lưu ý: `maybeCleanup()` chỉ chạy khi `unix % 10 === 0` theo đồng hồ DB,
     * nên test phải chờ đúng mốc đó — tối đa ~10 giây.
     */
    public function testCleanupFailureAfterCommitDoesNotBecome503(): void
    {
        $this->awaitCleanupTrigger();

        $ip = self::uniqueIp('cleanup_fail');
        $this->track('login', 'ip', $ip);

        $failing = new FailingPdo(
            $this->pdoDsn(),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $failing->failOnDelete = true;

        $service = new RateLimitService(new Database(null, $failing), [
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 100, 'per_email_ip' => 100],
        ]);

        // Admission KHÔNG được ném exception dù cleanup lỗi.
        $service->check($this->request($ip), 'login', null);

        $this->assertTrue($failing->didFail, 'Fault injection phải thực sự kích hoạt ở cleanup');
        $this->assertFalse(
            $failing->inTransaction(),
            'Transaction phải đã kết thúc TRƯỚC khi cleanup chạy'
        );

        // Quota đã commit — đọc lại qua connection chính, không phải connection lỗi.
        $this->assertSame(
            1,
            $this->countIn('login', 'ip', $ip),
            'Quota đã commit phải còn nguyên sau khi cleanup lỗi'
        );
    }

    /**
     * Chờ tới mốc trigger của `maybeCleanup()`: giây DB có `unix % 10 === 0`
     * VÀ còn >= 500ms trong giây đó, để `check()` chắc chắn đọc được mốc này.
     *
     * Vòng poll KHÔNG gọi assertion (F1d D12) ⇒ tổng assertion không phụ thuộc thời gian chờ;
     * parse lỗi ⇒ fail ngay; tới mốc ⇒ đúng một assertion rồi return.
     */
    private function awaitCleanupTrigger(): void
    {
        $deadline = microtime(true) + 12;
        do {
            $raw = (string) $this->authPdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            $now = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $raw, new DateTimeZone('UTC'));
            if ($now === false) {
                $this->fail('UTC_TIMESTAMP(6) không parse được: ' . $raw);
            }
            $micro = (int) $now->format('u');
            if ((int) $now->format('U') % 10 === 0 && $micro < 500000) {
                $this->assertInstanceOf(DateTimeImmutable::class, $now);
                return;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        $this->fail('Không chờ được mốc cleanup trigger trong 12 giây');
    }

    public function testCleanupDoesNotDeleteActiveBuckets(): void
    {
        $ip = self::uniqueIp('cleanup_active');
        $this->track('login', 'ip', $ip);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 100, 'per_email_ip' => 100],
        ]);

        // Row cũ (hết hạn — 2 giờ trước) + sẽ tạo row mới
        $oldWindow = $this->currentWindowStart()->modify('-2 hours');
        $this->authPdo()->prepare(
            "INSERT INTO auth_rate_limits (action, scope, scope_key, window_start, count, created_at, updated_at)
             VALUES ('login', 'ip', ?, ?, 999, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute([$ip, $oldWindow->format('Y-m-d H:i:s.u')]);

        $service->check($this->request($ip), 'login', null);

        // Row hiện tại LUÔN còn (dù cleanup trigger hay không)
        $this->assertGreaterThanOrEqual(
            1,
            $this->countIn('login', 'ip', $ip),
            'Bucket còn hiệu lực KHÔNG được cleanup xoá'
        );
    }

    // =====================================================================
    // Window boundary & Retry-After
    // =====================================================================

    public function testRetryAfterIsPositiveSecondsUntilWindowEnd(): void
    {
        $ip = self::uniqueIp('retry_after');
        $this->track('login', 'ip', $ip);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 1, 'per_email_ip' => 100],
        ]);
        $request = $this->request($ip);

        // 2 requests: lần 1 ok (count=1, limit=1), lần 2 chặn (count=2 > 1)
        $service->check($request, 'login', null);

        try {
            $service->check($request, 'login', null);
            $this->fail('phải chặn');
        } catch (TooManyRequestsException $e) {
            $this->assertGreaterThan(0, $e->retryAfter);
            $this->assertLessThanOrEqual(900, $e->retryAfter);
            $this->assertSame(429, $e->statusCode());
            $this->assertSame(
                ['Retry-After' => (string) $e->retryAfter],
                $e->retryAfterHeaders()
            );
        }
    }

    public function testWindowStartAlignedToWindowSeconds(): void
    {
        $ip = self::uniqueIp('window_align');
        $this->track('login', 'ip', $ip);

        $service = $this->service([
            'login' => ['window_seconds' => 900, 'per_session' => 100, 'per_ip' => 100, 'per_email_ip' => 100],
        ]);
        $service->check($this->request($ip), 'login', null);

        $stmt = $this->authPdo()->prepare(
            "SELECT window_start FROM auth_rate_limits
             WHERE action='login' AND scope='ip' AND scope_key=?"
        );
        $stmt->execute([$ip]);
        $windowStr = (string) $stmt->fetchColumn();
        $this->assertNotSame('', $windowStr);

        $ts = strtotime($windowStr);
        $this->assertNotFalse($ts);
        $this->assertSame(0, $ts % 900, 'window_start phải căn theo window_seconds');
    }

    // =====================================================================
    // Concurrency THẬT — nhiều process PHP độc lập cùng ghi 1 bucket
    // =====================================================================

    public function testConcurrentWorkersNeverExceedQuota(): void
    {
        $ip = self::uniqueIp('concurrent');
        $this->track('login', 'ip', $ip);

        $quota = 5;
        $workers = 12;
        $counts = $this->runConcurrentWorkers($ip, $quota, $workers);

        $allowed = array_sum(array_map(fn($r) => $r['allowed'] ? 1 : 0, $counts));
        $blocked = $workers - $allowed;

        $this->assertSame(
            $quota,
            $allowed,
            "Đúng {$quota} request được phép, không vượt. Saw allowed={$allowed} blocked={$blocked}"
        );
        $this->assertSame(
            $workers - $quota,
            $blocked
        );
        $this->assertSame(
            $quota,
            $this->countIn('login', 'ip', $ip),
            'Counter cuối = quota (atomic upsert được chứng minh)'
        );
    }

    public function testConcurrentWorkersAllBlockedWhenQuotaIsOne(): void
    {
        $ip = self::uniqueIp('concurrent_blocked');
        $this->track('login', 'ip', $ip);

        $quota = 1;
        $workers = 6;
        $counts = $this->runConcurrentWorkers($ip, $quota, $workers);

        $allowed = array_sum(array_map(fn($r) => $r['allowed'] ? 1 : 0, $counts));

        $this->assertSame(1, $allowed, 'Chỉ 1 worker được phép dù cùng ghi race');
        $this->assertSame(1, $this->countIn('login', 'ip', $ip));
    }

    // =====================================================================
    // Concurrency helpers
    // =====================================================================

    /**
     * Chạy N process PHP song song qua barrier file.
     * Quy trình: tạo barrier file → start N process (đợi ở barrier) →
     * flip barrier → đợi process kết thúc → đọc kết quả.
     *
     * @return list<array{allowed:bool,error?:string}>
     */
    private function runConcurrentWorkers(string $scopeKey, int $quota, int $workerCount): array
    {
        $tmpDir = sys_get_temp_dir() . '/rate_limit_' . bin2hex(random_bytes(6));
        mkdir($tmpDir);
        $barrierFile = $tmpDir . '/barrier';
        file_put_contents($barrierFile, 'wait');

        $script = dirname(__DIR__, 2) . '/Support/rate_limit_worker.php';
        $this->assertFileExists($script, 'Worker script phải tồn tại');

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        $user = (string) (getenv('CINEMA_DB_USER') ?: 'cinema_app');
        $password = (string) (getenv('CINEMA_DB_PASSWORD') ?: '');

        $procs = [];
        $resultFiles = [];
        try {
            for ($i = 0; $i < $workerCount; $i++) {
                $resultFile = $tmpDir . '/worker_' . $i . '.json';
                $resultFiles[] = $resultFile;
                touch($resultFile);

                $cmd = [
                    PHP_BINARY,
                    $script,
                    $dsn,
                    $user,
                    $scopeKey,
                    (string) $quota,
                    $barrierFile,
                    $resultFile,
                ];
                $env = [
                    'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                    'HOME' => getenv('HOME') ?: '/tmp',
                    'CINEMA_DB_PASSWORD' => $password,
                    'RATE_LIMIT_WORKER_INDEX' => (string) $i,
                ];

                $pipes = [];
                $proc = proc_open(
                    $cmd,
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    null,
                    $env
                );
                $this->assertIsResource($proc, 'Không thể fork worker #' . $i);
                $procs[] = ['proc' => $proc, 'pipes' => $pipes];
            }

            // Đợi worker mở PDO + chờ barrier
            usleep(300_000);
            file_put_contents($barrierFile, 'go');

            // Đợi process kết thúc
            $deadline = microtime(true) + 30.0;
            foreach ($procs as $entry) {
                while (true) {
                    $status = proc_get_status($entry['proc']);
                    if (!$status['running']) {
                        break;
                    }
                    if (microtime(true) > $deadline) {
                        proc_terminate($entry['proc']);
                        $this->fail('Worker timeout');
                    }
                    usleep(20_000);
                }
                foreach ($entry['pipes'] as $p) {
                    if (is_resource($p)) {
                        fclose($p);
                    }
                }
                proc_close($entry['proc']);
            }

            // Đọc kết quả (file còn tồn tại)
            $results = [];
            foreach ($resultFiles as $f) {
                $raw = (string) file_get_contents($f);
                $data = json_decode($raw, true);
                if (!is_array($data)) {
                    $this->fail("Worker result không phải JSON: {$raw}");
                }
                $results[] = $data;
            }
            return $results;
        } finally {
            foreach ($resultFiles as $f) {
                @unlink($f);
            }
            @unlink($barrierFile);
            @rmdir($tmpDir);
        }
    }

    private function newPdo(): PDO
    {
        return new PDO(
            $this->pdoDsn(),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    private function pdoDsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
    }

    /** Đếm row bucket theo (action, scope, scope_key) + window hiện tại. */
    private function countRow(string $action, string $scope, string $scopeKey): int
    {
        $stmt = $this->authPdo()->prepare(
            'SELECT COUNT(*) FROM auth_rate_limits
             WHERE action = ? AND scope = ? AND scope_key = ? AND window_start = ?'
        );
        $stmt->execute([$action, $scope, $scopeKey, $this->currentWindowStart()->format('Y-m-d H:i:s.u')]);
        return (int) $stmt->fetchColumn();
    }
}

/**
 * FailingPdo — PDO bọc để fault injection ở TẦNG KẾT NỐI, không đụng DDL.
 *
 * `failOnNthInsert` là số thứ tự câu `INSERT INTO auth_rate_limits` sẽ ném
 * PDOException. `LOCK_ORDER` của RateLimitService là CỐ ĐỊNH
 * (session → ip → email_ip), nên insert thứ 2 luôn là scope `ip` — tức là
 * scope `session` đã increment thật trước khi lỗi xảy ra.
 *
 * `failOnDelete` làm `DELETE FROM auth_rate_limits` ném PDOException, dùng
 * để mô phỏng cleanup lỗi SAU khi admission đã commit.
 *
 * Nhờ vậy:
 * - KHÔNG CREATE/RENAME/DROP/ALTER bảng thật (lỗi của test cũ đã làm mất
 *   `uq_auth_rate_limits_window` và biến rate limit thành pass-through).
 * - Test chứng minh được rollback phủ cả increment đã chạy trước lúc lỗi.
 */
final class FailingPdo extends PDO
{
    /** Số thứ tự INSERT sẽ ném lỗi (0 = không ném). */
    public int $failOnNthInsert = 0;

    /** Câu DELETE FROM auth_rate_limits sẽ ném lỗi. */
    public bool $failOnDelete = false;

    /** Số câu INSERT INTO auth_rate_limits đã đi qua. */
    public int $insertCount = 0;

    /** Fault injection đã kích hoạt chưa. */
    public bool $didFail = false;

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if (str_contains($query, 'INSERT INTO auth_rate_limits')) {
            $this->insertCount++;
            if ($this->failOnNthInsert > 0 && $this->insertCount === $this->failOnNthInsert) {
                $this->didFail = true;
                throw new \PDOException('simulated storage failure');
            }
        }
        if ($this->failOnDelete && str_contains($query, 'DELETE FROM auth_rate_limits')) {
            $this->didFail = true;
            throw new \PDOException('simulated cleanup failure');
        }
        return parent::prepare($query, $options);
    }
}