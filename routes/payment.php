<?php

// Route thanh toán của trình duyệt: nạp trong nhóm web trừ CSRF của framework (controller tự kiểm theo
// thứ tự cũ), qua AdminExactPath (bootstrap/app.php).

declare(strict_types=1);

use App\Http\Controllers\Payment\FakePaymentController;
use App\Http\Controllers\Payment\PaymentController;
use Illuminate\Support\Facades\Route;

Route::post('/api/bookings/pay', [PaymentController::class, 'pay']);
Route::get('/api/bookings/payment-status', [PaymentController::class, 'status']);
Route::get('/payments/return', [PaymentController::class, 'returned']);

// Cổng giả lập không tồn tại ở production; vắng route thì request rơi xuống Router cũ và nhận 404.
if (config('cinema.app.app_env') !== 'production'
    && in_array('fake', (array) config('cinema.app.payment.enabled_providers'), true)
) {
    Route::get('/payments/fake/pay', [FakePaymentController::class, 'page']);
}
