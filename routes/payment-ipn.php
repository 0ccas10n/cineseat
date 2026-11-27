<?php

// IPN của cổng thanh toán: nạp ngoài nhóm `web` nên không đọc, không ghi phiên và không kiểm CSRF.

declare(strict_types=1);

use App\Http\Controllers\Payment\FakePaymentController;
use App\Http\Middleware\AdminExactPath;
use App\Http\Middleware\RequireFakeGateway;
use Illuminate\Support\Facades\Route;

// Cổng giả lập vắng mặt thì Router cũ trả 404, vẫn không mở phiên.
Route::post('/api/payments/fake/ipn', [FakePaymentController::class, 'ipn'])
    ->middleware([RequireFakeGateway::class, AdminExactPath::class]);
