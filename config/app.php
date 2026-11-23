<?php

declare(strict_types=1);

$environment = getenv('CINEMA_APP_ENV') ?: 'development';

// Giữ múi giờ hiển thị và điều kiện bật debug của ứng dụng.
return [
    'name' => 'Cinema Booking',
    'env' => $environment,
    'debug' => $environment !== 'production',
    'timezone' => 'Asia/Ho_Chi_Minh',
    'url' => getenv('CINEMA_APP_URL') ?: 'http://localhost:8080',
    'key' => env('APP_KEY'),
];
