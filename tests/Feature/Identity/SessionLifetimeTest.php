<?php

declare(strict_types=1);

namespace App\Tests\Feature\Identity;

use App\Models\User;
use App\Services\VisitorService;
use App\Tests\Feature\Models\ModelTestCase;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

final class SessionLifetimeTest extends ModelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Dùng khóa riêng cho fixture và tránh lottery làm sai lệch phép đếm session.
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'session.lottery' => [0, 100]]);
        $this->withoutExceptionHandling();

        Route::middleware(['web'])->group(static function (): void {
            Route::get('/__p4/identity/session', static function (Request $request) {
                return response()->json(['session_id' => $request->session()->getId()]);
            });

            Route::post('/__p4/identity/auth-start/{userId}', static function (
                Request $request,
                VisitorService $visitors,
                int $userId,
            ) {
                Auth::login(User::query()->findOrFail($userId));
                $visitors->ensure();
                $request->session()->put(VisitorService::AUTH_STARTED_AT, $request->input('started_at'));

                return response()->noContent();
            });

            Route::get('/__p4/identity/auth-status', static function () {
                return response()->json(['user_id' => Auth::id()]);
            });
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_session_cookie_flags(): void
    {
        $response = $this->get('/__p4/identity/session')->assertOk();
        $cookie = $response->getCookie('cinema_session', false);
        self::assertNotNull($cookie, 'Web session phải phát cookie cinema_session.');
        self::assertSame('/', $cookie->getPath());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertFalse($cookie->isSecure());

        config(['session.secure' => true]);

        // Giữ HTTP để cờ Secure chỉ đến từ cấu hình cookie của ứng dụng.
        $response = $this->get('/__p4/identity/session')->assertOk();
        $cookie = $response->getCookie('cinema_session', false);
        self::assertNotNull($cookie, 'Web session phải phát cookie cinema_session khi bật Secure.');
        self::assertSame('/', $cookie->getPath());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertTrue($cookie->isSecure());
    }

    public function test_auth_absolute_lifetime_logs_out(): void
    {
        $user = $this->createUser();
        $sessionId = $this->startAuthenticatedSession($user, 604801);

        $response = $this->withCookie('cinema_session', $sessionId)
            ->get('/__p4/identity/auth-status')
            ->assertOk()
            ->assertExactJson(['user_id' => null])
            ->assertSessionMissing(VisitorService::AUTH_STARTED_AT);

        $replacement = $response->getCookie('cinema_session');
        self::assertNotNull($replacement);
        self::assertTrue($replacement->getValue() !== $sessionId, 'Session hết hạn phải bị đổi ID.');
        self::assertFalse($this->connection->table('sessions')->where('id', $sessionId)->exists());
    }

    public function test_auth_within_absolute_lifetime_stays_logged_in(): void
    {
        $user = $this->createUser();
        $sessionId = $this->startAuthenticatedSession($user, 518400);

        $this->withCookie('cinema_session', $sessionId)
            ->get('/__p4/identity/auth-status')
            ->assertOk()
            ->assertExactJson(['user_id' => $user->id])
            ->assertSessionHas(VisitorService::AUTH_STARTED_AT);
    }

    public function test_expired_auth_session_cannot_pass_auth_middleware(): void
    {
        $handlerRan = false;
        Route::middleware(['web', 'auth'])->get('/__p4/identity/auth-protected', static function () use (&$handlerRan) {
            $handlerRan = true;

            return response()->noContent();
        });

        $user = $this->createUser();
        $sessionId = $this->startAuthenticatedSession($user, 604801);

        $response = $this->handleExceptions([AuthenticationException::class])
            ->withCredentials()
            ->withCookie('cinema_session', $sessionId)
            ->getJson('/__p4/identity/auth-protected');

        self::assertFalse($handlerRan, 'Phiên quá hạn không được chạy handler của route yêu cầu đăng nhập.');
        $response->assertUnauthorized();
    }

    public function test_auth_session_at_exact_absolute_lifetime_logs_out(): void
    {
        Carbon::setTestNow(CarbonImmutable::now('UTC'));
        $user = $this->createUser();
        $sessionId = $this->startAuthenticatedSession($user, 604800);

        $this->withCookie('cinema_session', $sessionId)
            ->get('/__p4/identity/auth-status')
            ->assertOk()
            ->assertExactJson(['user_id' => null]);
    }

    public function test_auth_session_with_future_started_at_logs_out(): void
    {
        Carbon::setTestNow(CarbonImmutable::now('UTC'));
        $user = $this->createUser();
        $sessionId = $this->startAuthenticatedSession($user, -1);

        $this->withCookie('cinema_session', $sessionId)
            ->get('/__p4/identity/auth-status')
            ->assertOk()
            ->assertExactJson(['user_id' => null]);
    }

    public function test_health_route_writes_no_session_row(): void
    {
        $sessions = $this->connection->table('sessions');

        // Request đối chứng xác nhận ứng dụng đang ghi session vào DB.
        $web = $this->get('/__p4/identity/session')->assertOk();
        self::assertTrue(
            $sessions->where('id', $web->json('session_id'))->exists(),
            'Route web đối chứng phải lưu Laravel session.'
        );
        $before = $this->connection->table('sessions')->count();

        $this->get('/health')->assertOk()->assertCookieMissing('cinema_session');

        self::assertSame($before, $this->connection->table('sessions')->count());
    }

    private function createUser(): User
    {
        return User::query()->create([
            'email' => 'p4-lifetime-' . bin2hex(random_bytes(8)) . '@example.test',
            'password_hash' => 'fixture-hash',
            'full_name' => 'Khách kiểm tra thời hạn phiên',
        ]);
    }

    private function startAuthenticatedSession(User $user, int $ageInSeconds): string
    {
        $startedAt = CarbonImmutable::now('UTC')->subSeconds($ageInSeconds)->format('Y-m-d H:i:s.u');
        $csrfToken = bin2hex(random_bytes(20));
        $response = $this->withSession(['_token' => $csrfToken])
            ->post('/__p4/identity/auth-start/' . $user->id, [
                '_token' => $csrfToken,
                'started_at' => $startedAt,
            ])->assertNoContent();
        $cookie = $response->getCookie('cinema_session');
        self::assertNotNull($cookie, 'Phiên đã đăng nhập phải có cookie cinema_session.');
        $sessionId = $cookie->getValue();
        self::assertTrue($this->connection->table('sessions')->where('id', $sessionId)->exists());

        // Kiểm tra request kế tiếp đọc lại phiên, không dùng guard hay session còn trong bộ nhớ test.
        Auth::forgetGuards();
        $this->app['session']->flush();

        return $sessionId;
    }
}
