<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Models\User;
use App\Models\UserSession;
use App\Services\Auth\AccountLockedException;
use App\Services\Auth\AuthException;
use App\Services\Auth\GoogleEmailTakenException;
use App\Services\Auth\GoogleIdentity;
use App\Services\Auth\InvalidCredentialsException;
use App\Services\Auth\ValidationException;
use App\Services\AuthService;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/** `AuthService::loginWithGoogle()` (Q21, plan Task 3): tìm/tạo user theo `sub` Google rồi mở phiên như đăng nhập thường. */
final class GoogleLoginServiceTest extends AuthTestCase
{
    private mixed $result = null;
    private ?AuthException $error = null;

    public function test_first_google_login_creates_verified_customer_without_password(): void
    {
        $sub = $this->sub();
        $email = $this->email();
        $guest = $this->guest(withVisitor: true);

        $response = $this->google($guest, new GoogleIdentity($sub, $email, true, 'Khách Google'))->assertNoContent();

        $user = User::query()->where('google_sub', $sub)->firstOrFail();
        self::assertSame($user->id, $this->result->id);
        self::assertSame($email, $user->email);
        self::assertSame('Khách Google', $user->full_name);
        self::assertNull($user->getRawOriginal('password_hash'));
        self::assertNotNull($user->email_verified_at);
        self::assertSame(['customer'], $user->roles()->pluck('code')->all());
        $this->newBrowser($this->cookie($response))->get('/__p4/auth/session')->assertExactJson(['user_id' => $user->id]);
    }

    public function test_blank_google_name_falls_back_to_email_local_part(): void
    {
        $sub = $this->sub();
        $email = 'ten-' . bin2hex(random_bytes(4)) . '@example.com';

        $this->google($this->guest(), new GoogleIdentity($sub, $email, true, ''))->assertNoContent();

        self::assertSame(strstr($email, '@', true), User::query()->where('google_sub', $sub)->value('full_name'));
    }

    public function test_second_google_login_reuses_user_even_if_google_email_changed(): void
    {
        $user = $this->googleUser();
        $before = User::query()->count();

        $this->google($this->guest(), new GoogleIdentity($user->google_sub, $this->email(), true, 'Tên mới'))
            ->assertNoContent();

        self::assertSame($user->id, $this->result->id);
        self::assertSame($before, User::query()->count());
        self::assertSame($user->email, $user->refresh()->email);
    }

    public function test_google_login_with_email_of_password_account_is_refused(): void
    {
        $existing = $this->createUser();
        $guest = $this->guest(withVisitor: true);

        $this->google($guest, new GoogleIdentity($this->sub(), $existing->email, true, 'X'))->assertStatus(409);

        self::assertInstanceOf(GoogleEmailTakenException::class, $this->error);
        self::assertNull($existing->refresh()->google_sub);
        self::assertNull(UserSession::findOrFail($guest->json('visitor_id'))->user_id);
    }

    public function test_unverified_google_email_is_refused(): void
    {
        $sub = $this->sub();

        $this->google($this->guest(), new GoogleIdentity($sub, $this->email(), false, 'X'))->assertUnprocessable();

        self::assertInstanceOf(ValidationException::class, $this->error);
        self::assertFalse(User::query()->where('google_sub', $sub)->exists());
    }

    public function test_locked_google_user_cannot_sign_in(): void
    {
        $user = $this->googleUser('locked');
        $guest = $this->guest(withVisitor: true);

        $this->google($guest, new GoogleIdentity($user->google_sub, $user->email, true, 'X'))->assertStatus(423);

        self::assertInstanceOf(AccountLockedException::class, $this->error);
        self::assertNull(UserSession::findOrFail($guest->json('visitor_id'))->user_id);
    }

    public function test_unique_violation_on_create_falls_back_to_existing_user(): void
    {
        $sub = $this->sub();
        $email = $this->email();
        $rival = null;
        // Mô phỏng tab khác tạo xong user cùng `sub` ngay sau khi service kiểm email và trước khi INSERT.
        DB::listen(function (QueryExecuted $query) use ($sub, $email, &$rival): void {
            if ($rival === null && str_contains($query->sql, '`email`') && in_array($email, $query->bindings, true)) {
                $rival = User::query()->create([
                    'email' => $this->email(),
                    'password_hash' => null,
                    'google_sub' => $sub,
                    'full_name' => 'Tab khác',
                ]);
            }
        });

        $this->google($this->guest(), new GoogleIdentity($sub, $email, true, 'X'))->assertNoContent();

        self::assertNotNull($rival);
        self::assertSame($rival->id, $this->result->id);
        self::assertSame(1, User::query()->where('google_sub', $sub)->count());
        self::assertFalse(User::query()->where('email', $email)->exists());
    }

    public function test_google_login_attaches_current_visitor(): void
    {
        $guest = $this->guest(withVisitor: true);

        $this->google($guest, new GoogleIdentity($this->sub(), $this->email(), true, 'X'))->assertNoContent();

        self::assertSame($this->result->id, UserSession::findOrFail($guest->json('visitor_id'))->user_id);
    }

    public function test_password_login_to_google_only_account_is_invalid_credentials(): void
    {
        $user = $this->googleUser();

        $this->runService($this->guest(), static fn (AuthService $auth) => $auth->login($user->email, self::PASSWORD))
            ->assertUnprocessable();

        self::assertInstanceOf(InvalidCredentialsException::class, $this->error);
    }

    private function googleUser(string $status = 'active'): User
    {
        return User::query()->create([
            'email' => $this->email(),
            'password_hash' => null,
            'google_sub' => $this->sub(),
            'full_name' => 'Khách Google',
            'status' => $status,
        ]);
    }

    private function sub(): string
    {
        return 'g-' . bin2hex(random_bytes(8));
    }

    private function google(TestResponse $session, GoogleIdentity $identity): TestResponse
    {
        return $this->runService($session, static fn (AuthService $auth) => $auth->loginWithGoogle($identity));
    }

    private function runService(TestResponse $session, Closure $operation): TestResponse
    {
        // Cùng cách với AuthServiceIntegrationTest: gọi service trong request web thật, lưu phiên cả khi bị từ chối.
        $this->result = null;
        $this->error = null;
        Route::middleware('web')->post('/__p4/auth/google-service', function () use ($operation) {
            try {
                $this->result = $operation(app(AuthService::class));

                return response()->noContent();
            } catch (AuthException $error) {
                $this->error = $error;

                return response('', $error->statusCode());
            }
        });

        $this->withoutExceptionHandling();

        return $this->submit('/__p4/auth/google-service', $session);
    }
}
