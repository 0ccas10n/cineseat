<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Auth\Permissions;
use App\Http\Requests\Admin\FormBody;
use App\Http\Responses\AdminResponses;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\VisitorService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guard của route quản trị và staff trên Laravel, cùng thứ tự với `RoleMiddleware` cũ: đăng nhập → quyền theo
 * map route trong config → CSRF. Không dùng CSRF của framework vì nó cho qua request `same-origin`
 * không có token. Chạy sau `ValidateVisitorSession`, nên user bị khóa hoặc visitor bị thu hồi đã bị đăng xuất.
 * shortcut: song song với `RoleMiddleware` (path chưa chuyển), gộp khi xóa Router cũ ở P11.
 */
final class AdminGate
{
    private const CSRF_REQUIRED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    private const CHECKIN_API = '/api/staff/checkins';

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $failure = $this->failure($request);
        } catch (PDOException | ServiceUnavailableException) {
            $failure = 'service_unavailable';
        }
        if ($failure === null) {
            return $next($request);
        }

        $status = match ($failure) {
            'unauthenticated' => 401,
            'forbidden', 'invalid_csrf' => 403,
            default => 503,
        };
        $path = AdminExactPath::rawPath($request);
        if (str_starts_with($path, '/api/')) {
            $response = AdminResponses::guardJson($status, $failure);

            // Chỉ API check-in gửi `no-store` khi bị chặn, như guard cũ.
            return $path === self::CHECKIN_API ? $response->header('Cache-Control', 'no-store') : $response;
        }

        return match ($status) {
            401 => response('', 302, ['Location' => '/login', 'Cache-Control' => 'no-store']),
            403 => AdminResponses::page('errors.403', ['page_title' => '403 — Không có quyền truy cập'], 403),
            default => AdminResponses::unavailablePage(),
        };
    }

    /** @return 'unauthenticated'|'forbidden'|'invalid_csrf'|'service_unavailable'|null null là được đi tiếp. */
    private function failure(Request $request): ?string
    {
        // Lỗi đọc visitor được middleware trước hoãn lại: phải xét trước khi tin trạng thái đăng nhập.
        if ($request->attributes->get(VisitorService::STORAGE_FAILURE) instanceof PDOException) {
            return 'service_unavailable';
        }

        // Đọc lại sau bước gia hạn visitor như guard cũ: tài khoản bị khóa giữa request không được thao tác tiếp.
        $user = Auth::user()?->fresh();
        if ($user === null || $user->status !== 'active') {
            return 'unauthenticated';
        }

        $method = $request->getRealMethod() === 'HEAD' ? 'GET' : $request->getRealMethod();
        $permission = app(Permissions::class)->permissionForRoute($method, AdminExactPath::rawPath($request));
        if ($permission === null || !Gate::forUser($user)->allows($permission)) {
            return 'forbidden';
        }

        if (in_array($method, self::CSRF_REQUIRED_METHODS, true)) {
            // Token trong body (kể cả rỗng hay sai kiểu) thắng header; không nhận token ở query.
            $body = FormBody::of($request);
            $token = array_key_exists('_token', $body) ? $body['_token'] : $request->server('HTTP_X_CSRF_TOKEN');
            $expected = $request->session()->token();
            // Phiên có token rỗng không được khớp với token rỗng của request.
            if (!is_string($expected) || $expected === '' || !is_string($token) || !hash_equals($expected, $token)) {
                return 'invalid_csrf';
            }
        }

        return null;
    }
}
