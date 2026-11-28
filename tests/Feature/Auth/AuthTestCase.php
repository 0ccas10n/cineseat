<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Http\Controllers\UnmatchedController;
use App\Models\User;
use App\Services\VisitorService;
use App\Tests\Feature\Models\ModelTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

abstract class AuthTestCase extends ModelTestCase
{
    protected const PASSWORD = 'Test1234?';
    protected const COOKIE = 'cinema_session';

    protected string $ip;

    protected function setUp(): void
    {
        parent::setUp();

        self::assertSame('test', $this->app->environment(), 'CSRF phải chạy thật trong verify.');
        config([
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'app.debug' => false,
            'session.lottery' => [0, 100],
            'cache.prefix' => 'p4-auth-' . bin2hex(random_bytes(8)) . ':',
        ]);
        $this->ip = '192.0.2.10';

        // Thiếu route auth thì dừng ngay với thông báo rõ thay vì 404 của fallback.
        Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
            $path = $event->request->getPathInfo();

            if (
                in_array($path, ['/login', '/register', '/logout'], true)
                && $event->route->getControllerClass() === UnmatchedController::class
            ) {
                throw new HttpResponseException(response(
                    "Thiếu route auth Laravel {$event->request->method()} {$path}.",
                    501,
                ));
            }
        });

        Route::middleware('web')->group(static function (): void {
            Route::get('/__p4/auth/session', static function () {
                return response()->json(['user_id' => Auth::id()]);
            });
            Route::get('/__p4/auth/visitor', static function (VisitorService $visitors) {
                return response()->json(['visitor_id' => $visitors->ensure()->id, 'user_id' => Auth::id()]);
            });
            Route::get('/__p4/auth/seed/{id}', static function (Request $request, int $id) {
                $user = User::query()->findOrFail($id);
                $visitors = app(VisitorService::class);
                $visitors->attachUser($visitors->ensure(), $user->id);
                Auth::login($user);
                $request->session()->put(
                    VisitorService::AUTH_STARTED_AT,
                    CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
                );

                return response()->noContent();
            });
        });
    }

    protected function createUser(string $status = 'active'): User
    {
        return User::query()->create([
            'email' => $this->email(),
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'full_name' => 'Khách kiểm thử',
            'status' => $status,
        ]);
    }

    protected function email(): string
    {
        return 'p4-' . bin2hex(random_bytes(8)) . '@example.com';
    }

    protected function registration(?string $email = null): array
    {
        return [
            'email' => $email ?? $this->email(),
            'password' => self::PASSWORD,
            'full_name' => 'Khách kiểm thử',
            'phone' => '0901234567',
        ];
    }

    protected function newBrowser(?string $cookie = null, ?string $ip = null): static
    {
        // Kernel test tái sử dụng các singleton trong cùng tiến trình PHP.
        Auth::forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $store = $this->app['session']->driver();
        $store->flush();
        $store->setExists(false);
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->flushHeaders();
        $this->withServerVariables([
            'REMOTE_ADDR' => $ip ?? $this->ip,
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ]);

        return $cookie === null ? $this : $this->withUnencryptedCookie(self::COOKIE, $cookie);
    }

    protected function cookie(TestResponse $response): string
    {
        $cookie = $response->getCookie(self::COOKIE, false);
        self::assertNotNull($cookie, 'Request web phải phát cookie cinema_session.');

        return $cookie->getValue();
    }

    protected function sessionId(TestResponse $response): string
    {
        $this->cookie($response);

        return $response->getCookie(self::COOKIE)->getValue();
    }

    protected function sessionData(TestResponse $response): array
    {
        $id = $this->sessionId($response);
        $payload = $this->connection->table('sessions')->where('id', $id)->value('payload');
        self::assertIsString($payload, 'Cookie phải trỏ đến hàng sessions đã được lưu.');
        $attributes = unserialize(base64_decode($payload), ['allowed_classes' => false]);
        self::assertIsArray($attributes);

        return $attributes;
    }

    protected function csrf(TestResponse $response): string
    {
        $token = $this->sessionData($response)['_token'] ?? null;
        self::assertIsString($token);
        self::assertNotSame('', $token);

        return $token;
    }

    protected function guest(bool $withVisitor = false): TestResponse
    {
        $path = $withVisitor ? '/__p4/auth/visitor' : '/__p4/auth/session';

        return $this->newBrowser()->get($path)->assertOk();
    }

    protected function authenticated(User $user): TestResponse
    {
        return $this->newBrowser()->get('/__p4/auth/seed/' . $user->id)->assertNoContent();
    }

    protected function submit(
        string $path,
        TestResponse $session,
        array $data = [],
        ?string $ip = null,
    ): TestResponse {
        return $this->newBrowser($this->cookie($session), $ip)
            ->post($path, $data + ['_token' => $this->csrf($session)]);
    }

    protected function login(User $user, TestResponse $session): TestResponse
    {
        return $this->assertRedirectLocation(
            $this->submit('/login', $session, ['email' => $user->email, 'password' => self::PASSWORD]),
            '/',
        );
    }

    protected function assertRedirectLocation(TestResponse $response, string $location): TestResponse
    {
        $response->assertStatus(302);
        self::assertSame($location, $response->headers->get('Location'));

        return $response;
    }
}
