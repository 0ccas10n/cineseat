<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Database;
use App\Core\ExceptionSummary;
use App\Http\Responses\AdminResponses;
use App\Legacy\Models\Movie;
use App\Legacy\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Trang quản trị suất chiếu: khung HTML cho danh sách, chi tiết và form tạo.
 *
 * Khung không chứa dữ liệu suất chiếu: JS tải và ghi qua `/api/admin/showtimes*`.
 * Chỉ form tạo đọc DB, và chỉ đọc danh mục phim/phòng chọn được. Quyền đã được AdminGate kiểm.
 */
final class ShowtimePageController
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
        $page = $raw === null ? '1' : $this->canonicalPositiveInteger($raw, self::MAX_PAGE);
        if ($page === null) {
            return AdminResponses::notFound();
        }

        return AdminResponses::page('admin.showtimes.index', [
            'page_title' => 'Quản trị suất chiếu',
            'admin_nav' => true,
            'page' => $page,
            'display_timezone' => $this->displayTimezone(),
        ]);
    }

    public function detail(Request $request): Response
    {
        $showtimeId = $this->canonicalPositiveInteger($request->query->all()['showtime_id'] ?? null, PHP_INT_MAX);
        if ($showtimeId === null) {
            return AdminResponses::notFound();
        }

        return AdminResponses::page('admin.showtimes.detail', [
            'page_title' => 'Chi tiết suất chiếu',
            'admin_nav' => true,
            'showtime_id' => $showtimeId,
            'display_timezone' => $this->displayTimezone(),
        ] + $this->csrf($request));
    }

    public function create(Request $request): Response
    {
        try {
            $movies = (new Movie($this->database))->listPublishedForAdmin();
            $rooms = (new Room($this->database))->listActiveForAdmin();
        } catch (Throwable $e) {
            error_log('[admin.showtimes.page] create form unavailable: ' . ExceptionSummary::of($e));

            return AdminResponses::unavailablePage();
        }

        return AdminResponses::page('admin.showtimes.create', [
            'page_title' => 'Tạo suất chiếu',
            'admin_nav' => true,
            'movies' => $movies,
            'rooms' => $rooms,
            'display_timezone' => $this->displayTimezone(),
        ] + $this->csrf($request));
    }

    /** Múi giờ hiển thị lấy thẳng từ config miền, không phụ thuộc `date_default_timezone_set()`. */
    private function displayTimezone(): string
    {
        return (string) config('cinema.app.timezone', 'UTC');
    }

    /** @return array{csrf_token:string,csrf_header:string} */
    private function csrf(Request $request): array
    {
        return ['csrf_token' => (string) $request->session()->token(), 'csrf_header' => 'X-CSRF-Token'];
    }

    /** Chuỗi số nguyên dương canonical không vượt $max, hoặc null. */
    private function canonicalPositiveInteger(mixed $value, int $max): ?string
    {
        if (!is_string($value) || preg_match(self::CANONICAL_POSITIVE_INTEGER, $value) !== 1) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed === false || $parsed > $max ? null : $value;
    }
}
