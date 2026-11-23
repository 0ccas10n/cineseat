<?php
declare(strict_types=1);

/**
 * config/database.php — cấu hình kết nối MySQL cho App\Core\Database.
 *
 * Mọi giá trị lấy từ biến môi trường (do compose.yaml truyền vào).
 * KHÔNG có giá trị mặc định cho password: thiếu thì fail loud, không silent.
 *
 * KHÔNG commit file có secret thật. .env (gitignore) chỉ chứa giá trị
 * cho máy local.
 */
return [
    'host'     => getenv('CINEMA_DB_HOST') ?: 'db',
    'port'     => (int) (getenv('CINEMA_DB_PORT') ?: 3306),
    'name'     => getenv('CINEMA_DB_NAME') ?: 'cinema_booking',
    'user'     => getenv('CINEMA_DB_USER') ?: '',
    'password' => getenv('CINEMA_DB_PASSWORD') ?: '',
    'charset'  => 'utf8mb4',
    'timeout'  => 5,
];
