<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\UserSession;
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
        $visitor = is_int($visitorId) ? UserSession::query()->find($visitorId) : null;

        if ($visitor === null || !$this->visitors->isActive($visitor)) {
            $session->forget(VisitorService::SESSION_KEY);
            if (Auth::check()) {
                $this->logout($request);
            }
        } elseif (Auth::check() && ($visitor->user_id === null || (int) $visitor->user_id !== (int) Auth::id())) {
            $this->logout($request);
        } elseif (!Auth::check() && $visitor->user_id !== null) {
            // Bất biến: phiên guest chỉ giữ visitor chưa gắn user; payload guest ghi muộn không được mượn visitor của người khác.
            $session->forget(VisitorService::SESSION_KEY);
        } else {
            $this->visitors->touch($visitor);
        }

        return $next($request);
    }

    private function logout(Request $request): void
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
