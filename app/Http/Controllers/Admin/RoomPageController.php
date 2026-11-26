<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Database;
use App\Core\ExceptionSummary;
use App\Http\Responses\AdminResponses;
use App\Legacy\Models\Room;
use App\Services\AdminRoomService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Trang quản trị phòng `GET /admin/rooms?page=N`: khung HTML cho danh sách, chi tiết, form tạo/sửa.
 *
 * Khung không chứa dữ liệu phòng: `admin-rooms.js` đọc/ghi qua `/api/admin/rooms*`. Chỉ nhúng
 * danh sách rạp đang hoạt động cho form tạo và token CSRF của session. Quyền đã được AdminGate kiểm.
 */
final class RoomPageController
{
    /** Số nguyên lớn nhất JS Number giữ chính xác; `page` dùng làm số học phía trình duyệt. */
    private const MAX_PAGE = 9007199254740991;
    private const CANONICAL_POSITIVE_INTEGER = '/\A[1-9][0-9]*\z/D';

    public function __construct(private readonly Database $database)
    {
    }

    public function index(Request $request): Response
    {
        $raw = $request->query->all()['page'] ?? null;
        $page = $raw === null ? '1' : $this->canonicalPage($raw);
        if ($page === null) {
            return AdminResponses::notFound();
        }

        try {
            $cinemas = (new Room($this->database))->listActiveCinemasForAdmin();
        } catch (Throwable $e) {
            error_log('[admin.rooms.page] page unavailable: ' . ExceptionSummary::of($e));

            return AdminResponses::unavailablePage();
        }

        return AdminResponses::page('admin.rooms.index', [
            'page_title' => 'Quản trị phòng',
            'admin_nav' => true,
            'page' => $page,
            'cinemas' => $cinemas,
            'max_rows' => AdminRoomService::MAX_ROWS,
            'max_cols' => AdminRoomService::MAX_COLS,
            'csrf_token' => $request->session()->token(),
            'csrf_header' => 'X-CSRF-Token',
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
}
