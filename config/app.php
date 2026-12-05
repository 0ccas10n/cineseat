<?php

declare(strict_types=1);

$environment = getenv('CINEMA_APP_ENV') ?: 'development';

// Giữ múi giờ hiển thị và điều kiện bật debug của ứng dụng.
return [
    'name' => 'CINEVERSE',
    'env' => $environment,
    'debug' => $environment !== 'production',
    'timezone' => 'Asia/Ho_Chi_Minh',
    // Giao diện viết bằng tiếng Việt; bản tiếng Anh nằm ở lang/en.json, chọn qua SetLocale.
    'locale' => 'vi',
    'fallback_locale' => 'vi',
    'url' => getenv('CINEMA_APP_URL') ?: 'http://localhost:8080',
    'key' => env('APP_KEY'),
];
