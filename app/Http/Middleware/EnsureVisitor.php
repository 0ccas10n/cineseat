<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\VisitorService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureVisitor
{
    public function __construct(private readonly VisitorService $visitors)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->visitors->ensure();

        return $next($request);
    }
}
