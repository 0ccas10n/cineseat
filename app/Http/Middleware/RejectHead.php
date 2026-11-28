<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\UnmatchedController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel khớp `HEAD` vào route `GET`. Route có `GET` gây ghi (trang xem đơn của khách tạo visitor) và `/health`
 * phải trả 405 cho `HEAD` (P9 Q-P9-6).
 */
final class RejectHead
{
    public function __construct(private readonly UnmatchedController $unmatched)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->getRealMethod() === 'HEAD') {
            return ($this->unmatched)($request);
        }

        return $next($request);
    }
}
