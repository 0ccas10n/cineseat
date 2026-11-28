<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ExceptionSummary;
use App\Http\LegacyBridge;
use App\Models\UserSession;
use PDOException;
use App\Services\VisitorService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Ràng buộc phiên Laravel với visitor còn hiệu lực trước khi xác thực người dùng. */
final class ValidateVisitorSession
{
    public function __construct(private readonly VisitorService $visitors)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();

        if (!$session->has(VisitorService::SESSION_KEY)) {
            // Đăng nhập luôn gắn visitor, nên phiên đăng nhập thiếu visitor là payload cũ bị ghi lại.
            if (Auth::check()) {
                $this->logout($request);
            }

            return $next($request);
        }

        // Đọc theo ID thay vì current() để visitor bị thu hồi hoặc hết hạn cũng kéo theo đăng xuất.
        $visitorId = $session->get(VisitorService::SESSION_KEY);
        try {
            $visitor = is_int($visitorId) ? UserSession::query()->find($visitorId) : null;
        } catch (PDOException $error) {
            $this->deferToLegacyRoute($request, $error);

            return $next($request);
        }

        if ($visitor === null || !$this->visitors->isActive($visitor)) {
            $session->forget(VisitorService::SESSION_KEY);
            if (Auth::check()) {
                $this->logout($request);
            }
        } elseif (
            Auth::check()
            && ($visitor->user_id === null
                || (int) $visitor->user_id !== (int) Auth::id()
                // User bị khóa giữa phiên: route Laravel (Blade, guest, Gate) phải coi là đăng xuất như route cũ.
                // Auth::check() đã nạp hàng users nên không thêm query.
                || Auth::user()->status !== 'active')
        ) {
            $this->logout($request);
        } elseif (!Auth::check() && $visitor->user_id !== null) {
            // Bất biến: phiên guest chỉ giữ visitor chưa gắn user; payload guest ghi muộn không được mượn visitor của người khác.
            $session->forget(VisitorService::SESSION_KEY);
        } else {
            try {
                $this->visitors->touch($visitor);
            } catch (PDOException $error) {
                $this->deferToLegacyRoute($request, $error);

                return $next($request);
            }
            $this->visitors->remember($visitor);
        }

        return $next($request);
    }

    /**
     * Route cũ có định dạng 503 riêng (JSON/HTML, header): hoãn lỗi storage tới lúc nó đọc visitor.
     * Route quản trị, staff, trang tài khoản và trang xem đơn của khách trên Laravel cũng vậy (guard hoặc
     * controller của chúng trả JSON hay trang 503 riêng).
     * Route Laravel khác thì ném ngay cho handler 503 chung.
     * shortcut: nhánh bridge xóa cùng app/Legacy ở P11.
     */
    private function deferToLegacyRoute(Request $request, PDOException $error): void
    {
        if ($request->route()?->getControllerClass() !== LegacyBridge::class
            && !$request->is(
                'admin',
                'admin/*',
                'api/admin',
                'api/admin/*',
                'staff',
                'staff/*',
                'api/staff',
                'api/staff/*',
                'account',
                'account/*',
                'bookings/view'
            )
        ) {
            throw $error;
        }
        // Route cũ có thể không đọc visitor hoặc tự nuốt lỗi (RoleMiddleware): log ngay, đã che (D6).
        error_log('[visitor] storage failure: ' . ExceptionSummary::of($error));
        $request->attributes->set(VisitorService::STORAGE_FAILURE, $error);
    }

    private function logout(Request $request): void
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
