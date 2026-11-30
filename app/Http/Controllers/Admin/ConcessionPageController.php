<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Trang `GET /admin/concessions`: khung HTML và token CSRF; `admin-concessions.js` đọc/ghi qua API. */
final class ConcessionPageController
{
    public function index(Request $request): Response
    {
        return AdminResponses::writablePage($request, 'admin.concessions.index', [
            'page_title' => 'Bắp nước',
            'admin_nav' => true,
        ], '[admin.concessions.page] page unavailable');
    }
}
