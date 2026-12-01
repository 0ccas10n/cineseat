<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Trang quản trị phim `GET /admin/movies?page=N`: khung HTML cho danh sách, chi tiết, form và lưu trữ.
 *
 * Khung không chứa dữ liệu phim: `admin-movies.js` đọc/ghi qua `/api/admin/movies*`.
 * Quyền đã được AdminGate kiểm; controller chỉ nhúng token CSRF của session để JS gửi qua header.
 */
final class MoviePageController
{
    /** Số nguyên lớn nhất JS Number giữ chính xác; `page` dùng làm số học phía trình duyệt. */
    private const MAX_PAGE = 9007199254740991;
    private const CANONICAL_POSITIVE_INTEGER = '/\A[1-9][0-9]*\z/D';

    public function index(Request $request): Response
    {
        $raw = $request->query->all()['page'] ?? null;
        $page = $raw === null ? '1' : $this->canonicalPage($raw);
        if ($page === null) {
            return AdminResponses::notFound();
        }

        return AdminResponses::writablePage($request, 'admin.movies.index', [
            'page_title' => 'Quản trị phim',
            'admin_nav' => true,
            'page' => $page,
        ], '[admin.movies.page] csrf token unavailable');
    }

    /** Khung trang `GET /admin/movies/import`: `admin-tmdb-import.js` làm việc qua `/api/admin/tmdb/*`. */
    public function import(Request $request): Response
    {
        return AdminResponses::writablePage($request, 'admin.movies.import', [
            'page_title' => 'Nhập phim từ TMDB',
            'admin_nav' => true,
        ], '[admin.movies.import] csrf token unavailable');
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
