<?php

// Route quản trị: nạp trong nhóm web trừ CSRF của framework, qua ExactPath và AdminGate (bootstrap/app.php).

declare(strict_types=1);

use App\Http\Controllers\Admin\MovieController;
use App\Http\Controllers\Admin\MoviePageController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\RoomController;
use App\Http\Controllers\Admin\RoomPageController;
use App\Http\Controllers\Admin\ShowtimeController;
use App\Http\Controllers\Admin\ShowtimePageController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/movies', [MoviePageController::class, 'index']);

Route::get('/api/admin/payments', [PaymentController::class, 'index']);
Route::get('/api/admin/payments/detail', [PaymentController::class, 'detail']);

Route::get('/api/admin/movies', [MovieController::class, 'index']);
Route::post('/api/admin/movies', [MovieController::class, 'create']);
Route::get('/api/admin/movies/detail', [MovieController::class, 'detail']);
Route::post('/api/admin/movies/update', [MovieController::class, 'update']);
Route::post('/api/admin/movies/archive', [MovieController::class, 'archive']);

Route::get('/admin/rooms', [RoomPageController::class, 'index']);

Route::get('/api/admin/rooms', [RoomController::class, 'index']);
Route::post('/api/admin/rooms', [RoomController::class, 'create']);
Route::get('/api/admin/rooms/detail', [RoomController::class, 'detail']);
Route::get('/api/admin/rooms/seats', [RoomController::class, 'seatMap']);
Route::post('/api/admin/rooms/update', [RoomController::class, 'update']);
Route::post('/api/admin/rooms/seats/update', [RoomController::class, 'updateSeats']);

Route::get('/admin/showtimes', [ShowtimePageController::class, 'index']);
Route::get('/admin/showtimes/detail', [ShowtimePageController::class, 'detail']);
Route::get('/admin/showtimes/create', [ShowtimePageController::class, 'create']);

Route::get('/api/admin/showtimes', [ShowtimeController::class, 'index']);
Route::post('/api/admin/showtimes', [ShowtimeController::class, 'create']);
Route::get('/api/admin/showtimes/detail', [ShowtimeController::class, 'detail']);
Route::post('/api/admin/showtimes/publish', [ShowtimeController::class, 'publish']);
Route::post('/api/admin/showtimes/update', [ShowtimeController::class, 'update']);
Route::post('/api/admin/showtimes/cancel', [ShowtimeController::class, 'cancel']);
