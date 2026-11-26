<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\LegacyBridge;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel bỏ `/` cuối trước khi khớp route, Router cũ thì không: URL có `/` cuối của route đã chuyển
 * vẫn phải nhận 404 như trước. `/movies/` không gắn middleware này (Q-P5-14 đã duyệt trả 200).
 * shortcut: giao lại cho bridge, xóa cùng Router cũ ở P11.
 */
final class LegacyTrailingSlash
{
    public function __construct(private readonly LegacyBridge $bridge)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (str_ends_with(explode('?', $request->getRequestUri(), 2)[0], '/')) {
            return $this->bridge->handle($request);
        }

        return $next($request);
    }
}
