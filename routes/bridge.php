<?php

declare(strict_types=1);

use App\Http\LegacyBridge;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// Giữ probe và callback thanh toán ngoài vòng đời phiên Laravel.
Route::get('/health', [LegacyBridge::class, 'handle']);
Route::post('/api/payments/fake/ipn', [LegacyBridge::class, 'handle']);

// Route cũ chạy trên session Laravel; hook cũ tự kiểm CSRF (401/403 JSON/HTML cũ, Q-P4-3).
Route::middleware('web')->withoutMiddleware(PreventRequestForgery::class)->group(static function (): void {
    // Router::fallback() chỉ nhận GET. Dùng any()->fallback() để nhận mọi phương thức
    // của Laravel và chỉ khớp sau các route Laravel cụ thể.
    // Không dùng any('/'): route nạp sau cùng URI sẽ ghi đè `GET /` của file route Laravel.
    Route::match(['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], '/', [LegacyBridge::class, 'handle'])->fallback();
    Route::any('{any}', [LegacyBridge::class, 'handle'])->where('any', '.*')->fallback();
});
