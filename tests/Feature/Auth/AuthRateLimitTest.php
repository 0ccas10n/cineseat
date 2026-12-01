<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Services\AttemptLimiter;
use App\Services\Auth\ServiceUnavailableException;
use Illuminate\Database\QueryException;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuthRateLimitTest extends AuthTestCase
{
    public function test_login_throttle_by_email_and_ip(): void
    {
        $guest = $this->guest();
        $email = $this->email();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->attempt('login', $guest, $email)->assertUnprocessable();
        }

        $this->assertThrottled($this->attempt('login', $guest, $email));
        $this->attempt('login', $guest, $email, '192.0.2.20')->assertUnprocessable();
    }

    public function test_register_throttle_by_email_and_ip(): void
    {
        $guest = $this->guest();
        $email = $this->email();

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->attempt('register', $guest, $email)->assertUnprocessable();
        }

        $this->assertThrottled($this->attempt('register', $guest, $email));
    }

    #[DataProvider('sessionThresholds')]
    public function test_session_threshold(string $action, int $maxAttempts, bool $withVisitor): void
    {
        $guest = $this->guest($withVisitor);

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $this->attempt($action, $guest, $this->email())->assertUnprocessable();
        }

        $this->assertThrottled($this->attempt($action, $guest, $this->email()));
        $this->attempt($action, $this->guest($withVisitor), $this->email())->assertUnprocessable();
    }

    public static function sessionThresholds(): array
    {
        return [
            'login visitor' => ['login', 10, true],
            'login Laravel session' => ['login', 10, false],
            'register visitor' => ['register', 5, true],
            'register Laravel session' => ['register', 5, false],
        ];
    }

    #[DataProvider('ipThresholds')]
    public function test_ip_threshold(string $action, int $maxAttempts): void
    {
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $this->attempt($action, $this->guest(), $this->email())->assertUnprocessable();
        }

        $guest = $this->guest();
        $this->assertThrottled($this->attempt($action, $guest, $this->email()));
        $this->attempt($action, $guest, $this->email(), '192.0.2.20')->assertUnprocessable();
    }

    public static function ipThresholds(): array
    {
        return ['login' => ['login', 50], 'register' => ['register', 20]];
    }

    public function test_blocked_request_does_not_consume_other_scopes(): void
    {
        config([
            'cinema.app.rate_limit.login.per_session' => 1,
            'cinema.app.rate_limit.login.per_ip' => 1,
            'cinema.app.rate_limit.login.per_email_ip' => 1,
        ]);
        $this->attempt('login', $this->guest(), $this->email())->assertUnprocessable();

        $guest = $this->guest();
        $email = $this->email();
        $this->assertThrottled($this->attempt('login', $guest, $email));

        // Mở quota IP để kiểm tra cả bucket phiên lẫn email/IP qua cùng request.
        config(['cinema.app.rate_limit.login.per_ip' => 2]);
        $this->attempt('login', $guest, $email)->assertUnprocessable();
        $this->assertThrottled($this->attempt('login', $guest, $email));
    }

    public function test_login_and_register_have_independent_buckets(): void
    {
        foreach (['login', 'register'] as $action) {
            foreach (['per_session', 'per_ip', 'per_email_ip'] as $scope) {
                config(["cinema.app.rate_limit.$action.$scope" => 1]);
            }
        }

        $guest = $this->guest(withVisitor: true);
        $email = $this->email();

        $this->attempt('login', $guest, $email)->assertUnprocessable();
        $this->assertThrottled($this->attempt('login', $guest, $email));
        $this->attempt('register', $guest, $email)->assertUnprocessable();
        $this->assertThrottled($this->attempt('register', $guest, $email));
    }

    public function test_login_rotation_preserves_visitor_bucket(): void
    {
        config(['cinema.app.rate_limit.login.per_session' => 1]);
        $guest = $this->guest(withVisitor: true);
        $authenticated = $this->login($this->createUser(), $guest);

        self::assertNotSame($this->sessionId($guest), $this->sessionId($authenticated));
        $this->assertThrottled($this->attempt('login', $authenticated, $this->email()));
    }

    #[DataProvider('crossSessionBuckets')]
    public function test_login_rotation_preserves_ip_and_email_ip_buckets(string $scope): void
    {
        config(["cinema.app.rate_limit.login.$scope" => 2]);
        $user = $this->createUser();
        $guest = $this->guest(withVisitor: true);
        $this->attempt('login', $guest, $user->email)->assertUnprocessable();

        $authenticated = $this->login($user, $guest);
        self::assertNotSame($this->sessionId($guest), $this->sessionId($authenticated));

        $email = $scope === 'per_ip' ? $this->email() : $user->email;
        $fresh = $this->guest();
        $this->assertThrottled($this->attempt('login', $fresh, $email));
        $this->attempt('login', $fresh, $email, '192.0.2.20')->assertUnprocessable();
    }

    public static function crossSessionBuckets(): array
    {
        return ['ip' => ['per_ip'], 'email_ip' => ['per_email_ip']];
    }

    public function test_normalized_email_variants_share_email_ip_bucket(): void
    {
        config(['cinema.app.rate_limit.login.per_email_ip' => 2]);
        $guest = $this->guest();
        $email = $this->email();

        $this->attempt('login', $guest, ' ' . strtoupper($email) . ' ')->assertUnprocessable();
        $this->attempt('login', $guest, strtoupper($email))->assertUnprocessable();
        $this->assertThrottled($this->attempt('login', $guest, $email));
        $this->attempt('login', $guest, $this->email())->assertUnprocessable();
    }

    /** A-02: route Laravel và route cũ chuẩn hóa IP chung một chỗ, IPv6 viết đủ hay rút gọn cùng một bucket. */
    public function test_ipv6_spellings_share_ip_bucket(): void
    {
        $long = '2001:0db8:0000:0000:0000:0000:0000:0001';
        self::assertSame('2001:db8::1', AttemptLimiter::canonicalizeIp($long));

        config(['cinema.app.rate_limit.login.per_ip' => 1]);
        $this->attempt('login', $this->guest(), $this->email(), '2001:db8::1')->assertUnprocessable();
        $this->assertThrottled($this->attempt('login', $this->guest(), $this->email(), $long));
    }

    #[DataProvider('crossSessionBuckets')]
    public function test_ipv4_mapped_ipv6_shares_ip_buckets_with_ipv4(string $scope): void
    {
        config(["cinema.app.rate_limit.login.$scope" => 1]);
        // per_ip: mỗi lần một email mới; per_email_ip: giữ một email để chỉ bucket email/IP chặn.
        $email = $this->email();
        $next = fn (): string => $scope === 'per_ip' ? $this->email() : $email;

        $this->attempt('login', $this->guest(), $next(), '::ffff:192.0.2.30')->assertUnprocessable();
        $this->assertThrottled($this->attempt('login', $this->guest(), $next(), '192.0.2.30'));
        $this->attempt('login', $this->guest(), $next(), '192.0.2.31')->assertUnprocessable();
    }

    #[DataProvider('unusableRemoteAddrs')]
    public function test_unusable_remote_addr_skips_ip_buckets_but_keeps_session_bucket(string $remoteAddr): void
    {
        config([
            'cinema.app.rate_limit.login.per_session' => 1,
            'cinema.app.rate_limit.login.per_ip' => 1,
            'cinema.app.rate_limit.login.per_email_ip' => 1,
        ]);
        $guest = $this->guest();
        $email = $this->email();

        $this->attempt('login', $guest, $email, $remoteAddr)->assertUnprocessable();
        // Phiên khác, cùng email và REMOTE_ADDR vẫn qua: không có key ip/email_ip nào được ghi.
        $this->attempt('login', $this->guest(), $email, $remoteAddr)->assertUnprocessable();
        $this->assertThrottled($this->attempt('login', $guest, $email, $remoteAddr));
    }

    public static function unusableRemoteAddrs(): array
    {
        // newBrowser() luôn đặt REMOTE_ADDR, nên chuỗi rỗng đại diện cho ca thiếu.
        return ['rác' => ['garbage'], 'rỗng' => [''], 'kèm port' => ['192.0.2.30:8080']];
    }

    public function test_csrf_rejection_does_not_consume_quota(): void
    {
        config([
            'cinema.app.rate_limit.login.per_session' => 1,
            'cinema.app.rate_limit.login.per_ip' => 1,
            'cinema.app.rate_limit.login.per_email_ip' => 1,
        ]);
        $guest = $this->guest();
        $email = $this->email();
        $form = ['email' => $email, 'password' => 'WrongPassword?'];

        $this->newBrowser($this->cookie($guest))->post('/login', $form)
            ->assertForbidden()->assertContent('CSRF token không hợp lệ.');
        $this->newBrowser($this->cookie($guest))->post('/login', $form + ['_token' => 'wrong'])
            ->assertForbidden()->assertContent('CSRF token không hợp lệ.');
        $this->attempt('login', $guest, $email)->assertUnprocessable();
        $this->assertThrottled($this->attempt('login', $guest, $email));
        $this->newBrowser($this->cookie($guest))->post('/login', $form)
            ->assertForbidden()->assertContent('CSRF token không hợp lệ.');
    }

    public function test_cache_storage_failure_returns_503(): void
    {
        $guest = $this->guest();
        $form = $this->registration();
        $failed = false;
        $privateDetail = 'cache-private-' . bin2hex(random_bytes(8));

        // Chỉ giả lỗi query của cache; session và transaction kiểm thử vẫn dùng PDO đã xác minh.
        $this->connection->beforeExecuting(static function (string $sql, array $bindings) use (
            &$failed,
            $privateDetail,
        ): void {
            if (preg_match('/\b(?:from|into|update)\s+[\x60"]?cache[\x60"]?(?=\s|$)/i', $sql) === 1) {
                $failed = true;
                throw new QueryException('mysql', $sql, $bindings, new PDOException($privateDetail));
            }
        });

        // Reporter của ứng dụng dùng error_log(), nên thu log thực vào file tạm riêng.
        $logFile = tempnam(sys_get_temp_dir(), 'p4-auth-cache-');
        self::assertIsString($logFile);
        try {
            $previousErrorLog = ini_set('error_log', $logFile);
            self::assertIsString($previousErrorLog);
            try {
                $response = $this->submit('/register', $guest, $form);
                $log = file_get_contents($logFile);
            } finally {
                ini_set('error_log', $previousErrorLog);
            }
        } finally {
            unlink($logFile);
        }

        $response
            ->assertServiceUnavailable()
            ->assertExactJson(['error' => 'service_unavailable', 'message' => 'Rate limit service unavailable']);
        self::assertTrue($failed, 'Ca 503 phải đi qua cache database.');
        $this->assertDatabaseMissing('users', ['email' => $form['email']], 'mysql');
        self::assertIsString($log);
        self::assertSame(1, substr_count($log, '[http] storage failure:'), 'Cache 503 phải được báo đúng một lần.');
        self::assertStringContainsString('class=' . ServiceUnavailableException::class, $log);
        self::assertStringNotContainsString($privateDetail, $log);
        self::assertStringNotContainsString($form['email'], $log);
        self::assertStringNotContainsString('SQL:', $log);
    }

    public function test_retry_after_tracks_cache_window_and_quota_expires(): void
    {
        config(['cinema.app.rate_limit.login.per_email_ip' => 1]);
        $guest = $this->guest();
        $email = $this->email();

        $this->freezeSecond();
        try {
            $this->attempt('login', $guest, $email)->assertUnprocessable();
            self::assertSame(900, $this->assertThrottled($this->attempt('login', $guest, $email)));

            $this->travel(300)->seconds();
            self::assertSame(600, $this->assertThrottled($this->attempt('login', $guest, $email)));

            $this->travel(601)->seconds();
            $this->attempt('login', $guest, $email)->assertUnprocessable();
        } finally {
            $this->travelBack();
        }
    }

    private function attempt(string $action, TestResponse $session, string $email, ?string $ip = null): TestResponse
    {
        $input = $action === 'login'
            ? ['email' => $email, 'password' => 'WrongPassword?']
            : array_replace($this->registration($email), ['full_name' => '']);

        return $this->submit('/' . $action, $session, $input, $ip);
    }

    private function assertThrottled(TestResponse $response): int
    {
        $response->assertTooManyRequests();
        $retryAfter = $response->json('retry_after');
        self::assertIsInt($retryAfter);
        self::assertGreaterThan(0, $retryAfter);
        $response->assertExactJson(['error' => 'too_many_requests', 'retry_after' => $retryAfter])
            ->assertHeader('Retry-After', (string) $retryAfter);

        return $retryAfter;
    }
}
