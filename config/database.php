<?php

declare(strict_types=1);

// Chuẩn bị kết nối MySQL dùng UTC cho các giai đoạn chuyển đổi sau.
return [
    'default' => 'mysql',
    'connections' => [
        'mysql' => [
            'driver' => 'mysql',
            'host' => getenv('CINEMA_DB_HOST') ?: 'db',
            'port' => (int) (getenv('CINEMA_DB_PORT') ?: 3306),
            'database' => getenv('CINEMA_DB_NAME') ?: 'cinema_booking',
            'username' => (string) getenv('CINEMA_DB_USER'),
            'password' => (string) getenv('CINEMA_DB_PASSWORD'),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_0900_ai_ci',
            'timezone' => '+00:00',
        ],
    ],
];
