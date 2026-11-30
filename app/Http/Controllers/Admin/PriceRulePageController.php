<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Trang `GET /admin/price-rules`: khung HTML và token CSRF; `admin-price-rules.js` đọc/ghi qua API. */
final class PriceRulePageController
{
    public function index(Request $request): Response
    {
        return AdminResponses::writablePage($request, 'admin.price-rules.index', [
            'page_title' => 'Giá vé',
            'admin_nav' => true,
        ], '[admin.price-rules.page] page unavailable');
    }
}
