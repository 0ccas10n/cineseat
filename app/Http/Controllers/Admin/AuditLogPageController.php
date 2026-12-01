<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use Illuminate\Http\Response;

/** Trang `GET /admin/audit-logs`: khung HTML chỉ đọc; `admin-audit-logs.js` đọc `/api/admin/audit-logs`. */
final class AuditLogPageController
{
    public function index(): Response
    {
        return AdminResponses::page('admin.audit-logs.index', ['page_title' => 'Nhật ký', 'admin_nav' => true]);
    }
}
