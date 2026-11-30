<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Support\DispatchesHttp;
use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use PDO;

/**
 * Gọi API quản trị qua route thật bằng phiên đăng nhập thật. Dùng kèm fixture có `$this->pdo`, `seedUserFixture`,
 * `trackUserId`, `trackSessionId` (nhóm trait Hold/Booking).
 */
trait AdminApiFixtureTrait
{
    use DispatchesHttp;

    /** @var array{cookie:string,token:string,visitorId:int,userId:int}|null */
    private ?array $admin = null;

    /** @return array{cookie:string,token:string,visitorId:int,userId:int} */
    private function account(string $role): array
    {
        $id = $this->seedUserFixture('m7-api-' . bin2hex(random_bytes(8)) . '@example.com', roleCode: $role);
        $this->trackUserId($id);
        $session = $this->loginCookie($id, $this->pdo);
        $this->trackSessionId($session['visitorId']);

        return $session + ['userId' => $id];
    }

    /** @param array<string,mixed> $query */
    private function get(string $path, array $query = [], ?array $account = null): Response
    {
        $account ??= $this->admin ??= $this->account('admin');

        return $this->dispatch(Request::forTest('GET', $path, query: $query, cookies: ['cinema_session' => $account['cookie']]));
    }

    private function guest(string $path): Response
    {
        return $this->dispatch(Request::forTest('GET', $path));
    }

    /**
     * @param array<string,mixed> $form
     * @param array{cookie:string,token:string}|null $account
     * @param string|false|null $token false = token của tài khoản; null = không gửi header
     */
    private function post(
        string $path,
        array $form,
        ?array $account = null,
        string|false|null $token = false,
        ?PDO $pdo = null
    ): Response {
        $account ??= $this->admin ??= $this->account('admin');
        $token = $token === false ? $account['token'] : $token;
        $form = array_map(static fn (mixed $value): mixed => is_int($value) ? (string) $value : $value, $form);

        return $this->dispatch(Request::forTest(
            'POST',
            $path,
            post: $form,
            server: $token === null ? [] : ['HTTP_X_CSRF_TOKEN' => $token],
            cookies: ['cinema_session' => $account['cookie']]
        ), $pdo);
    }

    private function dispatch(Request $request, ?PDO $pdo = null): Response
    {
        return $this->withLegacyEnv([
            'CINEMA_APP_ENV' => 'test',
            'CINEMA_APP_KEYS' => 'k1:' . base64_encode(str_repeat('a', 32)),
            'CINEMA_PAYMENT_PROVIDERS' => 'fake',
            'CINEMA_PAYMENT_FAKE_SECRET' => 'refund-secret',
        ], fn (): Response => $this->dispatchLegacy($request, $pdo ?? $this->pdo));
    }

    /** @return array<string,mixed> */
    private function ok(Response $response, int $status = 200): array
    {
        $this->assertSame($status, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($body['ok']);

        return $body;
    }

    private function assertError(int $status, string $error, Response $response): void
    {
        $this->assertSame($status, $response->getStatus(), $response->getBody());
        $this->assertSame(['ok' => false, 'error' => $error], json_decode($response->getBody(), true));
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
    }
}
