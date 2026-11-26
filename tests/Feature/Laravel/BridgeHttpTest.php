<?php

declare(strict_types=1);

namespace App\Tests\Feature\Laravel;

use App\Core\AppContext;
use App\Core\Request as LegacyRequest;
use App\Core\Response as LegacyResponse;
use App\Core\Router;
use App\Http\LegacyBridge;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\Process\Process;

final class BridgeHttpTest extends TestCase
{
    use AuthFixtureTrait;

    private const UNAVAILABLE_HTML = '<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8">'
        . '<title>503 — Service Unavailable</title></head><body>'
        . '<h1>503</h1><p>Dịch vụ tạm thời không sẵn sàng. Vui lòng thử lại sau.</p>'
        . '</body></html>';

    /** @var array<string,true> ID phiên do request kernel trong ca ghi (fallback nằm trong nhóm `web`). */
    private array $kernelSessionIds = [];

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        try {
            return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        } finally {
            $this->kernelSessionIds[$this->app['session']->driver()->getId()] = true;
        }
    }

    protected function tearDown(): void
    {
        try {
            foreach (array_keys($this->kernelSessionIds) as $id) {
                $this->authPdo()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
            }
        } finally {
            $this->kernelSessionIds = [];
            parent::tearDown();
        }
    }

    public function test_home_via_laravel_equals_legacy_html(): void
    {
        $response = $this->get('/')->assertOk();

        $router = new Router();
        $context = new AppContext(require base_path('config/cinema/app.php'));
        $register = require base_path('routes/legacy.php');
        $register($router, $context);
        $legacy = $router->dispatch(LegacyRequest::forTest('GET', '/'));
        $this->assertInstanceOf(LegacyResponse::class, $legacy);
        $this->assertSame(200, $legacy->getStatus());

        // So HTML đầu ra, bỏ qua riêng giá trị token sinh theo phiên.
        $csrf = '/((?:name="_token"\s+value|name="csrf-token"\s+content)=")[^"]*(")/i';
        $this->assertSame(
            preg_replace($csrf, '$1[csrf]$2', $legacy->getBody()),
            preg_replace($csrf, '$1[csrf]$2', $response->getContent())
        );
    }

    public function test_health_returns_200_without_session_cookie(): void
    {
        $this->get('/health')->assertOk()->assertHeaderMissing('Set-Cookie');
    }

    public function test_api_unknown_path_json_404_no_store(): void
    {
        $response = $this->getJson('/api/khong-ton-tai')
            ->assertNotFound()
            ->assertJsonPath('error', 'not_found');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_api_wrong_method_json_405_with_allow(): void
    {
        $this->getJson('/api/holds')
            ->assertStatus(405)
            ->assertJsonPath('error', 'method_not_allowed')
            ->assertHeader('Allow', 'POST');
    }

    public function test_html_unknown_path_keeps_404(): void
    {
        $this->get('/khong-co', ['Accept' => 'text/html'])
            ->assertNotFound()
            ->assertSee('<!DOCTYPE html>', false)
            ->assertSee('<h1 class="display-1 text-danger">404</h1>', false);
    }

    public function test_storage_path_reaches_legacy(): void
    {
        $file = storage_path('app/private/p1-probe');
        $this->assertFileDoesNotExist($file);

        $get = $this->get('/storage/p1-probe');
        $put = $this->call('PUT', '/storage/p1-probe?upload=1', content: 'p1');

        $this->assertFileDoesNotExist($file);
        $get->assertNotFound()->assertSee('<h1 class="display-1 text-danger">404</h1>', false);
        $put->assertNotFound()->assertSee('<h1 class="display-1 text-danger">404</h1>', false);
    }

    public function test_html_wrong_method_keeps_405(): void
    {
        $this->post('/', [], ['Accept' => 'text/html'])
            ->assertStatus(405)
            ->assertSee('<h1 class="display-1 text-warning">405</h1>', false);
    }

    public function test_api_response_has_no_cors_headers_with_origin(): void
    {
        $this->getJson('/api/khong-ton-tai', ['Origin' => 'https://evil.example'])
            ->assertNotFound()
            ->assertJsonPath('error', 'not_found')
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_root_path_reaches_legacy_home(): void
    {
        $this->get('/')->assertOk()->assertSee('Chào mừng đến Cinema Booking');
    }

    public function test_method_override_field_is_ignored(): void
    {
        $this->post('/api/holds', ['_method' => 'DELETE'], [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ])->assertUnauthorized()->assertJsonPath('error', 'no_session');
    }

    public function test_array_method_field_does_not_break_routing(): void
    {
        Route::delete('/api/holds', static fn () => 'p1-delete-route-marker');

        $this->post('/api/holds', ['_method' => ['DELETE']], [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ])->assertUnauthorized()->assertDontSee('p1-delete-route-marker')->assertJsonPath('error', 'no_session');
    }

    public function test_method_override_header_is_ignored(): void
    {
        Route::delete('/api/holds', static fn () => 'p1-delete-route-marker');

        $this->post('/api/holds', [], [
            'X-HTTP-Method-Override' => 'DELETE',
        ])->assertDontSee('p1-delete-route-marker')->assertUnauthorized()->assertJsonPath('error', 'no_session');
    }

    public function test_json_body_not_in_post_params_but_raw_body_available(): void
    {
        $json = '{"a":"  ","b":""}';
        $request = Request::createFromBase(SymfonyRequest::create(
            '/api/holds',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json; charset=utf-8'],
            content: $json
        ));
        $legacy = LegacyBridge::toLegacyRequest($request);

        $this->assertSame([], $legacy->getPostParams());
        $this->assertSame($json, $legacy->getRawBody());
    }

    public function test_whitespace_and_empty_post_values_unchanged(): void
    {
        $request = Request::create('/login', 'POST', ['a' => '  ', 'b' => ''], server: [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ]);
        $legacy = LegacyBridge::toLegacyRequest($request);

        $this->assertSame('  ', $legacy->getPost('a'));
        $this->assertSame('', $legacy->getPost('b'));
    }

    public function test_put_form_body_not_in_post_params(): void
    {
        // Điền bag như createFromGlobals sau khi Symfony parse form PUT.
        $request = Request::createFromBase(SymfonyRequest::create(
            '/api/holds',
            'PUT',
            ['a' => '1'],
            server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            content: 'a=1'
        ));
        $legacy = LegacyBridge::toLegacyRequest($request);

        $this->assertSame('a=1', $legacy->getRawBody());
        $this->assertSame([], $legacy->getPostParams());
    }

    public function test_global_middleware_keeps_whitespace_and_empty_strings(): void
    {
        Route::post('/__p1-echo', static fn (Request $request) => response()->json($request->request->all()));

        $this->post('/__p1-echo', ['a' => '  ', 'b' => ''], [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ])->assertOk()->assertExactJson(['a' => '  ', 'b' => '']);
    }

    public function test_guest_get_form_sets_cinema_session_cookie_once(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->assertVerifyDatabaseIdentity();

        $response = $this->get('/login');
        $cookies = array_values(array_filter(
            $response->headers->getCookies(),
            static fn (Cookie $cookie): bool => $cookie->getName() === 'cinema_session'
        ));

        try {
            $response->assertOk();
            $this->assertCount(1, $cookies);
            $cookie = $cookies[0];
            $this->assertSame('/', $cookie->getPath());
            $this->assertTrue($cookie->isHttpOnly());
            $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
            $this->assertFalse($cookie->isSecure());
        } finally {
            // Chỉ dọn phiên có cookie do chính request này phát hành.
            $sidHashes = array_map(
                static fn (Cookie $cookie): string => strtoupper(hash('sha256', (string) $cookie->getValue())),
                $cookies
            );
            $this->cleanupSessionsBySidHash($sidHashes);

            $sessionId = $response->getCookie('cinema_session')?->getValue();
            if ($sessionId !== null) {
                $this->authPdo()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$sessionId]);
            }
        }
    }

    public function test_post_without_session_403(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->assertVerifyDatabaseIdentity();

        $visitorCount = $this->countSessions();
        $response = $this->post('/login');

        try {
            $response->assertForbidden()->assertContent('CSRF token không hợp lệ.');
            $this->assertSame($visitorCount, $this->countSessions());
        } finally {
            // Q-P4-5: StartSession luôn ghi session.
            $sessionId = $response->getCookie('cinema_session')?->getValue();
            if ($sessionId !== null) {
                $this->authPdo()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$sessionId]);
            }
        }
    }

    public function test_storage_failure_returns_503(): void
    {
        $response = $this->runFront('/login', ['CINEMA_DB_HOST' => '127.0.0.1', 'CINEMA_DB_PORT' => '1']);

        $this->assertSame(503, $response['status']);
        $this->assertSame(self::UNAVAILABLE_HTML, $response['body']);
    }

    public function test_production_missing_app_key_returns_503(): void
    {
        $response = $this->runFrontWithProductionAppKey(false);

        $this->assertSame(503, $response['status']);
        $this->assertSame(self::UNAVAILABLE_HTML, $response['body']);
        $this->assertMatchesRegularExpression('/\bAPP_KEY\b/', $response['log']);
    }

    public function test_production_malformed_app_key_returns_503_without_logging_key(): void
    {
        $keyPayload = base64_encode(random_bytes(32));
        $response = $this->runFrontWithProductionAppKey('base64:' . $keyPayload . '!');

        $this->assertSame(503, $response['status']);
        $this->assertSame(self::UNAVAILABLE_HTML, $response['body']);
        $this->assertMatchesRegularExpression('/\bAPP_KEY\b/', $response['log']);
        $this->assertStringNotContainsString($keyPayload, $response['log']);
    }

    public function test_production_valid_app_key_allows_request_to_continue(): void
    {
        $keyPayload = base64_encode(random_bytes(32));
        $response = $this->runFrontWithProductionAppKey('base64:' . $keyPayload);

        $this->assertSame(404, $response['status']);
        $this->assertStringContainsString('<h1 class="display-1 text-danger">404</h1>', $response['body']);
        $this->assertStringNotContainsString($keyPayload, $response['log']);
    }

    /** A-04: khóa toàn 0 (khóa test công khai của phpunit.xml/compose.verify.yaml) bị production từ chối. */
    public function test_production_all_zero_app_key_returns_503(): void
    {
        $response = $this->runFrontWithProductionAppKey('base64:' . base64_encode(str_repeat("\0", 32)));

        $this->assertSame(503, $response['status']);
        $this->assertSame(self::UNAVAILABLE_HTML, $response['body']);
        $this->assertMatchesRegularExpression('/\bAPP_KEY\b/', $response['log']);
    }

    public function test_development_login_without_app_key_returns_configuration_error(): void
    {
        $response = $this->runFront('/login', [
            'CINEMA_APP_ENV' => 'development',
            'CINEMA_DB_HOST' => '127.0.0.1',
            'CINEMA_DB_PORT' => '1',
            'APP_KEY' => false,
        ]);

        $this->assertSame(500, $response['status']);
        $this->assertSame('Ứng dụng chưa được cấu hình khóa mã hóa (APP_KEY).', $response['body']);
        $this->assertStringContainsString('[boot] warning: APP_KEY is missing', $response['log']);
        $this->assertStringNotContainsString('[http] storage failure', $response['log']);
    }

    public function test_fake_payment_routes_absent_in_production(): void
    {
        $response = $this->runFront('/payments/fake/pay', [
            'CINEMA_APP_ENV' => 'production',
            'CINEMA_APP_KEYS' => 'k1:' . base64_encode(random_bytes(32)),
            'CINEMA_PAYMENT_PROVIDERS' => false,
            // APP_KEY kế thừa từ phpunit.xml là khóa toàn 0, production từ chối (A-04).
            'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
        ]);

        $this->assertSame(404, $response['status']);
        $this->assertStringContainsString('<h1 class="display-1 text-danger">404</h1>', $response['body']);
    }

    /** @return array{status: int, body: string, log: string} */
    private function runFrontWithProductionAppKey(string|false $appKey): array
    {
        // Dùng một route ngoài nhóm web để kiểm guard ngay cả khi request không dùng session.
        return $this->runFront('/payments/fake/pay', [
            'CINEMA_APP_ENV' => 'production',
            'CINEMA_APP_KEYS' => 'k1:' . base64_encode(random_bytes(32)),
            'CINEMA_PAYMENT_PROVIDERS' => false,
            'APP_KEY' => $appKey,
        ]);
    }

    /**
     * @param array<string, string|false> $environment
     * @return array{status: int, body: string, log: string}
     */
    private function runFront(string $path, array $environment): array
    {
        $log = tempnam(sys_get_temp_dir(), 'p1-bridge-');
        $this->assertNotFalse($log);
        $process = new Process(
            [PHP_BINARY, 'tests/Support/front_controller_runner.php', 'front', $path, $log, 'p1-bridge'],
            base_path(),
            $environment,
            timeout: 60
        );

        try {
            $process->run();
            $this->assertSame(0, $process->getExitCode(), 'Front controller child kết thúc lỗi.');
            $response = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $logContent = file_get_contents($log);
            $this->assertNotFalse($logContent);
            $response['log'] = $logContent;

            return $response;
        } finally {
            unlink($log);
            $this->forgetChildSessions($process->getErrorOutput());
        }
    }

    /**
     * Fallback bridge nằm trong nhóm `web` (P4) nên tiến trình con ghi một hàng `sessions`;
     * xóa đúng hàng theo ID runner báo qua stderr (CLI không có headers_list() nên không đọc cookie được).
     */
    private function forgetChildSessions(string $stderr): void
    {
        if (preg_match_all('/^F1C_SESSION_ID=([A-Za-z0-9]+)$/m', $stderr, $ids) < 1) {
            return;
        }
        foreach ($ids[1] as $id) {
            $this->authPdo()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
        }
    }
}
