<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Trang `GET /admin/bookings`: khung HTML không chứa dữ liệu đơn; `admin-bookings.js` đọc qua
 * `/api/admin/bookings`. Có token CSRF cho nút "Gửi lại mail xác nhận". Quyền đã được AdminGate kiểm.
 */
final class BookingPageController
{
    public function index(Request $request): Response
    {
        return AdminResponses::writablePage($request, 'admin.bookings.index', [
            'page_title' => 'Đơn đặt vé',
            'admin_nav' => true,
        ], '[admin.bookings.page] page unavailable');
    }
}
