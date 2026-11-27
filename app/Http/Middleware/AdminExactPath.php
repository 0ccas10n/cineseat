<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\LegacyBridge;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel giải mã percent-encoding và bỏ `/` cuối trước khi khớp route, Router cũ so path thô.
 * Route quản trị, API giữ ghế/đặt vé và `/checkout` chỉ nhận path thô trùng đúng URI đã khai báo; mọi
 * dạng khác trả về Router cũ để giữ 401/403/404/405 như trước.
 * shortcut: giao lại cho bridge, xóa cùng Router cũ ở P11.
 */
final class AdminExactPath
{
    public function __construct(private readonly LegacyBridge $bridge)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (self::rawPath($request) !== '/' . $request->route()->uri()) {
            return $this->bridge->handle($request);
        }

        return $next($request);
    }

    public static function rawPath(Request $request): string
    {
        return explode('?', (string) $request->server('REQUEST_URI', '/'), 2)[0];
    }
}
