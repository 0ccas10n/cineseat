<?php

// Nhận mọi request không khớp route nào: nạp cuối cùng, trong nhóm web trừ CSRF của framework
// (UnmatchedController tự kiểm đăng nhập, quyền và token theo vùng).

declare(strict_types=1);

use App\Http\Controllers\UnmatchedController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->withoutMiddleware(PreventRequestForgery::class)->group(static function (): void {
    // Route::fallback() chỉ nhận GET, còn thiếu method thì framework tự trả 405 hoặc `OPTIONS 200`.
    // Không dùng any('/'): route nạp sau cùng URI sẽ ghi đè `GET /` đã khai báo.
    Route::match(['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], '/', UnmatchedController::class)->fallback();
    Route::any('{any}', UnmatchedController::class)->where('any', '.*')->fallback();
});
