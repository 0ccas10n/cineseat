<?php

// Route quản trị: nạp trong nhóm web trừ CSRF của framework, qua AdminExactPath và AdminGate (bootstrap/app.php).

declare(strict_types=1);

use App\Http\Controllers\Admin\MovieController;
use App\Http\Controllers\Admin\MoviePageController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/movies', [MoviePageController::class, 'index']);

Route::get('/api/admin/movies', [MovieController::class, 'index']);
Route::post('/api/admin/movies', [MovieController::class, 'create']);
Route::get('/api/admin/movies/detail', [MovieController::class, 'detail']);
Route::post('/api/admin/movies/update', [MovieController::class, 'update']);
Route::post('/api/admin/movies/archive', [MovieController::class, 'archive']);
