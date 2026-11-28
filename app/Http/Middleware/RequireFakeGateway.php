<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\UnmatchedController;
use App\Http\Routing\AllowedMethods;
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
        if (AllowedMethods::fakeGatewayEnabled()) {
            return $next($request);
        }

        // Vắng cổng giả lập: trả 404 như khi không có route.
        return app(UnmatchedController::class)($request);
    }
}
