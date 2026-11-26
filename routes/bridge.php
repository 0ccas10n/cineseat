<?php

declare(strict_types=1);

use App\Http\LegacyBridge;
use Illuminate\Support\Facades\Route;

// Giữ probe và callback thanh toán ngoài vòng đời phiên Laravel.
Route::get('/health', [LegacyBridge::class, 'handle']);
Route::post('/api/payments/fake/ipn', [LegacyBridge::class, 'handle']);

// Router::fallback() chỉ nhận GET. Dùng any()->fallback() để nhận mọi phương thức
// của Laravel và chỉ khớp sau các route Laravel cụ thể.
Route::any('/', [LegacyBridge::class, 'handle'])->fallback();
Route::any('{any}', [LegacyBridge::class, 'handle'])->where('any', '.*')->fallback();
