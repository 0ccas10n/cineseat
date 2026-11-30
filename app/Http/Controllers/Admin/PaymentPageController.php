<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Trang `GET /admin/payments`: khung HTML cho đối soát tay và sổ hoàn tiền. Khung không chứa dữ liệu thanh toán;
 * `admin-payments.js` đọc/ghi qua `/api/admin/*` và chỉ nhận token CSRF của phiên. Quyền đã được AdminGate kiểm.
 */
final class PaymentPageController
{
    public function index(Request $request): Response
    {
        return AdminResponses::writablePage($request, 'admin.payments.index', [
            'page_title' => 'Thanh toán',
            'admin_nav' => true,
        ], '[admin.payments.page] page unavailable');
    }
}
