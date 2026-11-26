<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Legacy\Models\User;
use App\Models\User as AuthUser;
use App\Services\Auth\ServiceUnavailableException;
use Illuminate\Support\Facades\Gate;
use PDOException;

/**
 * Bảo vệ khu quản trị và staff: load session → refresh → user → permission theo route → CSRF.
 * Permission tra qua Gate (App\Providers\AuthServiceProvider, config/cinema/permissions.php) theo mã role của user:
 * path chưa map ⇒ forbidden; path đã map nhưng sai method ⇒ chỉ cần quyền với path, rồi để
 * Router trả 405 + Allow (người không có quyền với path không thăm dò được method).
 * Không tạo guest session hoặc lookup lại session qua AuthService.
 * `authorize()` chỉ quyết định; `handle()` đổi quyết định thành JSON cho API,
 * trang HTML tự đổi cùng mã lỗi sang phản hồi HTML. Không chứa chi tiết storage hay token.
 */
final class RoleMiddleware
{
    public const UNAUTHENTICATED = 'unauthenticated';
    public const FORBIDDEN = 'forbidden';
    public const INVALID_CSRF = 'invalid_csrf';
    public const SERVICE_UNAVAILABLE = 'service_unavailable';

    /** Method phải có CSRF token. GET/HEAD chỉ cần đăng nhập + quyền. */
    private const CSRF_REQUIRED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(private readonly AppContext $context)
    {
    }

    public function handle(Request $request): ?Response
    {
        $code = $this->authorize($request);
        if ($code === null) {
            return null;
        }

        return match ($code) {
            self::UNAUTHENTICATED => $this->jsonError(401, $code),
            self::FORBIDDEN, self::INVALID_CSRF => $this->jsonError(403, $code),
            // Mã lạ không được rơi thành cho qua: chặn như lỗi storage.
            default => $this->jsonError(503, self::SERVICE_UNAVAILABLE),
        };
    }

    /**
     * Chạy đúng một lần chuỗi kiểm tra; null nghĩa là được đi tiếp.
     *
     * @return self::UNAUTHENTICATED|self::FORBIDDEN|self::INVALID_CSRF|self::SERVICE_UNAVAILABLE|null
     */
    public function authorize(Request $request): ?string
    {
        $failure = $this->authenticate($request);
        if ($failure !== null) {
            return $failure;
        }

        $session = $this->context->currentSessionRow();
        try {
            if (!$this->hasRoutePermission($request, (int) $session['user_id'])) {
                return self::FORBIDDEN;
            }

            if (in_array($request->getMethod(), self::CSRF_REQUIRED_METHODS, true)) {
                $csrf = $this->context->csrf;
                // getInput() fallback query URL; chỉ nhận POST body hoặc header.
                $token = $request->getPost($csrf->fieldName())
                    ?? $request->getHeader($csrf->headerName());
                if (!$csrf->validateToken(
                    (int) $session['id'],
                    is_string($token) ? $token : null
                )) {
                    return self::INVALID_CSRF;
                }
            }
        } catch (PDOException | ServiceUnavailableException) {
            return self::SERVICE_UNAVAILABLE;
        }

        return null;
    }

    /** @return self::UNAUTHENTICATED|self::SERVICE_UNAVAILABLE|null */
    public function authenticate(Request $request): ?string
    {
        try {
            // Session không còn hợp lệ sau refresh phải bị loại bỏ.
            $session = $this->context->loadSession($request);
            if ($session !== null && !$this->context->refreshSession()) {
                $session = null;
            }

            if ($session === null || $session['user_id'] === null) {
                return self::UNAUTHENTICATED;
            }

            // Giữ kiểm tra user tồn tại và trạng thái active của luồng auth.
            $userId = (int) $session['user_id'];
            $user = (new User($this->context->database()))->findById($userId);
            if ($user === null || ($user['status'] ?? '') !== 'active') {
                return self::UNAUTHENTICATED;
            }
        } catch (PDOException | ServiceUnavailableException) {
            return self::SERVICE_UNAVAILABLE;
        }

        return null;
    }

    // shortcut: bảng route đọc từ AppContext->permissions, quyền của role đọc qua Gate (singleton Permissions),
    // hai nguồn cùng một file config; P11 gộp lại khi bỏ AppContext và lần đọc users thừa.
    /**
     * Path chưa map ⇒ false. Đúng method ⇒ cần permission của method đó. Sai method trên path
     * hợp lệ ⇒ có ít nhất một permission của path là đủ để Router trả 405 + Allow.
     * Quyết định qua Gate (AuthServiceProvider); Gate tra role mỗi lần hỏi, không cache:
     * thu hồi role có hiệu lực ngay request sau.
     */
    private function hasRoutePermission(Request $request, int $userId): bool
    {
        $permissions = $this->context->permissions;
        $byMethod = $permissions->methodsForPath($request->getPath());
        if ($byMethod === []) {
            return false;
        }

        $user = AuthUser::query()->find($userId);
        if ($user === null) {
            return false;
        }
        $gate = Gate::forUser($user);
        $required = $byMethod[$request->getMethod()] ?? null;
        $candidates = $required !== null ? [$required] : array_unique(array_values($byMethod));
        foreach ($candidates as $permission) {
            if ($gate->allows($permission)) {
                return true;
            }
        }
        return false;
    }

    /** Phản hồi lỗi thống nhất, chỉ công khai mã lỗi cố định. */
    private function jsonError(int $status, string $code): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode(['ok' => false, 'error' => $code], JSON_THROW_ON_ERROR)
        );
    }
}
