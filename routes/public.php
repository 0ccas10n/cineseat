<?php

// API JSON công khai: nạp ngoài nhóm `web` nên không đọc, không ghi phiên và không phát cookie (Q-P5-2).

declare(strict_types=1);

use App\Http\Controllers\Public\ConcessionController;
use App\Http\Controllers\Public\ShowtimeSeatController;
use Illuminate\Support\Facades\Route;

Route::get('/api/showtime-seats', [ShowtimeSeatController::class, 'api']);
Route::get('/api/concessions', [ConcessionController::class, 'list']);
