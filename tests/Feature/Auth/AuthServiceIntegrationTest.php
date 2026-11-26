<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Models\Role;
use App\Models\User;
use App\Models\UserSession;
use App\Services\Auth\AccountLockedException;
use App\Services\Auth\AlreadyAuthenticatedException;
use App\Services\Auth\AuthException;
use App\Services\Auth\EmailTakenException;
use App\Services\Auth\InvalidCredentialsException;
use App\Services\Auth\ValidationException;
use App\Services\AuthService;
use App\Services\VisitorService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

final class AuthServiceIntegrationTest extends AuthTestCase
{
    private mixed $result = null;
    private ?AuthException $error = null;

    public function testLoginSuccessGuestToAuthKeepsIdAndRotatesSecretAndInvalidatesOldSecret(): void
    {
        $guest = $this->guest(withVisitor: true);
        $id = $this->sessionId($guest);
        $visitor = $guest->json('visitor_id');
        $user = $this->createUser();

        $response = $this->loginViaService($user, $guest);
        self::assertInstanceOf(User::class, $this->result);
        self::assertSame($user->id, $this->result->id);
        self::assertNotSame($id, $this->sessionId($response));
        self::assertSame($visitor, $this->sessionData($response)[VisitorService::SESSION_KEY]);
        self::assertNotEmpty($this->sessionData($response)[VisitorService::AUTH_STARTED_AT]);
        self::assertSame($user->id, UserSession::findOrFail($visitor)->user_id);

        $this->newBrowser($this->cookie($guest))->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
        $this->newBrowser($this->cookie($response))->get('/__p4/auth/session')->assertExactJson(['user_id' => $user->id]);
    }

    public function testLoginFailureKeepsGuestSessionAndCsrfUntouched(): void
    {
        $guest = $this->guest(withVisitor: true);
        $visitor = UserSession::findOrFail($guest->json('visitor_id'));
        $expiry = $visitor->getRawOriginal('expires_at');
        $token = $this->csrf($guest);
        $user = $this->createUser();

        $response = $this->runService($guest, fn (AuthService $auth) => $auth->login($user->email, 'WrongPassword?'));
        $response->assertUnprocessable();
        self::assertInstanceOf(InvalidCredentialsException::class, $this->error);
        self::assertSame($token, $this->csrf($response));
        $this->assertGuestUnchanged($guest, $response);
        self::assertSame($expiry, $visitor->refresh()->getRawOriginal('expires_at'));
    }

    public function testLoginUnknownEmailBurnsTimeAndReturns422(): void
    {
        $guest = $this->guest(withVisitor: true);
        $email = $this->email();

        $response = $this->runService($guest, fn (AuthService $auth) => $auth->login($email, self::PASSWORD));

        $response->assertUnprocessable();
        self::assertInstanceOf(InvalidCredentialsException::class, $this->error);
        $this->assertGuestUnchanged($guest, $response);
    }

    public function testLoginLockedAccountReturns423AndKeepsGuest(): void
    {
        $guest = $this->guest(withVisitor: true);
        $user = $this->createUser('locked');

        $response = $this->runService($guest, fn (AuthService $auth) => $auth->login($user->email, self::PASSWORD));

        $response->assertStatus(423);
        self::assertInstanceOf(AccountLockedException::class, $this->error);
        $this->assertGuestUnchanged($guest, $response);
    }

    public function testLoginWithoutCookieCreatesNewAuthSession(): void
    {
        $user = $this->createUser();
        $response = $this->loginViaService($user, $this->guest());
        $attributes = $this->sessionData($response);

        self::assertInstanceOf(User::class, $this->result);
        self::assertSame($user->id, $this->result->id);
        self::assertNotEmpty($attributes[VisitorService::AUTH_STARTED_AT]);
        self::assertSame($user->id, UserSession::findOrFail($attributes[VisitorService::SESSION_KEY])->user_id);
    }

    public function testLoginAlreadyAuthenticatedThrowsAndLeavesSessionUntouched(): void
    {
        $user = $this->createUser();
        $first = $this->loginViaService($user, $this->guest());
        $visitor = $this->sessionData($first)[VisitorService::SESSION_KEY];

        $response = $this->runService($first, fn (AuthService $auth) => $auth->login($user->email, self::PASSWORD));

        $response->assertConflict();
        self::assertInstanceOf(AlreadyAuthenticatedException::class, $this->error);
        self::assertSame($this->sessionId($first), $this->sessionId($response));
        self::assertSame($visitor, $this->sessionData($response)[VisitorService::SESSION_KEY]);
        self::assertSame($user->id, UserSession::findOrFail($visitor)->user_id);
        self::assertSame(1, UserSession::where('user_id', $user->id)->count());
    }

    public function testLogoutRevokesSessionAndLookupRejectsIt(): void
    {
        $session = $this->authenticated($this->createUser());
        $visitor = $this->sessionData($session)[VisitorService::SESSION_KEY];

        $response = $this->runService($session, static fn (AuthService $auth) => $auth->logout())->assertNoContent();

        self::assertNotNull(UserSession::findOrFail($visitor)->revoked_at);
        self::assertNotSame($this->sessionId($session), $this->sessionId($response));
        self::assertArrayNotHasKey(VisitorService::SESSION_KEY, $this->sessionData($response));
        $this->newBrowser($this->cookie($session))->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
    }

    public function testLogoutWithoutCookieIsIdempotent(): void
    {
        $before = UserSession::count();
        $guest = $this->guest();

        $response = $this->runService($guest, static fn (AuthService $auth) => $auth->logout())->assertNoContent();
        $response = $this->runService($response, static fn (AuthService $auth) => $auth->logout())->assertNoContent();

        self::assertSame($before, UserSession::count());
        $this->newBrowser($this->cookie($response))->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
    }

    public function testRegisterHappyPathPersistsUserAndRoleWithoutAutoLogin(): void
    {
        $role = Role::firstOrCreate(['code' => 'customer'], ['name' => 'Khách hàng']);
        $email = $this->email();
        $before = UserSession::count();

        $response = $this->runService(
            $this->guest(),
            static fn (AuthService $auth) => $auth->register(' ' . strtoupper($email) . ' ', self::PASSWORD, 'Khách', null),
        )->assertNoContent();

        self::assertInstanceOf(User::class, $this->result);
        self::assertGreaterThan(0, $this->result->id);
        $user = $this->result->refresh();
        self::assertSame($email, $user->email);
        self::assertSame('active', $user->status);
        self::assertSame([$role->id], $user->roles()->get()->modelKeys());
        self::assertTrue(password_verify(self::PASSWORD, $user->password_hash));
        self::assertSame(12, password_get_info($user->password_hash)['options']['cost']);
        self::assertSame($before, UserSession::count());
        $this->newBrowser($this->cookie($response))->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
    }

    public function testRegisterDuplicateEmailReturns409(): void
    {
        $user = $this->createUser();

        $this->runService($this->guest(), fn (AuthService $auth) => $auth->register(
            strtoupper($user->email),
            self::PASSWORD,
            'Khách khác',
            null,
        ))->assertConflict();

        self::assertInstanceOf(EmailTakenException::class, $this->error);
        self::assertSame(1, User::where('email', $user->email)->count());
    }

    public function testRegisterValidationFailsForShortPassword(): void
    {
        $this->assertRegisterValidation($this->email(), 'Short!', 'Khách', 'Password tối thiểu 8 ký tự');
    }

    public function testRegisterValidationFailsForInvalidEmail(): void
    {
        $this->assertRegisterValidation('invalid-email', self::PASSWORD, 'Khách', 'Email không hợp lệ');
    }

    public function testRegisterValidationFailsForMissingFullName(): void
    {
        $this->assertRegisterValidation($this->email(), self::PASSWORD, '   ', 'Họ tên phải 1-150 ký tự');
    }

    public function testGetCurrentUserReturnsNullForGuest(): void
    {
        $this->newBrowser()->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
    }

    public function testGetCurrentUserReturnsUserForAuth(): void
    {
        $user = $this->createUser();
        $response = $this->loginViaService($user, $this->guest());
        Route::middleware('web')->get('/__p4/auth/current-user', static function () {
            return response()->json(Auth::user()?->only(['id', 'email']));
        });

        $this->newBrowser($this->cookie($response))
            ->get('/__p4/auth/current-user')
            ->assertExactJson(['id' => $user->id, 'email' => $user->email]);
    }

    public function testRequireAuthThrowsForGuest(): void
    {
        Route::middleware(['web', 'auth'])->get('/__p4/auth/protected', static fn () => response()->noContent());

        $this->withoutExceptionHandling();
        $this->expectException(AuthenticationException::class);
        $this->newBrowser()->get('/__p4/auth/protected', ['Accept' => 'application/json']);
    }

    private function loginViaService(User $user, TestResponse $guest): TestResponse
    {
        return $this->runService($guest, fn (AuthService $auth) => $auth->login($user->email, self::PASSWORD))
            ->assertNoContent();
    }

    private function assertGuestUnchanged(TestResponse $guest, TestResponse $response): void
    {
        $visitor = $guest->json('visitor_id');
        self::assertSame($this->sessionId($guest), $this->sessionId($response));
        self::assertSame($visitor, $this->sessionData($response)[VisitorService::SESSION_KEY]);
        self::assertNull(UserSession::findOrFail($visitor)->user_id);
        self::assertNull(UserSession::findOrFail($visitor)->revoked_at);
        $this->newBrowser($this->cookie($guest))->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
    }

    private function assertRegisterValidation(string $email, string $password, string $name, string $message): void
    {
        $this->runService(
            $this->guest(),
            static fn (AuthService $auth) => $auth->register($email, $password, $name, null),
        )->assertUnprocessable();

        self::assertInstanceOf(ValidationException::class, $this->error);
        self::assertSame($message, $this->error->getMessage());
        self::assertFalse(User::where('email', $email)->exists());
    }

    private function runService(TestResponse $session, Closure $operation): TestResponse
    {
        // Gọi interface service trong request web thật và lưu cả phiên khi service từ chối.
        $this->result = null;
        $this->error = null;
        Route::middleware('web')->post('/__p4/auth/service', function () use ($operation) {
            try {
                $this->result = $operation(app(AuthService::class));

                return response()->noContent();
            } catch (AuthException $error) {
                $this->error = $error;

                return response('', $error->statusCode());
            }
        });

        $this->withoutExceptionHandling();

        return $this->submit('/__p4/auth/service', $session);
    }
}
