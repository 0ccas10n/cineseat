<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Models\Role;
use App\Models\UserSession;
use App\Services\VisitorService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuthControllerIntegrationTest extends AuthTestCase
{
    public function testValidCookieReusesRowAndSendsNoSetCookie(): void
    {
        $guest = $this->guest(withVisitor: true);

        $form = $this->newBrowser($this->cookie($guest))->get('/login')->assertOk();

        self::assertSame($this->sessionId($guest), $this->sessionId($form));
        self::assertSame($guest->json('visitor_id'), $this->sessionData($form)[VisitorService::SESSION_KEY]);
    }

    public function testUnresolvableCookieDoesNotCreateGuestOnPost(): void
    {
        $before = UserSession::count();

        $this->assertCsrfRejected($this->newBrowser('invalid-cookie')->post('/login', ['email' => $this->email()]));

        self::assertSame($before, UserSession::count());
    }

    public function testGetFormWithoutCookieCreatesGuestAndSetsCookie(): void
    {
        $before = UserSession::count();

        $form = $this->newBrowser()->get('/login')->assertOk();

        self::assertSame($before, UserSession::count());
        self::assertArrayNotHasKey(VisitorService::SESSION_KEY, $this->sessionData($form));
        $form->assertSee($this->csrf($form));
    }

    public function testLookupStorageFailureReturns503WithoutCreatingGuest(): void
    {
        $guest = $this->guest();
        $this->assertStorageFailure('sessions', fn () => $this->newBrowser($this->cookie($guest))->get('/login'));
    }

    public function testHomeAndHealthDoNotTouchSessionTable(): void
    {
        $before = UserSession::count();
        $sessions = $this->connection->table('sessions');
        $beforeLaravel = $sessions->count();

        $this->newBrowser()->get('/')->assertOk();
        $afterHome = $sessions->count();

        $this->newBrowser()->get('/health')->assertOk()->assertCookieMissing(self::COOKIE);
        self::assertSame($before, UserSession::count());
        self::assertSame($afterHome, $sessions->count());
        // Trang chủ còn qua bridge ở P4 Task 2, sau khi vào web group sẽ có tối đa một hàng mới.
        self::assertContains($afterHome - $beforeLaravel, [0, 1]);
    }

    public function testRefreshPushesIdleExpiryToNowPlus24h(): void
    {
        $guest = $this->guest(withVisitor: true);
        $id = $this->sessionId($guest);
        $sessions = $this->connection->table('sessions');
        $last = CarbonImmutable::now('UTC')->subHours(23)->timestamp;
        $sessions->where('id', $id)->update(['last_activity' => $last]);

        $form = $this->newBrowser($this->cookie($guest))->get('/login')->assertOk();

        self::assertSame($id, $this->sessionId($form));
        self::assertSame(1440, config('session.lifetime'));
        self::assertEqualsWithDelta(
            CarbonImmutable::now('UTC')->timestamp,
            (int) $sessions->where('id', $id)->value('last_activity'),
            5,
        );
    }

    public function testRefreshSlidesWithEachCallNotAnchoredToLogin(): void
    {
        $guest = $this->guest(withVisitor: true);
        $sessions = $this->connection->table('sessions');
        $id = $this->sessionId($guest);

        try {
            $start = CarbonImmutable::now('UTC')->startOfSecond();
            $this->travelTo($start);
            $first = $this->newBrowser($this->cookie($guest))->get('/login')->assertOk();
            self::assertSame($start->timestamp, (int) $sessions->where('id', $id)->value('last_activity'));

            $later = $start->addMinutes(15);
            $this->travelTo($later);
            $second = $this->newBrowser($this->cookie($first))->get('/login')->assertOk();
            self::assertSame($id, $this->sessionId($second));
            self::assertSame($later->timestamp, (int) $sessions->where('id', $id)->value('last_activity'));
        } finally {
            $this->travelBack();
        }
    }

    public function testRefreshRefusedWhenAbsoluteDeadlinePassedKeepsExpiryUnchanged(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $oldId = $this->sessionId($authenticated);
        $oldCookie = $this->cookie($authenticated);
        $oldToken = $this->csrf($authenticated);
        $visitor = UserSession::findOrFail($this->sessionData($authenticated)[VisitorService::SESSION_KEY]);

        try {
            // Cả hai hạn idle vẫn còn để chỉ thời hạn đăng nhập tuyệt đối làm phiên hết hiệu lực.
            $next = CarbonImmutable::now('UTC')->addDays(8);
            $this->connection->table('sessions')->where('id', $oldId)
                ->update(['last_activity' => $next->subHour()->timestamp]);
            $this->travelTo($next);
            $visitor->fill(['expires_at' => $next->addDay()->subSeconds(30)])->save();
            $expiry = $visitor->getRawOriginal('expires_at');

            $this->newBrowser($oldCookie)->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
            $this->assertCsrfRejected($this->newBrowser($oldCookie)->post('/login', ['_token' => $oldToken]));
            self::assertSame($expiry, $visitor->refresh()->getRawOriginal('expires_at'));
        } finally {
            $this->travelBack();
        }
    }

    public function testRefreshKeepsAuthStartedAtWhenStillValid(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $marker = $this->sessionData($authenticated)[VisitorService::AUTH_STARTED_AT];

        $response = $this->assertRedirectLocation($this->newBrowser($this->cookie($authenticated))->get('/login'), '/');

        self::assertSame($marker, $this->sessionData($response)[VisitorService::AUTH_STARTED_AT]);
    }

    #[DataProvider('invalidVisitorStates')]
    public function testRefreshRefusedForRevokedOrExpiredVisitorWithoutResurrection(bool $revoked): void
    {
        $guest = $this->guest(withVisitor: true);
        $visitor = UserSession::findOrFail($guest->json('visitor_id'));
        $now = CarbonImmutable::now('UTC');
        $visitor->fill($revoked ? ['revoked_at' => $now] : ['expires_at' => $now->subMinute()])->save();
        $expiry = $visitor->refresh()->getRawOriginal('expires_at');
        $token = $this->csrf($guest);

        $response = $this->newBrowser($this->cookie($guest))->get('/__p4/auth/session')
            ->assertOk()
            ->assertExactJson(['user_id' => null]);
        self::assertSame($this->sessionId($guest), $this->sessionId($response));
        self::assertSame($token, $this->csrf($response));
        self::assertArrayNotHasKey(VisitorService::SESSION_KEY, $this->sessionData($response));

        self::assertSame($expiry, $visitor->refresh()->getRawOriginal('expires_at'));
        $replacement = $this->newBrowser($this->cookie($response))->get('/__p4/auth/visitor')->assertOk();
        $replacement->assertJsonPath('user_id', null);
        $newVisitorId = $replacement->json('visitor_id');
        self::assertIsInt($newVisitorId);
        self::assertNotSame($visitor->id, $newVisitorId);
        self::assertNull(UserSession::findOrFail($newVisitorId)->user_id);
    }

    /** @return array<string, array{bool}> */
    public static function invalidVisitorStates(): array
    {
        return ['revoked' => [true], 'expired' => [false]];
    }

    public function testLaravelIdleExpiredSessionRejectsCsrfEvenWhenVisitorIsValid(): void
    {
        $guest = $this->guest(withVisitor: true);
        $visitor = UserSession::findOrFail($guest->json('visitor_id'));
        $expiry = $visitor->getRawOriginal('expires_at');
        $input = ['_token' => $this->csrf($guest)];
        $this->connection->table('sessions')->where('id', $this->sessionId($guest))
            ->update(['last_activity' => CarbonImmutable::now('UTC')->subHours(25)->timestamp]);

        $this->assertCsrfRejected($this->newBrowser($this->cookie($guest))->post('/login', $input));
        self::assertSame($expiry, $visitor->refresh()->getRawOriginal('expires_at'));
        $replacement = $this->newBrowser($this->cookie($guest))->get('/__p4/auth/visitor')->assertOk();
        self::assertNotSame($visitor->id, $replacement->json('visitor_id'));
    }

    public function testRefreshRefusedWhenExpectedSidHashWrongKeepsCasGuard(): void
    {
        $guest = $this->guest(withVisitor: true);
        $visitor = UserSession::findOrFail($guest->json('visitor_id'));
        $oldCookie = $this->cookie($guest);
        $oldToken = $this->csrf($guest);
        $user = $this->createUser();
        $this->login($user, $guest);
        $expiry = $visitor->refresh()->getRawOriginal('expires_at');

        $this->assertCsrfRejected($this->newBrowser($oldCookie)->post('/login', [
            '_token' => $oldToken,
            'email' => $user->email,
            'password' => self::PASSWORD,
        ]));

        self::assertSame($expiry, $visitor->refresh()->getRawOriginal('expires_at'));
        self::assertSame($user->id, $visitor->user_id);
        $this->newBrowser($oldCookie)->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
    }

    public function testPostWithoutCsrfTokenReturns403AndDoesNotTouchRateLimit(): void
    {
        $guest = $this->guest(withVisitor: true);
        $email = $this->email();

        $this->assertCsrfRejected($this->newBrowser($this->cookie($guest))->post('/login', ['email' => $email]));

        self::assertSame(0, RateLimiter::attempts('login:session:' . $guest->json('visitor_id')));
        self::assertSame(0, RateLimiter::attempts('login:ip:' . $this->ip));
        self::assertSame(0, RateLimiter::attempts('login:email_ip:' . hash('sha256', $email) . ':' . $this->ip));
    }

    public function testPostWithWrongCsrfTokenReturns403(): void
    {
        $guest = $this->guest(withVisitor: true);

        $this->assertCsrfRejected($this->newBrowser($this->cookie($guest))->post('/login', ['_token' => 'wrong']));

        self::assertSame(0, RateLimiter::attempts('login:session:' . $guest->json('visitor_id')));
    }

    public function testPostWithValidCsrfTokenPassesAndHeaderTokenAlsoWorks(): void
    {
        $guest = $this->guest(withVisitor: true);
        $user = $this->createUser();

        $response = $this->newBrowser($this->cookie($guest))->post(
            '/login',
            ['email' => $user->email, 'password' => self::PASSWORD],
            ['X-CSRF-Token' => $this->csrf($guest)],
        );
        $this->assertRedirectLocation($response, '/');

        self::assertSame(1, RateLimiter::attempts('login:session:' . $guest->json('visitor_id')));
    }

    public function testGetDoesNotRequireCsrfToken(): void
    {
        $this->newBrowser()->get('/register')->assertOk()->assertSee('name="_token"', false);
    }

    public function testPostWithMissingSessionReturns403WithoutCreatingGuest(): void
    {
        $before = UserSession::count();

        $this->assertCsrfRejected($this->newBrowser()->post('/logout', ['_token' => str_repeat('c', 32)]));

        self::assertSame($before, UserSession::count());
    }

    public function testExceededEmailIpQuotaReturns429WithRetryAfter(): void
    {
        config(['cinema.app.rate_limit.login.per_email_ip' => 1]);
        $guest = $this->guest();
        $input = ['email' => $this->email(), 'password' => 'WrongPassword?'];

        $this->submit('/login', $guest, $input)->assertUnprocessable();
        $limited = $this->submit('/login', $guest, $input)->assertTooManyRequests();
        $seconds = $limited->json('retry_after');
        self::assertIsInt($seconds);
        self::assertGreaterThan(0, $seconds);
        $limited->assertHeader('Retry-After', (string) $seconds)
            ->assertExactJson(['error' => 'too_many_requests', 'retry_after' => $seconds]);
    }

    public function testCsrfFailureWinsOverRateLimitQuota(): void
    {
        config(['cinema.app.rate_limit.login.per_email_ip' => 1]);
        $guest = $this->guest();
        $input = ['email' => $this->email(), 'password' => 'WrongPassword?'];
        $this->submit('/login', $guest, $input)->assertUnprocessable();
        $this->submit('/login', $guest, $input)->assertTooManyRequests();

        $this->assertCsrfRejected($this->newBrowser($this->cookie($guest))->post('/login', $input + ['_token' => 'wrong']));
    }

    public function testRateLimitRunsBeforePasswordVerification(): void
    {
        config(['cinema.app.rate_limit.login.per_email_ip' => 2]);
        $guest = $this->guest();
        $user = $this->createUser();
        $lookups = 0;
        $this->countCredentialLookups($lookups, $user->email);
        $input = ['email' => $user->email, 'password' => 'WrongPassword?'];

        $this->submit('/login', $guest, $input)->assertUnprocessable();
        $this->submit('/login', $guest, $input)->assertUnprocessable();
        $this->submit('/login', $guest, $input)->assertTooManyRequests();

        self::assertSame(2, $lookups);
    }

    public function testGetLoginFormRendersCsrfToken(): void
    {
        $form = $this->newBrowser()->get('/login')->assertOk();

        $form->assertSee('name="_token"', false)
            ->assertSee('name="email"', false)
            ->assertSee($this->csrf($form));
    }

    public function testFailedLoginKeepsSessionIdSecretCsrfAndUserId(): void
    {
        $guest = $this->guest(withVisitor: true);
        $user = $this->createUser();

        $response = $this->submit('/login', $guest, ['email' => $user->email, 'password' => 'WrongPassword?'])
            ->assertUnprocessable()
            ->assertSeeText('Email hoặc mật khẩu không đúng.');

        self::assertSame($this->sessionId($guest), $this->sessionId($response));
        self::assertSame($this->csrf($guest), $this->csrf($response));
        $visitor = $guest->json('visitor_id');
        self::assertSame($visitor, $this->sessionData($response)[VisitorService::SESSION_KEY]);
        self::assertNull(UserSession::findOrFail($visitor)->user_id);
        $this->newBrowser($this->cookie($guest))->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
    }

    public function testSuccessfulLoginRotatesKeepingSessionIdAndSetsCookie(): void
    {
        $guest = $this->guest(withVisitor: true);
        $user = $this->createUser();

        $response = $this->login($user, $guest);

        self::assertNotSame($this->sessionId($guest), $this->sessionId($response));
        $visitor = $guest->json('visitor_id');
        self::assertSame($visitor, $this->sessionData($response)[VisitorService::SESSION_KEY]);
        self::assertSame($user->id, UserSession::findOrFail($visitor)->user_id);
    }

    public function testAlreadyAuthenticatedLoginReturns409AndGetRedirects(): void
    {
        $user = $this->createUser();
        $authenticated = $this->authenticated($user);

        $this->assertRedirectLocation($this->newBrowser($this->cookie($authenticated))->get('/login'), '/');
        $this->submit('/login', $authenticated, ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertConflict()->assertSeeText('Bạn đã đăng nhập.');
    }

    public function testAuthenticatedLoginWithWrongPasswordStillReturns409NoUserLookup(): void
    {
        $user = $this->createUser();
        $authenticated = $this->authenticated($user);
        $lookups = 0;
        $this->countCredentialLookups($lookups, $user->email);

        $this->submit('/login', $authenticated, ['email' => $user->email, 'password' => 'WrongPassword?'])
            ->assertConflict()
            ->assertSeeText('Bạn đã đăng nhập.');

        self::assertSame(0, $lookups);
    }

    public function testLockedAccountReturns423(): void
    {
        $user = $this->createUser('locked');

        $this->submit('/login', $this->guest(), ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(423)->assertSeeText('Tài khoản đã bị khoá.');
    }

    public function testDuplicateEmailRegisterReturns409(): void
    {
        $user = $this->createUser();

        $this->submit('/register', $this->guest(), $this->registration($user->email))
            ->assertConflict()->assertSeeText('Email đã được sử dụng.');
    }

    /** Lỗi của một ô nằm cạnh đúng ô đó và được trình đọc màn hình đọc cùng ô; lỗi chung không đánh dấu ô nào. */
    public function testFieldErrorIsBoundToItsInput(): void
    {
        $invalid = ['password' => 'ngan'] + $this->registration();

        $this->submit('/register', $this->guest(), $invalid)->assertUnprocessable()
            ->assertSee('class="form-control is-invalid" id="password"', false)
            ->assertSee('aria-describedby="password-help password-error"', false)
            ->assertSee('<div class="invalid-feedback" id="password-error" role="alert">', false)
            ->assertDontSee('id="email-error"', false);
        $this->submit('/register', $this->guest(), $this->registration($this->createUser()->email))->assertConflict()
            ->assertSee('<div class="invalid-feedback" id="email-error" role="alert">', false);
        $this->submit('/login', $this->guest(), ['email' => $this->email(), 'password' => 'WrongPassword?'])
            ->assertUnprocessable()
            ->assertSee('<div class="alert alert-danger" role="alert">', false)
            ->assertDontSee('is-invalid', false);
        // Thiếu mật khẩu: thông báo chung, không đánh dấu nhầm ô email.
        $this->submit('/login', $this->guest(), ['email' => $this->email(), 'password' => ''])
            ->assertUnprocessable()
            ->assertSee('<div class="alert alert-danger" role="alert">', false)
            ->assertDontSee('is-invalid', false);
    }

    /** QA-02: số điện thoại sai định dạng bị chặn và báo ngay cạnh ô SĐT, không tạo tài khoản. */
    public function testMalformedPhoneIsRejectedOnItsField(): void
    {
        $form = ['phone' => 'xyz'] + $this->registration();

        $this->submit('/register', $this->guest(), $form)->assertUnprocessable()
            ->assertSee('<div class="invalid-feedback" id="phone-error" role="alert">', false)
            ->assertSeeText('Số điện thoại không hợp lệ');
        $this->assertDatabaseMissing('users', ['email' => $form['email']], 'mysql');
    }

    public function testSuccessfulRegisterRedirectsToLoginWithoutAuthSession(): void
    {
        Role::firstOrCreate(['code' => 'customer'], ['name' => 'Khách hàng']);
        $guest = $this->guest(withVisitor: true);
        $form = $this->registration();
        $this->assertDatabaseMissing('users', ['email' => $form['email']], 'mysql');

        $response = $this->assertRedirectLocation($this->submit('/register', $guest, $form), '/login');

        $this->assertDatabaseHas('users', ['email' => $form['email'], 'phone' => $form['phone']], 'mysql');
        self::assertSame($this->sessionId($guest), $this->sessionId($response));
        self::assertNull(UserSession::findOrFail($guest->json('visitor_id'))->user_id);
        $this->newBrowser($this->cookie($response))->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
    }

    public function testLogoutRevokesSessionAndClearsCookie(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $visitor = $this->sessionData($authenticated)[VisitorService::SESSION_KEY];

        $response = $this->assertRedirectLocation($this->submit('/logout', $authenticated), '/');

        self::assertNotSame($this->sessionId($authenticated), $this->sessionId($response));
        self::assertNotNull(UserSession::findOrFail($visitor)->revoked_at);
        $this->newBrowser($this->cookie($response))->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
    }

    public function testLogoutWithoutCookieIsIdempotent(): void
    {
        $before = UserSession::count();

        $this->assertCsrfRejected($this->newBrowser()->post('/logout'));
        $this->assertCsrfRejected($this->newBrowser()->post('/logout'));

        self::assertSame($before, UserSession::count());
    }

    public function testClearCookieBeatsPreviouslyCachedSecret(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $old = $this->sessionId($authenticated);

        $response = $this->assertRedirectLocation($this->submit('/logout', $authenticated), '/');

        self::assertNotSame($old, $this->sessionId($response));
        self::assertFalse($this->connection->table('sessions')->where('id', $old)->exists());
        $this->newBrowser($this->cookie($authenticated))->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
    }

    public function testRegisterWhenAuthenticatedReturns409WithoutCreatingUser(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $form = $this->registration();

        $this->assertRedirectLocation($this->newBrowser($this->cookie($authenticated))->get('/register'), '/');
        $this->submit('/register', $authenticated, $form)->assertConflict()->assertSeeText('Bạn đã đăng nhập.');

        $this->assertDatabaseMissing('users', ['email' => $form['email']], 'mysql');
    }

    public function testStorageFailureDuringSessionChainReturns503WithoutLeakingDetail(): void
    {
        $guest = $this->guest(withVisitor: true);
        $user = $this->createUser();

        $this->assertStorageFailure('user_sessions', fn () => $this->submit(
            '/login',
            $guest,
            ['email' => $user->email, 'password' => self::PASSWORD],
        ));
    }

    public function testDynamicValuesAreHtmlEscaped(): void
    {
        $response = $this->newBrowser()->post('/register', [
            'email' => '<script>alert(1)</script>@@example.com',
            'password' => self::PASSWORD,
            'full_name' => '<script>alert(2)</script>',
        ]);

        $this->assertCsrfRejected($response);
        $response->assertDontSee('<script>', false);
    }

    public function testRenderedFormEscapesEmailOnValidationError(): void
    {
        $response = $this->submit('/login', $this->guest(), [
            'email' => '<script>alert(1)</script>@example.com',
            'password' => 'WrongPassword?',
        ]);

        $response->assertUnprocessable()->assertHeaderMissing('Location')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;', false);
    }

    private function assertCsrfRejected(TestResponse $response): void
    {
        $response->assertForbidden()->assertContent('CSRF token không hợp lệ.');
    }

    private function countCredentialLookups(int &$count, string $email): void
    {
        $this->connection->beforeExecuting(static function (string $sql, array $bindings) use (&$count, $email): void {
            if (preg_match('/\bfrom\s+[\x60"]?users[\x60"]?(?=\s|$)/i', $sql) && in_array($email, $bindings, true)) {
                $count++;
            }
        });
    }

    private function assertStorageFailure(string $table, callable $request): void
    {
        $before = UserSession::count();
        $failed = false;
        $this->connection->beforeExecuting(static function (string $sql, array $bindings) use ($table, &$failed): void {
            if (!$failed && preg_match('/\bfrom\s+[\x60"]?' . $table . '[\x60"]?(?=\s|$)/i', $sql) === 1) {
                $failed = true;
                throw new QueryException('mysql', $sql, $bindings, new PDOException('simulated private diagnostic'));
            }
        });

        $request()->assertServiceUnavailable()->assertDontSee('simulated private diagnostic')->assertDontSee('SQLSTATE');
        self::assertTrue($failed, 'Request phải chạm đúng tầng storage được giả lỗi.');
        self::assertSame($before, UserSession::count());
    }
}
