<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Http\Middleware\ExactPath;
use App\Http\Requests\Admin\FormBody;
use App\Models\User;
use App\Services\VisitorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use PDOException;

/**
 * Quyết định cho vùng quản trị và staff, theo thứ tự: đăng nhập → quyền theo bảng route trong config → CSRF.
 * Không dùng CSRF của framework vì nó cho qua request `same-origin` không có token. Chạy sau
 * `ValidateVisitorSession`, nên user bị khóa hoặc visitor bị thu hồi đã bị đăng xuất.
 */
final class AreaAccess
{
    public const UNAUTHENTICATED = 'unauthenticated';
    public const FORBIDDEN = 'forbidden';
    public const INVALID_CSRF = 'invalid_csrf';
    public const SERVICE_UNAVAILABLE = 'service_unavailable';

    private const CSRF_REQUIRED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private readonly Permissions $permissions,
        private readonly VisitorService $visitors
    ) {
    }

    /**
     * Request đã khớp route: `HEAD` xét như `GET`, method phải có trong bảng quyền.
     *
     * @return self::UNAUTHENTICATED|self::FORBIDDEN|self::INVALID_CSRF|self::SERVICE_UNAVAILABLE|null
     */
    public function authorizeRoute(Request $request): ?string
    {
        $method = $request->getRealMethod() === 'HEAD' ? 'GET' : $request->getRealMethod();

        return $this->decide($request, $method, false);
    }

    /**
     * Request không có controller nhận: path chưa map ⇒ forbidden; path đã map nhưng sai method ⇒ chỉ cần một
     * quyền bất kỳ của path để tầng sau trả 405 (người không có quyền với path không thăm dò được method).
     *
     * @return self::UNAUTHENTICATED|self::FORBIDDEN|self::INVALID_CSRF|self::SERVICE_UNAVAILABLE|null
     */
    public function authorizeUnmatched(Request $request): ?string
    {
        return $this->authenticateUnmatched() ?? $this->decide($request, $request->getRealMethod(), true);
    }

    /**
     * Chỉ kiểm đăng nhập, cho request không có controller nhận.
     *
     * @return self::UNAUTHENTICATED|self::SERVICE_UNAVAILABLE|null
     */
    public function authenticateUnmatched(): ?string
    {
        try {
            // Visitor có thể hết hạn sau middleware phiên: xét lại trước khi tin trạng thái đăng nhập.
            // `current()` cũng ném lại lỗi storage đã hoãn.
            if ($this->visitors->current() === null || $this->activeUser() === null) {
                return self::UNAUTHENTICATED;
            }
        } catch (PDOException | ServiceUnavailableException) {
            return self::SERVICE_UNAVAILABLE;
        }

        return null;
    }

    /** @return self::UNAUTHENTICATED|self::FORBIDDEN|self::INVALID_CSRF|self::SERVICE_UNAVAILABLE|null */
    private function decide(Request $request, string $method, bool $anyMethodOfPath): ?string
    {
        // Lỗi đọc visitor được middleware trước hoãn lại: phải xét trước khi tin trạng thái đăng nhập.
        if ($request->attributes->get(VisitorService::STORAGE_FAILURE) instanceof PDOException) {
            return self::SERVICE_UNAVAILABLE;
        }

        try {
            $user = $this->activeUser();
            if ($user === null) {
                return self::UNAUTHENTICATED;
            }

            $byMethod = $this->permissions->methodsForPath(ExactPath::rawPath($request));
            if (isset($byMethod[$method])) {
                $candidates = [$byMethod[$method]];
            } else {
                $candidates = $anyMethodOfPath ? array_unique(array_values($byMethod)) : [];
            }
            // Gate tra role mỗi lần hỏi, không cache: thu hồi role có hiệu lực ngay request sau.
            $gate = Gate::forUser($user);
            $allowed = false;
            foreach ($candidates as $permission) {
                if ($gate->allows($permission)) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                return self::FORBIDDEN;
            }

            if (in_array($method, self::CSRF_REQUIRED_METHODS, true) && !$this->hasValidToken($request)) {
                return self::INVALID_CSRF;
            }
        } catch (PDOException | ServiceUnavailableException) {
            return self::SERVICE_UNAVAILABLE;
        }

        return null;
    }

    /** Đọc lại sau bước gia hạn visitor: tài khoản bị khóa giữa request không được thao tác tiếp. */
    private function activeUser(): ?User
    {
        $user = Auth::user()?->fresh();

        return $user instanceof User && $user->status === 'active' ? $user : null;
    }

    /** Token trong body (kể cả rỗng hay sai kiểu) thắng header; không nhận token ở query. */
    private function hasValidToken(Request $request): bool
    {
        $body = FormBody::of($request);
        $token = array_key_exists('_token', $body) ? $body['_token'] : $request->server('HTTP_X_CSRF_TOKEN');
        $expected = $request->session()->token();

        // Phiên có token rỗng không được khớp với token rỗng của request.
        return is_string($expected) && $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }
}
