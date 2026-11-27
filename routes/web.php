<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Booking\CheckoutController;
use App\Http\Controllers\Public\HomeController;
use App\Http\Controllers\Public\ShowtimeSeatController;
use App\Http\Middleware\AdminExactPath;
use App\Http\Middleware\LegacyTrailingSlash;
use Illuminate\Support\Facades\Route;

// Application::withRouting() nạp file này trong nhóm web.
Route::get('/', [HomeController::class, 'index']);
Route::get('/movies', [HomeController::class, 'movie']);
Route::get('/showtimes/seats', [ShowtimeSeatController::class, 'page'])->middleware(LegacyTrailingSlash::class);
Route::get('/checkout', [CheckoutController::class, 'show'])->middleware(AdminExactPath::class);

Route::get('/login', [LoginController::class, 'show'])->name('login');
Route::post('/login', [LoginController::class, 'store'])
    ->middleware('auth.throttle:login')->name('identity.login.submit');
Route::get('/register', [RegisterController::class, 'show'])->name('register');
Route::post('/register', [RegisterController::class, 'store'])
    ->middleware('auth.throttle:register')->name('identity.register.submit');
Route::get('/logout', [LogoutController::class, 'show'])->name('logout');
Route::post('/logout', [LogoutController::class, 'destroy']);
