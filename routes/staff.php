<?php

// Route staff: nạp trong cùng nhóm guard với route quản trị (web trừ CSRF của framework, AdminExactPath,
// AdminGate; bootstrap/app.php).

declare(strict_types=1);

use App\Http\Controllers\Staff\CheckinController;
use Illuminate\Support\Facades\Route;

Route::get('/staff/checkin', [CheckinController::class, 'page']);
Route::post('/api/staff/checkins', [CheckinController::class, 'checkIn']);
