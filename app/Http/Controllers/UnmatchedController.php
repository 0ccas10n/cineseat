<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\ExactPath;
use App\Http\Middleware\VisitorApiGate;
use App\Http\Responses\AdminResponses;
use App\Http\Responses\PublicResponses;
use App\Http\Responses\UnavailableResponse;
use App\Http\Routing\AllowedMethods;
use App\Services\Auth\AreaAccess;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\VisitorService;
use App\Support\ExceptionSummary;
use Illuminate\Http\Request;
use LogicException;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Mọi request không có controller nhận (path lạ, sai method, `HEAD`, `/` cuối, path mã hóa, cổng giả lập bị tắt):
 * middleware cũng gọi để từ chối. Thứ tự: guard theo vùng của path thô → 404 hoặc 405. Không tạo visitor.
 * Vùng được so theo segment trên path thô, nên `/administrator` hay `/%61dmin` không thuộc vùng quản trị.
 */
final class UnmatchedController
{
    private const CHECKIN_API = '/api/staff/checkins';

    private const PAYMENT_PATHS = [
        '/api/bookings/pay',
        '/api/bookings/payment-status',
        '/payments/return',
        '/payments/fake/pay',
    ];

    public function __construct(
        private readonly AreaAccess $access,
        private readonly VisitorService $visitors
    ) {
    }

    public function __invoke(Request $request): Response
    {
        try {
            // Cấu hình cổng thanh toán sai thì cả vùng không có controller cũng trả 503.
            app(PaymentGatewayRegistry::class);
        } catch (Throwable $e) {
            // Ngoại lệ cấu hình có thể chứa bí mật, chỉ ghi tên class.
            error_log('[boot] payment configuration invalid: ' . get_class($e));

            return $this->unavailable();
        }

        try {
            return $this->respond($request, ExactPath::rawPath($request));
        } catch (PDOException $e) {
            error_log('[auth] storage failure: ' . ExceptionSummary::of($e));

            return $this->unavailable();
        }
    }

    private function respond(Request $request, string $path): Response
    {
        $method = $request->getRealMethod();
        $htmlRead = in_array($method, ['GET', 'HEAD'], true)
            && $path !== '/health'
            && !str_starts_with($path, '/api/');
        // Menu thành viên chỉ hiện khi vùng cho phép đọc phiên; mặc định là menu khách.
        $member = false;
        $adminNav = false;

        if (self::within($path, '/api/admin') || self::within($path, '/api/staff')) {
            $failure = $this->access->authorizeUnmatched($request);
            if ($failure !== null) {
                $response = AdminResponses::guardJson(self::status($failure), $failure);

                // Chỉ API check-in gửi `no-store` khi bị chặn.
                return $path === self::CHECKIN_API ? $response->header('Cache-Control', 'no-store') : $response;
            }
        } elseif (self::within($path, '/admin') || self::within($path, '/staff')) {
            $failure = $this->access->authorizeUnmatched($request);
            if ($htmlRead && ($failure === null || $failure === AreaAccess::FORBIDDEN)) {
                $member = $this->isMember();
            }
            if ($failure !== null) {
                return $this->blockedPage($failure, $member);
            }
            $adminNav = self::within($path, '/admin');
        } elseif (self::within($path, '/api/holds')) {
            $blocked = $this->guardVisitorApi($request);
            if ($blocked !== null) {
                return $blocked;
            }
        } elseif (in_array($path, self::PAYMENT_PATHS, true)) {
            try {
                $this->visitors->current();
            } catch (PDOException $e) {
                error_log('[payments] session storage failure: ' . ExceptionSummary::of($e));

                return $this->paymentUnavailable($path);
            }
            if ($htmlRead) {
                $member = $this->isMember();
            }
        } elseif (self::within($path, '/api/bookings')) {
            $blocked = $this->guardVisitorApi($request);
            if ($blocked !== null) {
                return $blocked;
            }
        } elseif (self::within($path, '/account')) {
            $failure = $this->access->authenticateUnmatched($request);
            if ($failure === AreaAccess::UNAUTHENTICATED) {
                return response('', 302, ['Location' => '/login', 'Cache-Control' => 'no-store']);
            }
            if ($failure !== null) {
                return AdminResponses::unavailablePage();
            }
            if ($htmlRead) {
                $member = $this->isMember();
            }
        } elseif ($htmlRead) {
            $member = $this->isMember();
        }

        $nav = ['nav_guest' => !$member, 'admin_nav' => $adminNav];
        $allowed = AllowedMethods::for($path);
        if ($allowed === []) {
            return $this->notFound($path, $htmlRead, $nav);
        }
        if (!in_array($method, $allowed, true)) {
            return $this->methodNotAllowed($path, $method, $allowed, $htmlRead, $nav);
        }

        throw new LogicException('Route đã khai báo mà không có controller nhận.');
    }

    /** API giữ ghế/đặt vé: gia hạn visitor; riêng `POST` đòi phiên (401) rồi CSRF (403). */
    private function guardVisitorApi(Request $request): ?Response
    {
        $visitor = $this->visitors->current();
        if ($visitor !== null) {
            $this->visitors->touch($visitor);
        }
        if ($request->getRealMethod() !== 'POST') {
            return null;
        }
        if ($visitor === null) {
            return PublicResponses::json(['ok' => false, 'error' => 'no_session'], 401, JSON_UNESCAPED_UNICODE);
        }
        if (!VisitorApiGate::hasValidToken($request)) {
            return PublicResponses::json(['ok' => false, 'error' => 'invalid_csrf'], 403, JSON_UNESCAPED_UNICODE);
        }

        return null;
    }

    private function isMember(): bool
    {
        $visitor = $this->visitors->current();

        return $visitor !== null && $visitor->user_id !== null;
    }

    private function blockedPage(string $failure, bool $member): Response
    {
        return match (self::status($failure)) {
            401 => response('', 302, ['Location' => '/login', 'Cache-Control' => 'no-store']),
            403 => AdminResponses::page(
                'errors.403',
                ['page_title' => '403 — Không có quyền truy cập', 'nav_guest' => !$member],
                403
            ),
            default => AdminResponses::unavailablePage(),
        };
    }

    private function paymentUnavailable(string $path): Response
    {
        if ($path !== '/payments/return' && $path !== '/payments/fake/pay') {
            return response('{"ok":false}', 503, [
                'Content-Type' => 'application/json; charset=utf-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        $response = AdminResponses::unavailablePage();

        return $path === '/payments/fake/pay'
            ? $response->header('Referrer-Policy', 'no-referrer')
            : $response;
    }

    /** @param array{nav_guest:bool, admin_nav:bool} $nav */
    private function notFound(string $path, bool $htmlRead, array $nav): Response
    {
        $data = ['page_title' => '404 — Không tìm thấy trang'] + $nav;
        if (self::within($path, '/account')) {
            return AdminResponses::page('errors.not-found-page', $data, 404);
        }
        if (self::within($path, '/api')) {
            return $this->apiError(404, 'not_found');
        }

        return response()->view($htmlRead ? 'errors.not-found-page' : 'errors.not-found', $data, 404);
    }

    /**
     * @param list<string> $allowed
     * @param array{nav_guest:bool, admin_nav:bool} $nav
     */
    private function methodNotAllowed(
        string $path,
        string $method,
        array $allowed,
        bool $htmlRead,
        array $nav
    ): Response {
        $allow = ['Allow' => implode(', ', $allowed)];
        $data = [
            'page_title' => '405 — Phương thức không được phép',
            'method' => $method,
            'path' => $path,
            'allow' => $allowed,
        ] + $nav;
        if (self::within($path, '/account')) {
            return AdminResponses::page('errors.method-not-allowed', $data, 405)->withHeaders($allow);
        }
        if (self::within($path, '/api')) {
            return $this->apiError(405, 'method_not_allowed')->withHeaders($allow);
        }

        return response()->view(
            $htmlRead ? 'errors.method-not-allowed-page' : 'errors.method-not-allowed',
            $data,
            405,
            $allow
        );
    }

    private function apiError(int $status, string $error): \Illuminate\Http\Response
    {
        return AdminResponses::json($status, ['ok' => false, 'error' => $error])
            ->header('Cache-Control', 'no-store');
    }

    private function unavailable(): Response
    {
        return response(UnavailableResponse::HTML, 503, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** Mã chặn lạ không được rơi thành cho qua: chặn như lỗi storage. */
    private static function status(string $failure): int
    {
        return match ($failure) {
            AreaAccess::UNAUTHENTICATED => 401,
            AreaAccess::FORBIDDEN, AreaAccess::INVALID_CSRF => 403,
            default => 503,
        };
    }

    /** `$path` là đúng `$prefix` hoặc nằm dưới nó theo segment. */
    private static function within(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }
}
