<?php

// IPN của cổng thanh toán: nạp ngoài nhóm `web` nên không đọc, không ghi phiên và không kiểm CSRF.

declare(strict_types=1);

use App\Http\Controllers\Payment\FakePaymentController;
use App\Http\Controllers\Payment\PayosWebhookController;
use App\Http\Controllers\Payment\VnpayIpnController;
use App\Http\Middleware\ExactPath;
use App\Http\Middleware\RequireFakeGateway;
use Illuminate\Support\Facades\Route;

// Cổng giả lập vắng mặt thì trả 404, vẫn không mở phiên.
Route::post('/api/payments/fake/ipn', [FakePaymentController::class, 'ipn'])
    ->middleware([RequireFakeGateway::class, ExactPath::class]);

// VNPay gọi IPN bằng GET; controller tự trả 404 khi cổng tắt.
Route::get('/api/payments/vnpay/ipn', VnpayIpnController::class)->middleware(ExactPath::class);

// Webhook payOS (POST JSON đã ký); controller tự trả 404 khi cổng tắt.
Route::post('/api/payments/payos/webhook', PayosWebhookController::class)->middleware(ExactPath::class);
