<?php

// Route quản trị: nạp trong nhóm web trừ CSRF của framework, qua AdminExactPath và AdminGate (bootstrap/app.php).

declare(strict_types=1);

use App\Http\Controllers\Admin\MoviePageController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/movies', [MoviePageController::class, 'index']);
