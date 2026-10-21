<?php

declare(strict_types=1);

/**
 * Smoke helper — KHÔNG phải test tự động.
 *
 * Dựng app trên PHP built-in server với `CINEMA_DB_NAME=cinema_booking_test`
 * CHỈ cho process này, rồi chạy các bước B1–B6 của plan wave5c mục 8.2.
 *
 * Cố tình dùng built-in server (không phải Apache): KHÔNG suy ra kết luận
 * về `.htaccess` rewrite của Apache từ kết quả ở đây.
 *
 * Chạy (trong container app):
 *   php -S 127.0.0.1:8099 -t public public/index.php
 * rồi chạy từng lệnh curl với cookie jar.
 *
 * Guard: refuse nếu process này không trỏ cinema_booking_test.
 */

require __DIR__ . '/../../vendor/autoload.php';

$dsn = sprintf(
    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
    getenv('CINEMA_DB_HOST') ?: 'db',
    getenv('CINEMA_DB_PORT') ?: '3306',
    getenv('CINEMA_DB_NAME') ?: 'cinema_booking'
);

$pdo = new PDO(
    $dsn,
    getenv('CINEMA_DB_USER') ?: '',
    getenv('CINEMA_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$actual = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();

if ($actual !== 'cinema_booking_test') {
    fwrite(STDERR, "ABORT: process này đang trỏ '{$actual}', phải là cinema_booking_test.\n");
    exit(1);
}

echo "OK: process này trỏ {$actual}\n";