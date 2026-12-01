<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Trang `GET /admin/failed-mails`: khung HTML và token CSRF; `admin-failed-mails.js` đọc/ghi qua API. */
final class FailedMailPageController
{
    public function index(Request $request): Response
    {
        return AdminResponses::writablePage($request, 'admin.failed-mails.index', [
            'page_title' => 'Mail lỗi',
            'admin_nav' => true,
        ], '[admin.failed-mails.page] page unavailable');
    }
}
