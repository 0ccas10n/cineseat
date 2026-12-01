<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\UnmatchedController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel bỏ `/` cuối trước khi khớp route: URL có `/` cuối của route khai báo phải nhận 404.
 * `/movies/` không gắn middleware này (Q-P5-14 đã duyệt trả 200).
 */
final class RejectTrailingSlash
{
    public function __construct(private readonly UnmatchedController $unmatched)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (str_ends_with(explode('?', $request->getRequestUri(), 2)[0], '/')) {
            return ($this->unmatched)($request);
        }

        return $next($request);
    }
}
