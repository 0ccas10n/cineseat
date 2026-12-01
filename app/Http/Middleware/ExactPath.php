<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\UnmatchedController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel giải mã percent-encoding và bỏ `/` cuối trước khi khớp route. Route quản trị, API giữ ghế/đặt vé và
 * `/checkout` chỉ nhận path thô trùng đúng URI đã khai báo; mọi dạng khác bị từ chối như path không có route.
 */
final class ExactPath
{
    public function __construct(private readonly UnmatchedController $unmatched)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (self::rawPath($request) !== '/' . $request->route()->uri()) {
            return ($this->unmatched)($request);
        }

        return $next($request);
    }

    public static function rawPath(Request $request): string
    {
        return explode('?', (string) $request->server('REQUEST_URI', '/'), 2)[0];
    }
}
