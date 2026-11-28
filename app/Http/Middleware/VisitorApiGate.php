<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ExceptionSummary;
use App\Http\LegacyBridge;
use App\Http\Requests\Admin\FormBody;
use App\Http\Responses\PublicResponses;
use App\Models\UserSession;
use App\Services\AttemptLimiter;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\TooManyRequestsException;
use App\Services\VisitorService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guard của API giữ ghế/đặt vé, cùng thứ tự với before-hook cũ: đọc visitor (đã được
 * ValidateVisitorSession gia hạn) → POST thiếu visitor 401 → CSRF 403 → rate limit chỉ cho tạo hold.
 * Không dùng CSRF của framework vì nó cho qua request `same-origin` không có token. GET không tạo
 * visitor ở đây. Lỗi lưu trữ khi đọc visitor nổi lên handler 503 chung.
 */
final class VisitorApiGate
{
    private const RATE_LIMITED_PATH = '/api/holds';

    public function __construct(
        private readonly VisitorService $visitors,
        private readonly AttemptLimiter $limiter,
        private readonly LegacyBridge $bridge
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Laravel khớp HEAD vào route GET; API cũ trả 405 và `?start=1` không được tạo visitor (Q-P7-9).
        // shortcut: giao lại cho bridge, xóa cùng Router cũ ở P11.
        if ($request->getRealMethod() === 'HEAD') {
            return $this->bridge->handle($request);
        }

        $visitor = $this->visitors->current();
        if ($request->getRealMethod() !== 'POST') {
            return $next($request);
        }
        if ($visitor === null) {
            return $this->error(401, 'no_session');
        }
        if (!$this->hasValidToken($request)) {
            return $this->error(403, 'invalid_csrf');
        }
        if (AdminExactPath::rawPath($request) === self::RATE_LIMITED_PATH) {
            $limited = $this->limitHold($request, $visitor);
            if ($limited !== null) {
                return $limited;
            }
        }

        return $next($request);
    }

    /** Token trong body (kể cả rỗng hay sai kiểu) thắng header; không nhận token ở query. */
    private function hasValidToken(Request $request): bool
    {
        $body = FormBody::of($request);
        $token = array_key_exists('_token', $body) ? $body['_token'] : $request->server('HTTP_X_CSRF_TOKEN');
        $expected = $request->session()->token();

        return is_string($expected) && $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    private function limitHold(Request $request, UserSession $visitor): ?Response
    {
        $ip = $request->server('REMOTE_ADDR');
        try {
            // Hạn mức hold không có bucket theo email.
            $this->limiter->hit(
                'hold',
                AttemptLimiter::canonicalizeIp(is_string($ip) ? $ip : null) ?? '',
                (int) $visitor->id,
                null
            );
        } catch (TooManyRequestsException $e) {
            return PublicResponses::json(['error' => 'too_many_requests', 'retry_after' => $e->retryAfter], 429, 0)
                ->header('Retry-After', (string) $e->retryAfter);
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
