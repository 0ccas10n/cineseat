<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Services\RateLimitService;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\TooManyRequestsException;

/**
 * RateLimitMiddleware — kiểm tra rate limit trước controller.
 *
 * KHÔNG wire vào routes/legacy.php trong batch này.
 * Integration test gọi trực tiếp.
 */
final class RateLimitMiddleware
{
    public function __construct(
        private readonly RateLimitService $rateLimitService
    ) {}

    /**
     * @param Request $request
     * @param string $action 'login'|'register'
     * @param array|null $sessionRow Row đã được AuthMiddleware verify
     *
     * @return Response|null Response nếu bị chặn, null nếu cho qua
     */
    public function handle(Request $request, string $action, ?array $sessionRow = null): ?Response
    {
        try {
            $this->rateLimitService->check($request, $action, $sessionRow);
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
            return Response::serviceUnavailable(
                json_encode([
                    'error' => 'service_unavailable',
                    'message' => 'Rate limit service unavailable',
                ])
            );
        }
    }
}
