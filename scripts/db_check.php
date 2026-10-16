<?php
/**
 * scripts/db_check.php — kiểm tra kết nối PDO tới MySQL và chạy SELECT 1.
 *
 * Chạy TRONG container app:
 *   docker compose exec app php /var/www/html/scripts/db_check.php
 *
 * Mục đích: xác minh PDO + pdo_mysql + thông tin đăng nhập MySQL từ env
 * đều hoạt động. Thoát mã 0 nếu thành công, 1 nếu thất bại.
 *
 * KHÔNG in mật khẩu ra output — chỉ in kết quả SELECT.
 */

declare(strict_types=1);

// Lấy thông tin từ biến môi trường (do compose.yaml truyền vào).
$host = getenv('CINEMA_DB_HOST') ?: 'db';
$port = getenv('CINEMA_DB_PORT') ?: '3306';
$name = getenv('CINEMA_DB_NAME') ?: 'cinema_booking';
$user = getenv('CINEMA_DB_USER') ?: '';
$pass = getenv('CINEMA_DB_PASSWORD') ?: '';

if ($user === '' || $pass === '') {
    fwrite(STDERR, "Thiếu CINEMA_DB_USER hoặc CINEMA_DB_PASSWORD trong môi trường.\n");
    exit(1);
}

$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name);

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, "PDO kết nối thất bại: " . $e->getMessage() . "\n");
    exit(1);
}

// Chạy SELECT 1 để chứng minh kết nối + query hoạt động.
$stmt = $pdo->query('SELECT 1 AS ok');
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row || (int) $row['ok'] !== 1) {
    fwrite(STDERR, "SELECT 1 trả về kết quả không mong đợi.\n");
    exit(1);
}

$version = $pdo->query('SELECT VERSION() AS v')->fetch(PDO::FETCH_ASSOC);

echo "PDO kết nối MySQL OK\n";
echo "Server version: " . ($version['v'] ?? 'unknown') . "\n";
echo "SELECT 1 trả về: " . $row['ok'] . "\n";
exit(0);
