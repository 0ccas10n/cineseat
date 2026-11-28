<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\LegacyBridge;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel khớp `HEAD` vào route `GET`. Route có `GET` gây ghi (trang xem đơn của khách tạo visitor) trả `HEAD`
 * về Router cũ để giữ 405 (P9 Q-P9-6).
 * shortcut: giao lại cho bridge, xóa cùng Router cũ ở P11.
 */
final class LegacyHead
{
    public function __construct(private readonly LegacyBridge $bridge)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->getRealMethod() === 'HEAD') {
            return $this->bridge->handle($request);
        }

        return $next($request);
    }
}
