<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use Illuminate\Http\Response;

/** Trang `GET /admin`: menu các trang quản trị và khung số liệu; `admin-dashboard.js` đọc `/api/admin/dashboard`. */
final class DashboardPageController
{
    public function index(): Response
    {
        return AdminResponses::page('admin.dashboard', ['page_title' => 'Quản trị', 'admin_nav' => true]);
    }
}
