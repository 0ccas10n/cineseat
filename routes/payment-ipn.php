<?php

// IPN của cổng thanh toán: nạp ngoài nhóm `web` nên không đọc, không ghi phiên và không kiểm CSRF.

declare(strict_types=1);

use App\Http\Controllers\Payment\FakePaymentController;
use App\Http\LegacyBridge;
use App\Http\Middleware\AdminExactPath;
use Illuminate\Support\Facades\Route;

if (config('cinema.app.app_env') !== 'production'
    && in_array('fake', (array) config('cinema.app.payment.enabled_providers'), true)
) {
    Route::post('/api/payments/fake/ipn', [FakePaymentController::class, 'ipn'])->middleware(AdminExactPath::class);
} else {
    // Vắng cổng giả lập: Router cũ trả 404 mà không mở phiên.
    // shortcut: xóa cùng Router cũ ở P11.
    Route::post('/api/payments/fake/ipn', [LegacyBridge::class, 'handle']);
}
