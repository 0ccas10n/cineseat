<?php

// API giữ ghế, đặt vé và xem đơn bằng token: nạp trong nhóm web trừ CSRF của framework, qua AdminExactPath và VisitorApiGate (bootstrap/app.php).

declare(strict_types=1);

use App\Http\Controllers\Booking\BookingController;
use App\Http\Controllers\Booking\GuestBookingController;
use App\Http\Controllers\Booking\HoldController;
use Illuminate\Support\Facades\Route;

Route::get('/api/holds/current', [HoldController::class, 'current']);
Route::post('/api/holds', [HoldController::class, 'create']);
Route::post('/api/holds/replace', [HoldController::class, 'replace']);
Route::post('/api/holds/release', [HoldController::class, 'release']);

Route::get('/api/bookings/current', [BookingController::class, 'current']);
Route::post('/api/bookings', [BookingController::class, 'create']);
Route::post('/api/bookings/cancel', [BookingController::class, 'cancel']);
Route::post('/api/bookings/view', [GuestBookingController::class, 'view']);
