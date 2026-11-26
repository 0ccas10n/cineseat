<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\AuthServiceProvider;

// Đăng ký provider của ứng dụng.
return [
    AppServiceProvider::class,
    AuthServiceProvider::class,
];
