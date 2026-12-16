<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Booking\CheckoutController;
use App\Http\Controllers\Booking\GuestBookingController;
use App\Http\Controllers\Public\AboutController;
use App\Http\Controllers\Public\HomeController;
use App\Http\Controllers\Public\PrivacyController;
use App\Http\Controllers\Public\ShowtimeSeatController;
use App\Http\Middleware\ExactPath;
use App\Http\Middleware\RejectHead;
use App\Http\Middleware\RejectTrailingSlash;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// Application::withRouting() nạp file này trong nhóm web.
Route::get('/', [HomeController::class, 'index']);
Route::get('/about', AboutController::class);
Route::get('/privacy', PrivacyController::class);
Route::get('/movies', [HomeController::class, 'movie']);
Route::get('/showtimes/seats', [ShowtimeSeatController::class, 'page'])->middleware(RejectTrailingSlash::class);
Route::get('/checkout', [CheckoutController::class, 'show'])->middleware(ExactPath::class);
// Chỉ đọc nên không cần CSRF của framework (không phát thêm cookie XSRF-TOKEN); `HEAD` không được tạo visitor.
Route::get('/bookings/view', [GuestBookingController::class, 'page'])
    ->middleware([ExactPath::class, RejectHead::class])
    ->withoutMiddleware(PreventRequestForgery::class);

Route::get('/login', [LoginController::class, 'show'])->name('login');
Route::post('/login', [LoginController::class, 'store'])
    ->middleware('auth.throttle:login')->name('identity.login.submit');
Route::get('/register', [RegisterController::class, 'show'])->name('register');
Route::post('/register', [RegisterController::class, 'store'])
    ->middleware('auth.throttle:register')->name('identity.register.submit');
// Đăng nhập Google (Q21); chưa cấu hình client thì controller trả 404.
Route::get('/auth/google', [GoogleLoginController::class, 'redirect'])->name('identity.google.redirect');
Route::get('/auth/google/callback', [GoogleLoginController::class, 'callback'])
    ->middleware('auth.throttle:login')->name('identity.google.callback');
Route::get('/logout', [LogoutController::class, 'show'])->name('logout');
Route::post('/logout', [LogoutController::class, 'destroy']);
