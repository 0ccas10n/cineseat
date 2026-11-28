<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Tests\Support\TestRequest as LegacyRequest;
use App\Tests\Support\TestResponse as LegacyResponse;
use App\Http\Controllers\UnmatchedController;
use App\Http\Middleware\EnforceAuthAbsoluteLifetime;
use App\Http\Middleware\ValidateVisitorSession;
use Illuminate\Routing\Route;
use App\Models\User;
use App\Services\VisitorService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request as HttpRequest;
use PDO;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\AfterClass;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Gửi `TestRequest` qua kernel Laravel thật (P4 Task 3, Q-P4-1).
 *
 * Mỗi lần gọi dựng app mới từ `bootstrap/app.php`. Có `$pdo` thì connection `mysql` của Laravel
 * (session, visitor, cache rate limit) dùng PDO đó.
 * Response trả về đã bỏ header Symfony tự thêm. Hợp đồng `Set-Cookie: cinema_session=…` (tương ứng
 * lúc code cũ phát cookie guest/đăng nhập mới): chỉ có khi sau request phiên giữ visitor VÀ
 * (ID phiên đổi HOẶC visitor khác visitor của phiên lúc gửi, tức vừa tạo/gắn visitor).
 * Laravel phát cookie ở mọi request nhóm web; phiên không có visitor thì không trả header này,
 * nên `assertArrayNotHasKey('Set-Cookie')` nghĩa là "không tạo/xoay visitor", không phải
 * "không ghi hàng sessions" (hàng đó luôn được ghi, Q-P4-5, và được dọn sau ca).
 * Hàng `sessions` và key `cache` (prefix riêng của từng ca) được dọn sau tearDown;
 * visitor thấy được trong phiên được giao cho `trackSessionId()` của fixture nếu có.
 */
trait DispatchesHttp
{
    private ?PDO $legacyPdo = null;
    private ?Encrypter $legacyEncrypter = null;
    private ?string $legacyCachePrefix = null;
    /** Lần gọi gần nhất rơi vào trang 404/405 công khai của fallback. */
    private bool $legacyLastResultWasString = false;
    private ?Application $legacyDirectApp = null;
    /** Response gốc của kernel ở lần gọi gần nhất (trước khi lọc header). */
    private ?HttpResponse $legacyLastKernelResponse = null;
    /** @var array<string,true> */
    private array $legacySessionIds = [];
    /**
     * Bản dự phòng theo class: `#[After]` bị bỏ qua khi tearDown ném lỗi, nên phần còn lại dọn ở
     * `#[AfterClass]` và lúc shutdown (tiến trình chết giữa ca).
     *
     * @var array<string,true>
     */
    private static array $legacyPendingIds = [];
    /** @var array<string,true> */
    private static array $legacyPendingPrefixes = [];
    private static bool $legacyShutdownRegistered = false;

    /** @param null|Closure(Application):void $configure đăng ký probe hoặc đổi binding sau khi app boot. */
    protected function dispatchLegacy(LegacyRequest $request, ?PDO $pdo = null, ?Closure $configure = null): LegacyResponse
    {
        $app = $this->bootLegacyApp($pdo);
        if ($configure !== null) {
            $configure($app);
        }
        $httpRequest = $this->toHttpRequest($request);
        $requestCookie = (string) $request->getCookie($this->legacyCookieName());
        $requestSessionId = $this->sessionIdFromCookie($requestCookie);
        $requestVisitorId = $requestSessionId === null ? null : $this->visitorIdFromCookie($requestCookie);

        $kernel = $app->make(HttpKernel::class);
        $response = $kernel->handle($httpRequest);
        $kernel->terminate($httpRequest, $response);
        $this->legacyLastKernelResponse = $response;

        // Store::save() đặt lại cờ started; route ngoài nhóm web để ID chưa lưu, xóa sau không ảnh hưởng.
        $store = $app['session']->driver();
        $this->rememberLegacySession($store->getId());
        $visitorId = $store->get(VisitorService::SESSION_KEY);
        if (is_int($visitorId)) {
            $this->trackLegacyVisitor($visitorId);
        }
        if ($requestSessionId !== null) {
            $this->rememberLegacySession($requestSessionId);
        }

        $result = $this->toLegacyResponse($httpRequest, $response);
        $cookie = $this->sessionCookieHeader($response);
        if ($cookie !== null && is_int($visitorId)
            && ($store->getId() !== $requestSessionId || $visitorId !== $requestVisitorId)
        ) {
            $result = $result->withHeader('Set-Cookie', $cookie);
        }
        $this->releaseLegacyApp($app);

        return $result;
    }

    /**
     * Mỗi lần gọi đọc `config/cinema/*.php` từ env: đặt env cho một lần gọi rồi trả lại.
     *
     * @template T
     * @param array<string,string> $env
     * @param callable(): T $callback
     * @return T
     */
    protected function withLegacyEnv(array $env, callable $callback): mixed
    {
        $previous = [];
        foreach ($env as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        try {
            return $callback();
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    /**
     * Phiên đã đăng nhập; `$visitorId` cho trước ⇒ đăng nhập trên visitor đó (như rotateSession cũ).
     *
     * @return array{cookie:string, token:string, visitorId:int}
     */
    protected function loginCookie(int $userId, ?PDO $pdo = null, ?int $visitorId = null): array
    {
        return $this->legacySessionCookie($userId, $pdo, $visitorId);
    }

    /** Phiên khách đã có visitor và token CSRF (thay cho tạo guest session kiểu cũ). */
    protected function guestCookie(?PDO $pdo = null): array
    {
        return $this->legacySessionCookie(null, $pdo);
    }

    /**
     * Cho ca gọi service hoặc guard trực tiếp (không qua kernel): dựng app và mở session của cookie để
     * `Auth` đọc được. Không lưu session.
     */
    protected function startLegacySession(?string $cookie = null, ?PDO $pdo = null): void
    {
        $this->stopLegacySession();
        $app = $this->bootLegacyApp($pdo);
        $request = HttpRequest::create('/');
        $app->instance('request', $request);
        $store = $app['session']->driver();
        $id = $cookie === null ? null : $this->sessionIdFromCookie($cookie);
        if ($id !== null) {
            $store->setId($id);
        }
        $store->start();
        $request->setLaravelSession($store);
        // Như request vào fallback: chạy hai middleware phiên của nhóm web (hết hạn tuyệt đối, ràng buộc visitor).
        $route = new Route(['GET'], '{any}', ['uses' => UnmatchedController::class . '@__invoke']);
        $request->setRouteResolver(static fn (): Route => $route);
        $pass = static fn (): HttpResponse => new HttpResponse();
        $app->make(EnforceAuthAbsoluteLifetime::class)->handle($request, $pass);
        $app->make(ValidateVisitorSession::class)->handle($request, $pass);
        $this->legacyDirectApp = $app;
    }

    /** HTML của view Blade, để so với body response nhận từ kernel. */
    protected function renderBlade(string $view): string
    {
        $app = $this->bootLegacyApp(null);
        $html = $app['view']->make($view)->render();
        $this->releaseLegacyApp($app);

        return $html;
    }

    /** Ghi đè vài khóa trong payload session Laravel của cookie (dựng phiên quá hạn, v.v.). */
    protected function putLegacySessionValues(string $cookie, array $values): void
    {
        $id = $this->sessionIdFromCookie($cookie);
        if ($id === null) {
            throw new \LogicException('Cookie không trỏ tới phiên Laravel.');
        }
        $payload = array_replace($this->sessionPayload($cookie), $values);
        $this->legacyPdo()->prepare('UPDATE sessions SET payload = ? WHERE id = ?')
            ->execute([base64_encode(serialize($payload)), $id]);
    }

    protected function stopLegacySession(): void
    {
        if ($this->legacyDirectApp !== null) {
            $this->releaseLegacyApp($this->legacyDirectApp);
            $this->legacyDirectApp = null;
        }
    }

    protected function visitorIdFromCookie(string $cookie): ?int
    {
        $payload = $this->sessionPayload($cookie);
        $visitorId = $payload[VisitorService::SESSION_KEY] ?? null;

        return is_int($visitorId) ? $visitorId : null;
    }

    /** Token CSRF hiện tại của phiên mà cookie trỏ tới. */
    protected function csrfTokenFromCookie(string $cookie): ?string
    {
        $token = $this->sessionPayload($cookie)['_token'] ?? null;

        return is_string($token) ? $token : null;
    }

    protected function forgetSessionCookie(string $cookie): void
    {
        $id = $this->sessionIdFromCookie($cookie);
        if ($id === null) {
            return;
        }
        $this->legacyPdo()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
        unset($this->legacySessionIds[$id]);
    }

    #[After]
    protected function cleanupLegacyHttpRows(): void
    {
        $this->stopLegacySession();
        $ids = array_keys($this->legacySessionIds);
        $prefixes = $this->legacyCachePrefix === null ? [] : [$this->legacyCachePrefix];
        $this->legacySessionIds = [];
        $this->legacyCachePrefix = null;
        $this->legacyPdo = null;
        self::deleteLegacyRows($ids, $prefixes);
        foreach ($ids as $id) {
            unset(self::$legacyPendingIds[$id]);
        }
        foreach ($prefixes as $prefix) {
            unset(self::$legacyPendingPrefixes[$prefix]);
        }
    }

    /** Dự phòng khi `#[After]` không chạy (tearDown ném lỗi): dọn phần còn treo của class. */
    #[AfterClass]
    public static function cleanupLegacyHttpRowsAfterClass(): void
    {
        $ids = array_keys(self::$legacyPendingIds);
        $prefixes = array_keys(self::$legacyPendingPrefixes);
        self::$legacyPendingIds = [];
        self::$legacyPendingPrefixes = [];
        self::deleteLegacyRows($ids, $prefixes);
    }

    /**
     * @param list<string> $ids
     * @param list<string> $prefixes
     */
    private static function deleteLegacyRows(array $ids, array $prefixes): void
    {
        if ($ids === [] && $prefixes === []) {
            return;
        }

        // PDO riêng: PDO của test có thể đã đóng transaction hoặc là PDO giả.
        $pdo = self::freshLegacyPdo();
        if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'cinema_booking_test') {
            throw new \RuntimeException('Dọn sessions/cache chỉ chạy trên cinema_booking_test.');
        }
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 5');
        foreach (array_chunk($ids, 500) as $chunk) {
            $pdo->prepare('DELETE FROM sessions WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')')
                ->execute($chunk);
        }
        foreach ($prefixes as $prefix) {
            $pdo->prepare('DELETE FROM cache WHERE `key` LIKE ?')->execute([$prefix . '%']);
            $pdo->prepare('DELETE FROM cache_locks WHERE `key` LIKE ?')->execute([$prefix . '%']);
        }
    }

    private function rememberLegacySession(string $id): void
    {
        $this->legacySessionIds[$id] = true;
        self::$legacyPendingIds[$id] = true;
        self::registerLegacyShutdown();
    }

    /**
     * Ghi nhận (để dọn) phiên do response ngoài tiến trình test phát (Apache, tiến trình con):
     * mọi request nhóm `web` ghi một hàng `sessions` (Q-P4-5).
     *
     * @param string|list<string> $headers khối header thô hoặc danh sách dòng header
     * @param string|null $appKey khóa của tiến trình kia nếu khác APP_KEY của test
     */
    protected function rememberSessionsFromHeaders(string|array $headers, ?string $appKey = null): void
    {
        $lines = is_array($headers) ? $headers : (preg_split('/\R/', $headers) ?: []);
        foreach ($lines as $line) {
            if (preg_match('/^Set-Cookie:\s*cinema_session=([^;\r\n]+)/i', (string) $line, $match) !== 1) {
                continue;
            }
            $id = $this->sessionIdFromCookie(rawurldecode($match[1]), $appKey);
            if ($id !== null) {
                $this->rememberLegacySession($id);
            }
        }
    }

    private static function registerLegacyShutdown(): void
    {
        if (self::$legacyShutdownRegistered) {
            return;
        }
        // Tiến trình chết giữa ca (vd. hết bộ nhớ) không chạy After/AfterClass.
        register_shutdown_function(static function (): void {
            try {
                self::cleanupLegacyHttpRowsAfterClass();
            } catch (\Throwable) {
            }
        });
        self::$legacyShutdownRegistered = true;
    }

    private function bootLegacyApp(?PDO $pdo): Application
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->make(HttpKernel::class)->bootstrap();
        if ($this->legacyCachePrefix === null) {
            $this->legacyCachePrefix = 'p4-legacy-' . bin2hex(random_bytes(8)) . ':';
            self::$legacyPendingPrefixes[$this->legacyCachePrefix] = true;
        }
        self::registerLegacyShutdown();
        $app['config']->set('cache.prefix', $this->legacyCachePrefix);
        // Tắt dọn phiên theo xác suất: test không được xóa hàng `sessions` ngoài fixture của nó.
        $app['config']->set('session.lottery', [0, 100]);
        if ($pdo !== null) {
            $connection = $app['db']->connection('mysql');
            $connection->setPdo($pdo);
            $connection->setReadPdo($pdo);
            $this->legacyPdo = $pdo;
        }

        return $app;
    }

    /** Gỡ error/exception handler mà bootstrap đăng ký và cắt tham chiếu vòng để app cũ được giải phóng. */
    private function releaseLegacyApp(Application $app): void
    {
        HandleExceptions::flushState($this);
        $app->flush();
        gc_collect_cycles();
    }

    /** PDO gần nhất test truyền vào (thấy cả dữ liệu chưa commit của test), không có thì mở mới. */
    private function legacyPdo(): PDO
    {
        return $this->legacyPdo ??= $this->freshLegacyPdo();
    }

    private static function freshLegacyPdo(): PDO
    {
        return new PDO(
            sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                getenv('CINEMA_DB_HOST') ?: 'db',
                getenv('CINEMA_DB_PORT') ?: '3306',
                getenv('CINEMA_DB_NAME') ?: 'cinema_booking_test'
            ),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    /** Cùng khóa với app (APP_KEY của phpunit.xml), không phải dựng app chỉ để giải mã cookie. */
    private function legacyEncrypter(): Encrypter
    {
        return $this->legacyEncrypter ??= self::encrypterFor((string) getenv('APP_KEY'));
    }

    private static function encrypterFor(string $key): Encrypter
    {
        return new Encrypter(str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7)) : $key, 'AES-256-CBC');
    }

    /** @return array{cookie:string, token:string, visitorId:int} */
    private function legacySessionCookie(?int $userId, ?PDO $pdo, ?int $visitorId = null): array
    {
        $app = $this->bootLegacyApp($pdo);
        $request = HttpRequest::create('/');
        $app->instance('request', $request);
        $store = $app['session']->driver();
        $store->start();
        $request->setLaravelSession($store);
        if ($visitorId !== null) {
            $store->put(VisitorService::SESSION_KEY, $visitorId);
        }

        $visitors = $app->make(VisitorService::class);
        $visitor = $visitors->ensure();
        if ($userId !== null) {
            $visitors->attachUser($visitor, $userId);
            $app['auth']->guard()->login(User::query()->findOrFail($userId));
            $store->put(VisitorService::AUTH_STARTED_AT, CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'));
        }
        $store->save();

        $this->rememberLegacySession($store->getId());
        $this->trackLegacyVisitor((int) $visitor->id);
        $encrypter = $this->legacyEncrypter();
        $name = $this->legacyCookieName();
        $result = [
            'cookie' => $encrypter->encrypt(CookieValuePrefix::create($name, $encrypter->getKey()) . $store->getId(), false),
            'token' => (string) $store->token(),
            'visitorId' => (int) $visitor->id,
        ];
        $this->releaseLegacyApp($app);

        return $result;
    }

    private function trackLegacyVisitor(int $visitorId): void
    {
        if (method_exists($this, 'trackSessionId')) {
            $this->trackSessionId($visitorId);
        }
    }

    private function legacyCookieName(): string
    {
        return 'cinema_session';
    }

    private function sessionIdFromCookie(string $cookie, ?string $appKey = null): ?string
    {
        if ($cookie === '') {
            return null;
        }
        $encrypter = $appKey === null ? $this->legacyEncrypter() : self::encrypterFor($appKey);
        try {
            $value = $encrypter->decrypt($cookie, false);
        } catch (DecryptException) {
            return null;
        }
        $id = CookieValuePrefix::validate($this->legacyCookieName(), (string) $value, $encrypter->getAllKeys());

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @return array<string,mixed> */
    private function sessionPayload(string $cookie): array
    {
        $id = $this->sessionIdFromCookie($cookie);
        if ($id === null) {
            return [];
        }
        $statement = $this->legacyPdo()->prepare('SELECT payload FROM sessions WHERE id = ?');
        $statement->execute([$id]);
        $payload = $statement->fetchColumn();
        if (!is_string($payload)) {
            return [];
        }
        $data = unserialize(base64_decode($payload), ['allowed_classes' => false]);

        return is_array($data) ? $data : [];
    }

    private function toHttpRequest(LegacyRequest $request): HttpRequest
    {
        [$server, $cookies, $attributes] = (fn (): array => [$this->serverParams, $this->cookies, $this->attributes])
            ->call($request);
        if (isset($attributes['__contentType'])) {
            $server['CONTENT_TYPE'] = (string) $attributes['__contentType'];
        }
        $content = isset($attributes['__rawBody']) ? (string) $attributes['__rawBody'] : null;

        $method = $request->getMethod();
        if (in_array($method, ['GET', 'HEAD'], true)) {
            $http = HttpRequest::create($request->getPath(), $method, $request->getQueryParams(), $cookies, [], $server, $content);
        } else {
            $query = $request->getQueryParams();
            $uri = $request->getPath() . ($query === [] ? '' : '?' . http_build_query($query));
            $http = HttpRequest::create($uri, $method, $request->getPostParams(), $cookies, [], $server, $content);
        }
        // Request::create() luôn điền REMOTE_ADDR; request cũ thiếu thì giữ thiếu.
        if (!array_key_exists('REMOTE_ADDR', $server)) {
            $http->server->remove('REMOTE_ADDR');
        }

        return $http;
    }

    private function toLegacyResponse(HttpRequest $request, HttpResponse $response): LegacyResponse
    {
        // Trang 404/405 công khai (không đánh dấu `no-store`): test route thật không được rơi vào đây.
        $this->legacyLastResultWasString = $request->route()?->getControllerClass() === UnmatchedController::class
            && in_array($response->getStatusCode(), [404, 405], true)
            && str_starts_with(strtolower((string) $response->headers->get('Content-Type')), 'text/html')
            && !str_contains((string) $response->headers->get('Cache-Control'), 'no-store');

        // Bỏ header Symfony tự thêm.
        $headers = [];
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            if (strcasecmp($name, 'Date') === 0) {
                continue;
            }
            $value = implode(', ', $values);
            if (strcasecmp($name, 'Cache-Control') === 0) {
                if ($value === 'no-cache, private') {
                    continue;
                }
                // Symfony tự thêm `private` khi header không có public/private.
                $value = preg_replace('/, private\z/', '', $value);
            }
            $headers[$name] = $value;
        }

        return new LegacyResponse($response->getStatusCode(), $headers, (string) $response->getContent());
    }

    /** `cinema_session=<giá trị đã mã hóa, không urlencode>; path=/; …` để test gửi lại nguyên giá trị. */
    /** Giá trị cookie phiên mà response gốc lần gọi gần nhất gửi xuống, kể cả khi phiên không đổi. */
    private function lastKernelSessionCookie(): ?string
    {
        foreach ($this->legacyLastKernelResponse?->headers->getCookies() ?? [] as $cookie) {
            if ($cookie->getName() === $this->legacyCookieName() && (string) $cookie->getValue() !== '') {
                return (string) $cookie->getValue();
            }
        }

        return null;
    }

    private function sessionCookieHeader(HttpResponse $response): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $this->legacyCookieName() && (string) $cookie->getValue() !== '') {
                $attributes = explode('; ', (string) $cookie, 2)[1] ?? '';

                return $cookie->getName() . '=' . $cookie->getValue() . ($attributes === '' ? '' : '; ' . $attributes);
            }
        }

        return null;
    }
}
