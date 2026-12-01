<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ExceptionSummary;
use App\Http\Controllers\UnmatchedController;
use App\Http\Requests\Admin\FormBody;
use App\Http\Responses\PublicResponses;
use App\Services\AttemptLimiter;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\TooManyRequestsException;
use App\Services\VisitorService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guard của API giữ ghế/đặt vé, theo thứ tự: đọc visitor (đã được
 * ValidateVisitorSession gia hạn) → POST thiếu visitor 401 → CSRF 403 → rate limit cho tạo hold và tạo đơn.
 * Không dùng CSRF của framework vì nó cho qua request `same-origin` không có token. GET không tạo
 * visitor ở đây. Lỗi lưu trữ khi đọc visitor nổi lên handler 503 chung.
 */
final class VisitorApiGate
{
    /** Path → action trong `cinema.app.rate_limit`; đổi/bỏ giữ ghế, hủy đơn và xem đơn không tính. */
    private const RATE_LIMITED = ['/api/holds' => 'hold', '/api/bookings' => 'booking_create'];

    public function __construct(
        private readonly VisitorService $visitors,
        private readonly AttemptLimiter $limiter,
        private readonly UnmatchedController $unmatched
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Laravel khớp HEAD vào route GET; API này trả 405 và `?start=1` không được tạo visitor (Q-P7-9).
        if ($request->getRealMethod() === 'HEAD') {
            return ($this->unmatched)($request);
        }

        $visitor = $this->visitors->current();
        if ($request->getRealMethod() !== 'POST') {
            return $next($request);
        }
        if ($visitor === null) {
            return $this->error(401, 'no_session');
        }
        if (!self::hasValidToken($request)) {
            return $this->error(403, 'invalid_csrf');
        }
        $action = self::RATE_LIMITED[ExactPath::rawPath($request)] ?? null;
        if ($action !== null) {
            $limited = self::limit($this->limiter, $request, (int) $visitor->id, $action);
            if ($limited !== null) {
                return $limited;
            }
        }

        return $next($request);
    }

    /** Token trong body (kể cả rỗng hay sai kiểu) thắng header; không nhận token ở query. */
    public static function hasValidToken(Request $request): bool
    {
        $body = FormBody::of($request);
        $token = array_key_exists('_token', $body) ? $body['_token'] : $request->server('HTTP_X_CSRF_TOKEN');
        $expected = $request->session()->token();

        return is_string($expected) && $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    /**
     * Tính một lượt của visitor cho `$action`; trả 429/503 JSON khi bị chặn, null khi được qua. Dùng chung với
     * `PaymentController::pay` (route đó không qua middleware này).
     */
    public static function limit(AttemptLimiter $limiter, Request $request, int $visitorId, string $action): ?Response
    {
        $ip = $request->server('REMOTE_ADDR');
        try {
            // Các action này không có bucket theo email.
            $limiter->hit($action, AttemptLimiter::canonicalizeIp(is_string($ip) ? $ip : null) ?? '', $visitorId, null);
        } catch (TooManyRequestsException $e) {
            return PublicResponses::json(['error' => 'too_many_requests', 'retry_after' => $e->retryAfter], 429, 0)
                ->header('Retry-After', (string) $e->retryAfter)
                ->header('Cache-Control', 'no-store');
        } catch (ServiceUnavailableException $e) {
            // Trả 503 trực tiếp nên handler không report: ghi log đã che (A-03).
            error_log('[rate_limit] storage failure: ' . ExceptionSummary::of($e));

            return PublicResponses::json(
                ['error' => 'service_unavailable', 'message' => 'Rate limit service unavailable'],
                503,
                0
            );
        }

        return null;
    }

    private function error(int $status, string $code): Response
    {
        return PublicResponses::json(['ok' => false, 'error' => $code], $status, JSON_UNESCAPED_UNICODE);
    }
}
