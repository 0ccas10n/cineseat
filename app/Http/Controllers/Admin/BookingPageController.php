<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use Illuminate\Http\Response;

/**
 * Trang `GET /admin/bookings`: khung HTML chỉ đọc. Khung không chứa dữ liệu đơn; `admin-bookings.js` đọc qua
 * `/api/admin/bookings`. Quyền đã được AdminGate kiểm.
 */
final class BookingPageController
{
    public function index(): Response
    {
        return AdminResponses::page('admin.bookings.index', ['page_title' => 'Đơn đặt vé', 'admin_nav' => true]);
    }
}
