<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Middleware\RoleMiddleware;

/**
 * Trang quản trị suất chiếu (chỉ đọc): khung HTML cho danh sách và chi tiết.
 *
 * Khung không đọc DB và không chứa dữ liệu nghiệp vụ: JS tải dữ liệu qua
 * `/api/admin/showtimes` và `/api/admin/showtimes/detail`. Quyền đã được guard
 * `/admin` kiểm trước handler; controller không kiểm lại.
 * Mọi phản hồi (kể cả phản hồi guard) gửi `Cache-Control: no-store` để trang
 * quản trị không bị cache lại sau khi đăng xuất.
 */
final class AdminShowtimePageController
{
    /** Số nguyên lớn nhất JS Number giữ chính xác; `page` dùng làm số học phía trình duyệt. */
    private const MAX_PAGE = 9007199254740991;
    private const CANONICAL_POSITIVE_INTEGER = '/\A[1-9][0-9]*\z/D';

    public function __construct(
        private readonly View $view,
        private readonly string $displayTimezone
    ) {
    }

    public function index(Request $request): Response
    {
        $raw = $request->getQuery('page');
        $page = $raw === null ? '1' : $this->canonicalPositiveInteger($raw, self::MAX_PAGE);
        if ($page === null) {
            return $this->notFound();
        }

        return $this->html(200, 'main', 'admin/showtimes/index', [
            'page_title' => 'Quản trị suất chiếu',
            'page' => $page,
            'display_timezone' => $this->displayTimezone,
        ]);
    }

    public function detail(Request $request): Response
    {
        // Id giữ nguyên dạng chuỗi tới JS để BIGINT không bị làm tròn qua Number.
        $showtimeId = $this->canonicalPositiveInteger($request->getQuery('showtime_id'), PHP_INT_MAX);
        if ($showtimeId === null) {
            return $this->notFound();
        }

        return $this->html(200, 'main', 'admin/showtimes/detail', [
            'page_title' => 'Chi tiết suất chiếu',
            'showtime_id' => $showtimeId,
            'display_timezone' => $this->displayTimezone,
        ]);
    }

    /** Đổi mã lỗi của RoleMiddleware::authorize() sang phản hồi HTML; mã lạ chặn như 503. */
    public function guardFailure(string $code): Response
    {
        return match ($code) {
            RoleMiddleware::UNAUTHENTICATED => Response::redirect('/login')
                ->withHeader('Cache-Control', 'no-store'),
            RoleMiddleware::FORBIDDEN, RoleMiddleware::INVALID_CSRF => $this->html(403, 'main', 'errors/403', [
                'page_title' => '403 — Không có quyền truy cập',
            ]),
            default => $this->html(503, '', 'health/unavailable', [
                'page_title' => '503 — Service Unavailable',
            ]),
        };
    }

    /** Chuỗi số nguyên dương canonical không vượt $max, hoặc null. */
    private function canonicalPositiveInteger(mixed $value, int $max): ?string
    {
        if (!is_string($value) || preg_match(self::CANONICAL_POSITIVE_INTEGER, $value) !== 1) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed > $max) {
            return null;
        }

        return $value;
    }

    private function notFound(): Response
    {
        return $this->html(404, '', 'errors/404', ['page_title' => '404 — Không tìm thấy trang']);
    }

    /** @param array<string,mixed> $data */
    private function html(int $status, string $layout, string $template, array $data): Response
    {
        // View dùng chung giữa controller: luôn đặt layout tường minh trước khi render.
        $body = $this->view->setLayout($layout)->render($template, $data);

        return new Response($status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ], $body);
    }
}
