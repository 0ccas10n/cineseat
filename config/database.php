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
            'options' => [
                // Chặn request treo khi DB không phản hồi, cùng giá trị mặc định với app/Core/Database.php.
                PDO::ATTR_TIMEOUT => 5,
                // Client MariaDB 11.8 dùng --ssl=off để dump/nạp schema khi MySQL dùng chứng chỉ tự ký.
                // shortcut: tắt TLS cho client dump/nạp trong mạng nội bộ, bật lại TLS kèm CA khi DB ra ngoài mạng này.
                Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false,
            ],
        ],
    ],
];
