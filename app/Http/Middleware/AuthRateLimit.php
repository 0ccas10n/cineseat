<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\AttemptLimiter;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\TooManyRequestsException;
use App\Services\VisitorService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthRateLimit
{
    public function __construct(private readonly AttemptLimiter $limiter)
    {
    }

    public function handle(Request $request, Closure $next, string $action): Response
    {
        // Chỉ đọc ID trong phiên đã qua CSRF, để request thất bại không tạo visitor.
        $visitorId = $request->session()->get(VisitorService::SESSION_KEY);
        $ip = $request->ip();
        if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            $ip = (string) inet_ntop(inet_pton($ip));
            if (str_starts_with($ip, '::ffff:')) {
                $ip = substr($ip, 7);
            }
        } else {
            $ip = '';
        }
        $email = $request->post('email');

        try {
            $this->limiter->hit(
                $action,
                $ip,
                is_int($visitorId) ? $visitorId : null,
                is_scalar($email) ? (string) $email : null
            );
        } catch (TooManyRequestsException $error) {
            return response()->json([
                'error' => 'too_many_requests',
                'retry_after' => $error->retryAfter,
            ], $error->statusCode(), $error->retryAfterHeaders());
        } catch (ServiceUnavailableException $error) {
            // Trả JSON trực tiếp nên handler không tự report, phải ghi log lỗi storage tại đây.
            report($error);

            return response()->json([
                'error' => 'service_unavailable',
                'message' => 'Rate limit service unavailable',
            ], $error->statusCode());
        }

        return $next($request);
    }
}
