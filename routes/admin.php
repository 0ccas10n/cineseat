<?php

// Route quản trị: nạp trong nhóm web trừ CSRF của framework, qua ExactPath và AdminGate (bootstrap/app.php).

declare(strict_types=1);

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\AuditLogPageController;
use App\Http\Controllers\Admin\BookingController;
use App\Http\Controllers\Admin\BookingMailController;
use App\Http\Controllers\Admin\BookingPageController;
use App\Http\Controllers\Admin\ConcessionController;
use App\Http\Controllers\Admin\ConcessionPageController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DashboardPageController;
use App\Http\Controllers\Admin\FailedMailController;
use App\Http\Controllers\Admin\FailedMailPageController;
use App\Http\Controllers\Admin\MovieController;
use App\Http\Controllers\Admin\MoviePageController;
use App\Http\Controllers\Admin\PaymentActionController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\PaymentPageController;
use App\Http\Controllers\Admin\PriceRuleController;
use App\Http\Controllers\Admin\PriceRulePageController;
use App\Http\Controllers\Admin\RefundController;
use App\Http\Controllers\Admin\RoomController;
use App\Http\Controllers\Admin\RoomPageController;
use App\Http\Controllers\Admin\ShowtimeController;
use App\Http\Controllers\Admin\ShowtimePageController;
use App\Http\Controllers\Admin\TmdbController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/movies', [MoviePageController::class, 'index']);
Route::get('/admin/movies/import', [MoviePageController::class, 'import']);

Route::get('/admin/payments', [PaymentPageController::class, 'index']);

Route::get('/api/admin/payments', [PaymentController::class, 'index']);
Route::get('/api/admin/payments/detail', [PaymentController::class, 'detail']);
Route::post('/api/admin/payments/requeue', [PaymentActionController::class, 'requeue']);
Route::post('/api/admin/payments/dismiss', [PaymentActionController::class, 'dismiss']);
Route::post('/api/admin/payments/record-capture', [PaymentActionController::class, 'recordCapture']);
Route::post('/api/admin/payment-reviews/investigate', [PaymentActionController::class, 'investigate']);
Route::post('/api/admin/payment-reviews/resolve', [PaymentActionController::class, 'resolve']);
Route::post('/api/admin/refunds/request', [RefundController::class, 'request']);
Route::post('/api/admin/refunds/approve', [RefundController::class, 'approve']);
Route::post('/api/admin/refunds/cancel', [RefundController::class, 'cancel']);
Route::post('/api/admin/refunds/mark-processing', [RefundController::class, 'markProcessing']);
Route::post('/api/admin/refunds/record-result', [RefundController::class, 'recordResult']);
Route::post('/api/admin/refunds/record-external', [RefundController::class, 'recordExternal']);

Route::get('/admin', [DashboardPageController::class, 'index']);
Route::get('/api/admin/dashboard', [DashboardController::class, 'summary']);

Route::get('/admin/bookings', [BookingPageController::class, 'index']);

Route::get('/api/admin/bookings', [BookingController::class, 'index']);
Route::get('/api/admin/bookings/detail', [BookingController::class, 'detail']);
Route::post('/api/admin/bookings/resend-mail', [BookingMailController::class, 'resend']);

Route::get('/admin/price-rules', [PriceRulePageController::class, 'index']);
Route::get('/api/admin/price-rules', [PriceRuleController::class, 'index']);
Route::post('/api/admin/price-rules', [PriceRuleController::class, 'create']);
Route::post('/api/admin/price-rules/deactivate', [PriceRuleController::class, 'deactivate']);

Route::get('/admin/concessions', [ConcessionPageController::class, 'index']);
Route::get('/api/admin/concessions', [ConcessionController::class, 'index']);
Route::post('/api/admin/concessions', [ConcessionController::class, 'create']);
Route::post('/api/admin/concessions/update', [ConcessionController::class, 'update']);

Route::get('/admin/audit-logs', [AuditLogPageController::class, 'index']);
Route::get('/api/admin/audit-logs', [AuditLogController::class, 'index']);

Route::get('/admin/failed-mails', [FailedMailPageController::class, 'index']);
Route::get('/api/admin/failed-mails', [FailedMailController::class, 'index']);
Route::post('/api/admin/failed-mails/retry', [FailedMailController::class, 'retry']);

Route::get('/api/admin/movies', [MovieController::class, 'index']);
Route::post('/api/admin/movies', [MovieController::class, 'create']);
Route::get('/api/admin/movies/detail', [MovieController::class, 'detail']);
Route::post('/api/admin/movies/update', [MovieController::class, 'update']);
Route::post('/api/admin/movies/archive', [MovieController::class, 'archive']);
Route::post('/api/admin/movies/restore', [MovieController::class, 'restore']);

Route::get('/api/admin/tmdb/search', [TmdbController::class, 'search']);
Route::get('/api/admin/tmdb/preview', [TmdbController::class, 'preview']);
Route::get('/api/admin/tmdb/imported', [TmdbController::class, 'imported']);
Route::post('/api/admin/tmdb/import', [TmdbController::class, 'import']);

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
Route::get('/api/admin/showtimes/day', [ShowtimeController::class, 'day']);
Route::post('/api/admin/showtimes/publish', [ShowtimeController::class, 'publish']);
Route::post('/api/admin/showtimes/update', [ShowtimeController::class, 'update']);
Route::post('/api/admin/showtimes/cancel', [ShowtimeController::class, 'cancel']);
