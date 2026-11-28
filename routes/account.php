<?php

// Trang "Vé của tôi": nạp trong nhóm web trừ CSRF của framework (chỉ có route đọc), qua AdminExactPath và
// AccountGate (bootstrap/app.php).

declare(strict_types=1);

use App\Http\Controllers\Account\BookingController;
use Illuminate\Support\Facades\Route;

Route::get('/account/bookings', [BookingController::class, 'index']);
Route::get('/account/bookings/show', [BookingController::class, 'show']);
