<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Responses\AdminResponses;
use App\Services\Auth\AreaAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guard của route quản trị và staff đã khai báo: quyết định ở `AreaAccess`, lớp này đổi mã chặn thành
 * JSON cho API và trang HTML cho phần còn lại.
 */
final class AdminGate
{
    private const CHECKIN_API = '/api/staff/checkins';
    /** API tiền và vận hành của quản trị thêm ở M7, nhập phim TMDB ở M6, lịch suất theo ngày ở đợt làm lại admin. */
    private const STRICT_API = '#\A/api/admin/(payments|payment-reviews|refunds|bookings|dashboard|price-rules'
        . '|concessions|audit-logs|failed-mails|tmdb|showtimes/day)(/|\z)#';

    /** Các route này luôn trả JSON `no-store`, kể cả khi bị chặn hay lỗi trước và sau controller. */
    public static function isStrictApi(string $rawPath): bool
    {
        return preg_match(self::STRICT_API, $rawPath) === 1;
    }

    public function __construct(private readonly AreaAccess $access)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $failure = $this->access->authorizeRoute($request);
        if ($failure === null) {
            return $next($request);
        }

        $status = match ($failure) {
            AreaAccess::UNAUTHENTICATED => 401,
            AreaAccess::FORBIDDEN, AreaAccess::INVALID_CSRF => 403,
            default => 503,
        };
        $path = ExactPath::rawPath($request);
        if (str_starts_with($path, '/api/')) {
            // Route ghi tiền: lỗi hạ tầng ở lớp chung luôn báo chưa rõ kết quả, như lỗi lưu phiên.
            $unknown = $status === 503 && self::isStrictApi($path) && $request->isMethod('POST');
            $response = AdminResponses::guardJson($status, $unknown ? 'commit_unknown' : $failure);

            // Check-in (như guard cũ) và API M7 gửi `no-store` cả khi bị chặn.
            return $path === self::CHECKIN_API || self::isStrictApi($path)
                ? $response->header('Cache-Control', 'no-store') : $response;
        }

        return match ($status) {
            401 => response('', 302, ['Location' => '/login', 'Cache-Control' => 'no-store']),
            403 => AdminResponses::page('errors.403', ['page_title' => '403 — Không có quyền truy cập'], 403),
            default => AdminResponses::unavailablePage(),
        };
    }
}
