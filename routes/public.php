<?php

// API JSON công khai: nạp ngoài nhóm `web` nên không đọc, không ghi phiên và không phát cookie (Q-P5-2).

declare(strict_types=1);

use App\Http\Controllers\Public\ConcessionController;
use App\Http\Controllers\Public\HealthController;
use App\Http\Controllers\Public\ShowtimeSeatController;
use App\Http\Middleware\AdminExactPath;
use App\Http\Middleware\LegacyHead;
use App\Http\Middleware\LegacyTrailingSlash;
use Illuminate\Support\Facades\Route;

// Chỉ path thô đúng `/health` và method `GET`; biến thể path và `HEAD` bị từ chối như trước.
Route::get('/health', HealthController::class)->middleware([AdminExactPath::class, LegacyHead::class]);

Route::middleware(LegacyTrailingSlash::class)->group(static function (): void {
    Route::get('/api/showtime-seats', [ShowtimeSeatController::class, 'api']);
    Route::get('/api/concessions', [ConcessionController::class, 'list']);
});
