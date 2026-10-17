<?php

declare(strict_types=1);

/**
 * scripts/db_test_prepare.php — chuẩn bị database test cho migrator.
 *
 * Tác vụ (chạy 1 lần, bằng root):
 *  1. Tạo database `cinema_booking_test` (nếu chưa có).
 *  2. Cấp quyền cho user `cinema_app` chỉ trên DB test (SELECT/INSERT/
 *     UPDATE/DELETE/CREATE/ALTER/DROP/INDEX/REFERENCES).
 *
 * Quy tắc an toàn:
 *  - KHÔNG đụng vào DB `cinema_booking` (dev) hay bất kỳ DB hệ thống nào.
 *  - KHÔNG in password ra STDOUT/STDERR/log.
 *  - Đọc root password từ `MYSQL_ROOT_PASSWORD` env; lấy `cinema_app` user
 *    từ `CINEMA_DB_USER` env.
 *  - Idempotent: chạy lại không lỗi.
 *  - Bảng `schema_migrations` KHÔNG tạo ở đây — migrator tự tạo.
 *
 * Chạy:
 *   docker compose exec -T -e CINEMA_APP_ENV=development app \
 *       php scripts/db_test_prepare.php
 */

require __DIR__ . '/../vendor/autoload.php';

// Lấy biến môi trường — KHÔNG in ra.
$rootPassword = getenv('MYSQL_ROOT_PASSWORD');
$appUser = getenv('CINEMA_DB_USER') ?: 'cinema_app';
$appPassword = getenv('CINEMA_DB_PASSWORD') ?: '';
$dbHost = getenv('CINEMA_DB_HOST') ?: 'db';
$dbPort = (int) (getenv('CINEMA_DB_PORT') ?: 3306);
$testDbName = 'cinema_booking_test';

if ($rootPassword === false || $rootPassword === '') {
    fwrite(STDERR, "[prepare] MYSQL_ROOT_PASSWORD is empty. Aborting.\n");
    exit(2);
}
if ($appUser === 'root' || $appUser === '') {
    fwrite(STDERR, "[prepare] CINEMA_DB_USER must not be root/empty. Aborting.\n");
    exit(2);
}

// Kết nối root (chỉ trong container, không publish port ra host).
$dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $dbHost, $dbPort);
try {
    $pdo = new PDO($dsn, 'root', $rootPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, "[prepare] Cannot connect as root: " . $e->getCode() . "\n");
    exit(3);
}

// 1. Tạo DB test (nếu chưa có).
$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$testDbName}` "
    . "DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
echo "[prepare] database '{$testDbName}' ready.\n";

// 2. Cấp quyền cho cinema_app trên DB test.
//    Cần xoá grant cũ trước để idempotent (vì CREATE USER nếu chưa có + REVOKE
//    grant cũ + GRANT grant mới).
try {
    $pdo->exec("REVOKE ALL PRIVILEGES ON `{$testDbName}`.* FROM `{$appUser}`@'%'");
} catch (PDOException $e) {
    // Bỏ qua — có thể user chưa có grant cũ.
}
try {
    $pdo->exec("REVOKE ALL PRIVILEGES ON `{$testDbName}`.* FROM `{$appUser}`@'localhost'");
} catch (PDOException $e) {
    // Bỏ qua.
}

// Tạo user nếu chưa tồn tại. MySQL 8.0+ yêu cầu explicit CREATE USER.
// Vì cấu hình MYSQL_USER trong compose.yaml đã tạo user này ở lần khởi tạo
// MySQL container, ta KHÔNG tạo lại — chỉ GRANT trên DB test.
$grants = [
    'SELECT', 'INSERT', 'UPDATE', 'DELETE',
    'CREATE', 'ALTER', 'DROP', 'INDEX', 'REFERENCES',
    'CREATE VIEW', 'SHOW VIEW', 'CREATE ROUTINE', 'ALTER ROUTINE',
    'EXECUTE', 'EVENT', 'TRIGGER',
];
$grantList = implode(', ', $grants);
$sql = "GRANT {$grantList} ON `{$testDbName}`.* TO `{$appUser}`@'%'";
$pdo->exec($sql);
$sql2 = "GRANT {$grantList} ON `{$testDbName}`.* TO `{$appUser}`@'localhost'";
try {
    $pdo->exec($sql2);
} catch (PDOException $e) {
    // localhost user có thể không tồn tại; bỏ qua.
}
$pdo->exec('FLUSH PRIVILEGES');
echo "[prepare] privileges granted to '{$appUser}' on '{$testDbName}'.\n";

// 3. Kết nối lại bằng cinema_app + CINEMA_DB_PASSWORD để xác minh quyền
//    thực sự có tác dụng (chỉ SELECT — không CREATE để tránh ảnh hưởng).
$dsnApp = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $testDbName);
try {
    $pdoApp = new PDO($dsnApp, $appUser, $appPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $row = $pdoApp->query('SELECT USER() AS u, DATABASE() AS d')->fetch();
    echo "[prepare] app-user connection OK: user=" . $row['u']
        . ", db=" . $row['d'] . "\n";
} catch (PDOException $e) {
    fwrite(STDERR, "[prepare] app-user cannot connect: " . $e->getCode() . "\n");
    exit(4);
}

echo "[prepare] done.\n";
