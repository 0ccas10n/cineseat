<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\ExceptionSummary;
use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Legacy\Models\Room;
use App\Services\AdminRoomService;
use RuntimeException;
use Throwable;

/**
 * Trang quản trị phòng `GET /admin/rooms?page=N`: khung HTML cho danh sách, chi tiết, form tạo/sửa.
 *
 * Khung không chứa dữ liệu phòng: `admin-rooms.js` đọc/ghi qua `/api/admin/rooms*`. Chỉ nhúng
 * dropdown rạp đang hoạt động (giống form tạo suất nhúng danh sách phòng) và token CSRF.
 * Quyền đã được guard `/admin` kiểm trước handler. Mọi phản hồi gửi `Cache-Control: no-store`.
 */
final class AdminRoomPageController
{
    /** Số nguyên lớn nhất JS Number giữ chính xác; `page` dùng làm số học phía trình duyệt. */
    private const MAX_PAGE = 9007199254740991;
    private const CANONICAL_POSITIVE_INTEGER = '/\A[1-9][0-9]*\z/D';

    public function __construct(
        private readonly View $view,
        private readonly AppContext $context,
        private readonly Room $rooms
    ) {
    }

    public function index(Request $request): Response
    {
        $raw = $request->getQuery('page');
        $page = $raw === null ? '1' : $this->canonicalPage($raw);
        if ($page === null) {
            return $this->html(404, '', 'errors/404', ['page_title' => '404 — Không tìm thấy trang']);
        }

        try {
            $session = $this->context->currentSessionRow();
            if ($session === null) {
                // Guard `/admin` luôn để lại session hợp lệ; thiếu nghĩa là route bị gọi ngoài guard.
                throw new RuntimeException('Không có session hiện tại để cấp CSRF token.');
            }
            $csrfToken = $this->context->csrf->getOrCreateToken((int) $session['id']);
            $cinemas = $this->rooms->listActiveCinemasForAdmin();
        } catch (Throwable $e) {
            error_log('[admin.rooms.page] page unavailable: ' . ExceptionSummary::of($e));
            return $this->html(503, '', 'health/unavailable', ['page_title' => '503 — Service Unavailable']);
        }

        return $this->html(200, 'main', 'admin/rooms/index', [
            'page_title' => 'Quản trị phòng',
            'page' => $page,
            'cinemas' => $cinemas,
            'max_rows' => AdminRoomService::MAX_ROWS,
            'max_cols' => AdminRoomService::MAX_COLS,
            'csrf_token' => $csrfToken,
            'csrf_header' => $this->context->csrf->headerName(),
        ]);
    }

    private function canonicalPage(mixed $value): ?string
    {
        if (!is_string($value) || preg_match(self::CANONICAL_POSITIVE_INTEGER, $value) !== 1) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return $parsed === false || $parsed > self::MAX_PAGE ? null : $value;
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
