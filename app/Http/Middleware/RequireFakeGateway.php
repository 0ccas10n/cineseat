<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\LegacyBridge;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route cổng giả lập chỉ phục vụ ngoài production khi `fake` được bật. Kiểm lúc chạy chứ không lúc đăng ký
 * route, để `route:cache` không đóng băng quyết định.
 */
final class RequireFakeGateway
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('cinema.app.app_env') !== 'production'
            && in_array('fake', (array) config('cinema.app.payment.enabled_providers'), true)
        ) {
            return $next($request);
        }

        // Vắng cổng giả lập: Router cũ trả 404 như khi không có route.
        // shortcut: xóa cùng Router cũ ở P11.
        return app(LegacyBridge::class)->handle($request);
    }
}
