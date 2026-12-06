<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Models\User;
use App\Tests\Support\GoogleOAuthFake;
use Illuminate\Http\Client\Factory;
use Illuminate\Testing\TestResponse;

/** Route `/auth/google` và `/auth/google/callback` (Q21, plan Task 4). Google thay bằng `GoogleOAuthFake`. */
final class GoogleLoginControllerTest extends AuthTestCase
{
    private GoogleOAuthFake $google;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cinema.google' => [
            'client_id' => 'cid.apps.googleusercontent.com',
            'client_secret' => 'secret-1',
            'redirect_uri' => 'http://localhost:8080/auth/google/callback',
        ]]);
        $http = new Factory();
        $this->google = GoogleOAuthFake::attach($http);
        $this->app->instance(Factory::class, $http);
        $this->google->userinfo = [
            'sub' => 'g-' . bin2hex(random_bytes(8)),
            'email' => $this->email(),
            'email_verified' => true,
            'name' => 'Khách Google',
        ];
    }

    public function test_redirect_stores_state_and_sends_user_to_google(): void
    {
        $start = $this->newBrowser()->get('/auth/google');

        $start->assertStatus(302);
        $location = (string) $start->headers->get('Location');
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame($query['state'], $this->sessionData($start)['google_oauth']['state']);
        self::assertSame(43, strlen($query['state']));
    }

    public function test_routes_are_404_and_button_hidden_when_not_configured(): void
    {
        config(['cinema.google.client_secret' => '']);

        $this->newBrowser()->get('/auth/google')->assertNotFound();
        $this->newBrowser()->get('/auth/google/callback?state=a&code=b')->assertNotFound();
        $this->newBrowser()->get('/login')->assertOk()->assertDontSee('/auth/google', false);
        $this->newBrowser()->get('/register')->assertOk()->assertDontSee('/auth/google', false);
    }

    public function test_login_and_register_pages_show_button_with_return_path(): void
    {
        $this->newBrowser()->withHeader('Referer', url('/movies?slug=abc'))->get('/login')
            ->assertOk()->assertSee('href="/auth/google?return_to=%2Fmovies%3Fslug%3Dabc"', false)
            ->assertSee('Đăng nhập với Google');
        $this->newBrowser()->get('/register')->assertOk()->assertSee('href="/auth/google"', false);
    }

    public function test_signed_in_user_is_sent_home(): void
    {
        $session = $this->authenticated($this->createUser());

        $this->assertRedirectLocation($this->newBrowser($this->cookie($session))->get('/auth/google'), '/');
    }

    public function test_callback_success_logs_in_and_returns_to_safe_path(): void
    {
        $start = $this->newBrowser()->get('/auth/google?return_to=' . rawurlencode('/movies?id=3'));
        $done = $this->finishAt($start);

        $this->assertRedirectLocation($done, '/movies?id=3');
        $user = User::query()->where('google_sub', $this->google->userinfo['sub'])->firstOrFail();
        $this->newBrowser($this->cookie($done))->get('/__p4/auth/session')->assertExactJson(['user_id' => $user->id]);
        self::assertSame(
            'code-1',
            $this->google->requests[0]->data()['code'],
        );
    }

    public function test_callback_ignores_unsafe_return_path(): void
    {
        $start = $this->newBrowser()->get('/auth/google?return_to=' . rawurlencode('//evil.example/x'));

        $this->assertRedirectLocation($this->finishAt($start), '/');
    }

    public function test_callback_with_error_returns_to_login_with_message(): void
    {
        $start = $this->newBrowser()->get('/auth/google');
        $back = $this->newBrowser($this->cookie($start))->get('/auth/google/callback?error=access_denied&state=x');

        $this->assertLoginShows($back, 'Bạn đã hủy đăng nhập bằng Google.');
        self::assertCount(0, $this->google->requests);
    }

    public function test_callback_with_missing_or_wrong_state_is_rejected_without_http_call(): void
    {
        $start = $this->newBrowser()->get('/auth/google');
        $state = $this->sessionData($start)['google_oauth']['state'];

        $wrong = $this->newBrowser($this->cookie($start))->get('/auth/google/callback?state=wrong&code=code-1');
        $this->assertLoginShows($wrong, 'Phiên đăng nhập Google đã hết hạn, hãy thử lại.');

        // `state` dùng một lần: lần thử sai đã xóa nó, nên `state` đúng gửi sau cũng bị từ chối.
        $replay = $this->newBrowser($this->cookie($wrong))
            ->get('/auth/google/callback?state=' . rawurlencode($state) . '&code=code-1');
        $this->assertLoginShows($replay, 'Phiên đăng nhập Google đã hết hạn, hãy thử lại.');

        $fresh = $this->newBrowser()->get('/auth/google/callback?state=abc&code=code-1');
        $this->assertLoginShows($fresh, 'Phiên đăng nhập Google đã hết hạn, hãy thử lại.');
        self::assertCount(0, $this->google->requests);
    }

    public function test_callback_when_google_fails_shows_retry_message(): void
    {
        $this->google->failStatus = 500;

        $this->assertLoginShows($this->finishAt($this->newBrowser()->get('/auth/google')), 'Không kết nối được Google, hãy thử lại.');
    }

    public function test_callback_email_taken_shows_password_hint(): void
    {
        $existing = $this->createUser();
        $this->google->userinfo['email'] = $existing->email;

        $page = $this->assertLoginShows(
            $this->finishAt($this->newBrowser()->get('/auth/google')),
            'Email này đã đăng ký bằng mật khẩu. Hãy đăng nhập bằng mật khẩu.',
        );
        $page->assertSee('value="' . $existing->email . '"', false);
    }

    public function test_callback_unverified_email_is_refused(): void
    {
        $this->google->userinfo['email_verified'] = false;

        $this->assertLoginShows(
            $this->finishAt($this->newBrowser()->get('/auth/google')),
            'Email Google chưa được xác minh.',
        );
    }

    public function test_callback_locked_account_is_refused(): void
    {
        User::query()->create([
            'email' => $this->google->userinfo['email'],
            'password_hash' => null,
            'google_sub' => $this->google->userinfo['sub'],
            'full_name' => 'Khách Google',
            'status' => 'locked',
        ]);

        $this->assertLoginShows($this->finishAt($this->newBrowser()->get('/auth/google')), 'Tài khoản đã bị khoá.');
    }

    private function finishAt(TestResponse $start): TestResponse
    {
        $state = $this->sessionData($start)['google_oauth']['state'];

        return $this->newBrowser($this->cookie($start))
            ->get('/auth/google/callback?state=' . rawurlencode($state) . '&code=code-1');
    }

    /** Callback đưa về `/login`; trang đó hiện đúng thông báo một lần. */
    private function assertLoginShows(TestResponse $callback, string $message): TestResponse
    {
        $this->assertRedirectLocation($callback, '/login');
        $page = $this->newBrowser($this->cookie($callback))->get('/login')->assertOk()->assertSee($message);
        $this->newBrowser($this->cookie($page))->get('/login')->assertOk()->assertDontSee($message);

        return $page;
    }
}
