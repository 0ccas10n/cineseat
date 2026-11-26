<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\ExceptionSummary;
use App\Core\Request;
use App\Core\Response;
use App\Services\AttemptLimiter;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\TooManyRequestsException;

/**
 * RateLimitMiddleware — rate limit của route cũ (giữ hold) trên `AttemptLimiter` (Q-P4-6).
 * Chỉ gọi sau khi request đã qua session + CSRF.
 */
final class RateLimitMiddleware
{
    public function __construct(
        private readonly AttemptLimiter $limiter
    ) {}

    /**
     * @param string     $action     khóa trong `cinema.app.rate_limit`
     * @param array|null $sessionRow row visitor từ AppContext
     *
     * @return Response|null Response nếu bị chặn, null nếu cho qua
     */
    public function handle(Request $request, string $action, ?array $sessionRow = null): ?Response
    {
        $email = $request->getInput('email');
        $visitorId = $sessionRow['id'] ?? null;

        try {
            $this->limiter->hit(
                $action,
                AttemptLimiter::canonicalizeIp($request->getClientIp()) ?? '',
                $visitorId === null ? null : (int) $visitorId,
                is_scalar($email) ? (string) $email : null
            );
            return null;
        } catch (TooManyRequestsException $e) {
            return Response::tooManyRequests(
                json_encode([
                    'error' => 'too_many_requests',
                    'retry_after' => $e->retryAfter,
                ]),
                $e->retryAfter
            );
        } catch (ServiceUnavailableException $e) {
            // Trả 503 trực tiếp nên handler không report: ghi log đã che như route Laravel (A-03).
            error_log('[rate_limit] storage failure: ' . ExceptionSummary::of($e));

            return Response::serviceUnavailable(
                json_encode([
                    'error' => 'service_unavailable',
                    'message' => 'Rate limit service unavailable',
                ])
            );
        }
    }
}
