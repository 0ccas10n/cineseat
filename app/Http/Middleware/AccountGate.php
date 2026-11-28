<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Responses\AdminResponses;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\VisitorService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guard của trang tài khoản, cùng hành vi guard cũ: lỗi đọc phiên ⇒ trang 503, chưa đăng nhập hoặc tài khoản
 * không còn `active` ⇒ 302 `/login` kèm `no-store`. Chạy sau `ValidateVisitorSession`.
 * shortcut: phần `/account/*` chưa khai báo vẫn do hook của Router cũ lo, xóa ở P11.
 */
final class AccountGate
{
    public function handle(Request $request, Closure $next): Response
    {
        // Lỗi đọc visitor được middleware trước hoãn lại: phải xét trước khi tin trạng thái đăng nhập.
        if ($request->attributes->get(VisitorService::STORAGE_FAILURE) instanceof PDOException) {
            return AdminResponses::unavailablePage();
        }

        try {
            // Đọc lại sau bước gia hạn visitor: tài khoản bị khóa giữa request không được xem tiếp.
            $user = Auth::user()?->fresh();
        } catch (PDOException | ServiceUnavailableException) {
            return AdminResponses::unavailablePage();
        }
        if ($user === null || $user->status !== 'active') {
            return response('', 302, ['Location' => '/login', 'Cache-Control' => 'no-store']);
        }

        return $next($request);
    }
}
