<?php

declare(strict_types=1);

namespace App\Core;

use App\Middleware\RateLimitMiddleware;
use App\Legacy\Models\Role;
use App\Legacy\Models\User;
use App\Legacy\Models\UserSession;
use App\Services\AuthService;
use App\Services\CsrfService;
use App\Services\RateLimitService;
use PDO;
use PDOException;

/**
 * AppContext — dependency dùng chung cho một request + quản lý vòng đời session.
 *
 * Ba trách nhiệm tách bạch:
 *  1. Dựng dependency (Database, SessionManager, CsrfService, AuthService,
 *     RateLimitMiddleware) một lần, dùng lại cho hook + controller.
 *  2. `loadSession()` — CHỈ ĐỌC (SELECT). `refreshSession()` — BƯỚC GHI
 *     (UPDATE expires_at). Hai bước tách tên và tách hàm để không ai đọc
 *     "load session" là hiểu cả luồng là read-only.
 *  3. Cookie phát ra đúng một lần ở entrypoint, qua 3 trạng thái tường minh.
 *
 * Quy tắc session (đã chốt wave5b + wave5c):
 * - Cookie không resolve (revoked / idle hết / absolute hết) → `null`.
 *   KHÔNG tự cấp guest mới ở đây — caller quyết định.
 * - Lỗi storage (PDOException) → nổi lên entrypoint → 503. Lỗi DB ≠
 *   "chưa có session"; cấp guest khi DB lỗi sẽ giấu sự cố và sinh rác.
 * - Chỉ GET form mới được tạo guest (để có token CSRF). POST thiếu session
 *   hợp lệ → 403, không tạo guest.
 */
final class AppContext
{
    /** Không có cập nhật cookie → không gắn header. */
    public const COOKIE_NONE = 'none';

    /** Có secret mới → gắn cookie chứa secret. */
    public const COOKIE_SET = 'set';

    /** Logout thành công → gắn cookie để xoá. Thắng mọi COOKIE_SET trước đó. */
    public const COOKIE_CLEAR = 'clear';

    private readonly Database $database;
    public readonly SessionManager $sessionManager;
    public readonly CsrfService $csrf;
    public readonly AuthService $auth;
    public readonly RateLimitMiddleware $rateLimit;

    /** Bảng tra RBAC (F1b); thiếu config ⇒ rỗng ⇒ mọi path trong vùng bảo vệ bị 403. */
    public readonly Permissions $permissions;

    /** @var array<string,mixed>|null session đã lookup + refresh thành công */
    private ?array $currentSession = null;

    /** Đã lookup lần nào chưa — bảo đảm 1 request chỉ SELECT 1 lần. */
    private bool $sessionResolved = false;

    /** Id request do server sinh, lười, một lần mỗi instance (audit F1b); không nhận từ client. */
    private ?string $requestId = null;

    private string $cookieState = self::COOKIE_NONE;
    private ?string $cookieSecret = null;

    /**
     * @param array<string,mixed> $appConfig nội dung config/cinema/app.php
     * @param Database|null        $database  test inject PDO qua đây
     */
    public function __construct(private readonly array $appConfig, ?Database $database = null)
    {
        $this->database = $database ?? new Database();

        $sessionConfig = $appConfig['session'] ?? [];
        $sessionConfig['app_env'] = $appConfig['app_env'] ?? 'development';

        $this->sessionManager = new SessionManager($this->database, $sessionConfig);
        $this->csrf = new CsrfService(
            new UserSession($this->database),
            $appConfig['csrf'] ?? []
        );
        $this->auth = new AuthService(
            $this->database,
            $this->sessionManager,
            new User($this->database),
            new UserSession($this->database),
            new Role($this->database)
        );
        $this->rateLimit = new RateLimitMiddleware(
            new RateLimitService($this->database, $appConfig['rate_limit'] ?? [])
        );
        $this->permissions = new Permissions($appConfig['permissions'] ?? []);
    }

    /**
     * Database dùng chung — `HealthModel` cần cùng connection với `AppContext`,
     * không mở thêm PDO cho `/` và `/health`.
     */
    public function database(): Database
    {
        return $this->database;
    }

    public function appEnv(): string
    {
        return (string) ($this->appConfig['app_env'] ?? 'development');
    }

    public function paymentConfig(): array
    {
        return $this->appConfig['payment'] ?? [];
    }

    public function appKeys(): string
    {
        return (string) ($this->appConfig['app_keys'] ?? '');
    }

    /** 16 byte ngẫu nhiên → 32 hex; không đọc header client, không trả ra response (D7). */
    public function requestId(): string
    {
        return $this->requestId ??= bin2hex(random_bytes(16));
    }

    // -----------------------------------------------------------------
    // Session — bước 1: load (chỉ đọc)
    // -----------------------------------------------------------------

    /**
     * Lookup session theo cookie. CHỈ SELECT, không ghi.
     *
     * Gọi nhiều lần trong một request chỉ SELECT một lần — cùng kết quả cho
     * hook (CSRF, rate limit) và controller.
     *
     * @return array<string,mixed>|null null = không có cookie / không resolve
     * @throws PDOException lỗi storage — caller (entrypoint) trả 503
     */
    public function loadSession(Request $request): ?array
    {
        if ($this->sessionResolved) {
            return $this->currentSession;
        }
        $this->sessionResolved = true;

        $secret = $this->sessionManager->getSessionSecret($request);
        if ($secret === null || $secret === '') {
            return null;
        }

        $row = $this->sessionManager->lookup(hash('sha256', $secret));
        if ($row !== null) {
            $this->currentSession = $row;
        }
        return $row;
    }

    /**
     * Bước 2: kéo idle expiry. UPDATE — khác hẳn `loadSession()`.
     *
     * Truyền `expectedSidHash` lấy từ chính row vừa resolve (CAS giữ nguyên ở
     * SessionManager). Không bỏ qua để tránh stale writer.
     *
     * `false` = session không còn đủ điều kiện (đã revoke, idle hết, absolute
     * hết, hoặc stale writer). Khi đó bỏ row khỏi context: KHÔNG dùng tiếp
     * row cũ, caller phải coi như không có session.
     */
    public function refreshSession(): bool
    {
        if ($this->currentSession === null) {
            return false;
        }

        $ok = $this->sessionManager->refreshActive(
            (int) $this->currentSession['id'],
            $this->sidHashFromRow($this->currentSession),
            $this->currentSession['user_id'] !== null
        );

        if (!$ok) {
            $this->currentSession = null;
        }
        return $ok;
    }

    /**
     * Row session hiện tại (đã load + refresh thành công), hoặc null.
     * Dùng chung cho CSRF, rate limit scope `session`, và controller.
     *
     * @return array<string,mixed>|null
     */
    public function currentSessionRow(): ?array
    {
        return $this->currentSession;
    }

    /**
     * Tạo guest session mới — CHỈ dùng cho GET form cần token CSRF.
     * Đồng thời đăng ký phát cookie.
     *
     * @return array{secret:string, sidHash:string, id:int}
     */
    public function createGuestSession(Request $request): array
    {
        $result = $this->sessionManager->createSession(null, $request);
        $this->emitSessionCookie($result['secret']);
        return $result;
    }

    // -----------------------------------------------------------------
    // Cookie — 3 trạng thái tường minh, gắn đúng 1 lần
    // -----------------------------------------------------------------

    /** Có secret mới cần phát cookie (đăng nhập thành công / tạo guest). */
    public function emitSessionCookie(string $secret): void
    {
        $this->cookieState = self::COOKIE_SET;
        $this->cookieSecret = $secret;
    }

    /**
     * Logout thành công → xoá cookie. Ghi sau mọi COOKIE_SET nên luôn thắng:
     * không bao giờ gửi lại secret vừa bị revoke.
     */
    public function emitClearedSessionCookie(): void
    {
        $this->cookieState = self::COOKIE_CLEAR;
        $this->cookieSecret = null;
    }

    /**
     * Gắn `Set-Cookie` vào response cuối. Gọi đúng một chỗ, ở entrypoint,
     * sau `dispatch()` — kể cả khi response đến từ `before` hook.
     */
    public function attachSessionCookie(Response $response): Response
    {
        if ($this->cookieState === self::COOKIE_CLEAR) {
            return $response->withHeader(
                'Set-Cookie',
                $this->sessionManager->buildCookieStringForEnv(null, 0)
            );
        }
        if ($this->cookieState === self::COOKIE_SET && $this->cookieSecret !== null) {
            return $response->withHeader(
                'Set-Cookie',
                $this->sessionManager->buildCookieStringForEnv($this->cookieSecret, null)
            );
        }
        return $response;
    }

    /**
     * `sid_hash` hex 64 từ row. Cột là BINARY(32) trên MySQL nên phải
     * `bin2hex`; SQLite giữ VARCHAR(64) nên dùng thẳng (khớh cách
     * `AuthService::sidHashFromRow` đọc cùng cột).
     */
    private function sidHashFromRow(array $row): string
    {
        $raw = (string) $row['sid_hash'];
        if ($this->database->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            return strtolower(bin2hex($raw));
        }
        return strtolower($raw);
    }
}