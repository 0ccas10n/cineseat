<?php

declare(strict_types=1);

use App\Http\LegacyBridge;
use Illuminate\Support\Facades\Route;

// Router::fallback() chỉ nhận GET. Dùng any()->fallback() để nhận mọi phương thức
// của Laravel và chỉ khớp sau các route Laravel cụ thể.
Route::any('/', [LegacyBridge::class, 'handle'])->fallback();
Route::any('{any}', [LegacyBridge::class, 'handle'])->where('any', '.*')->fallback();
