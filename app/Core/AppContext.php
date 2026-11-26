<?php

declare(strict_types=1);

namespace App\Core;

use App\Legacy\LegacyCsrf;
use App\Middleware\RateLimitMiddleware;
use App\Models\UserSession;
use App\Services\AttemptLimiter;
use App\Services\VisitorService;
use Illuminate\Support\Facades\Auth;
use PDOException;

/**
 * AppContext — dependency dùng chung cho một request của route cũ.
 *
 * Từ P4, route cũ chạy trong nhóm `web` của Laravel: phiên là session Laravel, chủ sở hữu
 * hold/booking là visitor (`user_sessions`) do `VisitorService` quản lý, user lấy từ `Auth`.
 * Chữ ký public giữ nguyên để controller cũ không phải sửa.
 *
 * - `loadSession()` chỉ đọc visitor hiện tại; `refreshSession()` gia hạn visitor.
 * - Lỗi storage (PDOException) nổi lên bridge → 503. Không có visitor khác với lỗi.
 * - Chỉ những chỗ cần token CSRF mới tạo visitor (`createGuestSession()`, Q-P4-5).
 */
final class AppContext
{
    /** Giữ hằng cũ cho caller; Laravel tự phát cookie nên không còn trạng thái cookie. */
    public const COOKIE_NONE = 'none';
    public const COOKIE_SET = 'set';
    public const COOKIE_CLEAR = 'clear';

    private readonly Database $database;
    public readonly LegacyCsrf $csrf;
    public readonly RateLimitMiddleware $rateLimit;

    /** Bảng tra RBAC (F1b); thiếu config ⇒ rỗng ⇒ mọi path trong vùng bảo vệ bị 403. */
    public readonly Permissions $permissions;

    /** @var array{id:int, user_id:?int}|null */
    private ?array $currentSession = null;

    private ?UserSession $visitor = null;

    /** Đã lookup lần nào chưa — bảo đảm 1 request chỉ đọc visitor 1 lần. */
    private bool $sessionResolved = false;

    /** Id request do server sinh, lười, một lần mỗi instance (audit F1b); không nhận từ client. */
    private ?string $requestId = null;

    /**
     * @param array<string,mixed> $appConfig nội dung config/cinema/app.php
     * @param Database|null        $database  test inject PDO qua đây
     */
    public function __construct(private readonly array $appConfig, ?Database $database = null)
    {
        $this->database = $database ?? new Database();
        $this->csrf = new LegacyCsrf();
        $this->rateLimit = new RateLimitMiddleware(new AttemptLimiter());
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

    /**
     * Visitor hiện tại của session Laravel. CHỈ ĐỌC; gọi nhiều lần chỉ đọc một lần.
     *
     * @return array{id:int, user_id:?int}|null null = session chưa có visitor còn hiệu lực
     * @throws PDOException lỗi storage — bridge trả 503
     */
    public function loadSession(Request $request): ?array
    {
        if ($this->sessionResolved) {
            return $this->currentSession;
        }
        $this->sessionResolved = true;

        $this->visitor = app(VisitorService::class)->current();
        $this->currentSession = $this->visitor === null ? null : $this->row($this->visitor);

        return $this->currentSession;
    }

    /** Gia hạn visitor; `false` = không còn visitor hợp lệ, caller coi như không có session. */
    public function refreshSession(): bool
    {
        if ($this->currentSession === null || $this->visitor === null) {
            return false;
        }

        $visitors = app(VisitorService::class);
        if (!$visitors->isActive($this->visitor)) {
            $this->currentSession = null;
            $this->visitor = null;
            return false;
        }
        $visitors->touch($this->visitor);

        return true;
    }

    /** @return array{id:int, user_id:?int}|null */
    public function currentSessionRow(): ?array
    {
        return $this->currentSession;
    }

    /**
     * Visitor cho trang/API cần token CSRF (Q-P4-5): dùng visitor hiện có hoặc tạo mới.
     *
     * @return array{id:int}
     */
    public function createGuestSession(Request $request): array
    {
        return ['id' => (int) app(VisitorService::class)->ensure()->id];
    }

    /** Không còn tác dụng: Laravel tự phát cookie session. */
    public function emitSessionCookie(string $secret): void
    {
    }

    /** Không còn tác dụng: đăng xuất do route Laravel xử lý. */
    public function emitClearedSessionCookie(): void
    {
    }

    /** Không còn tác dụng: trả nguyên response. */
    public function attachSessionCookie(Response $response): Response
    {
        return $response;
    }

    /** @return array{id:int, user_id:?int} */
    private function row(UserSession $visitor): array
    {
        $userId = Auth::id();

        return ['id' => (int) $visitor->id, 'user_id' => $userId === null ? null : (int) $userId];
    }
}
