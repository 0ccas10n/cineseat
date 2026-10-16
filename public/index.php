<?php
/**
 * public/index.php — front controller tối thiểu cho giai đoạn 1.
 *
 * Mục đích: chỉ kiểm tra Apache + PHP chạy được. Chưa có router, chưa có MVC.
 * Xem docs/integration-plan.md mục 2 bước 1.
 *
 * Lưu ý: file này nằm trong public/ — điểm vào duy nhất của web. Apache
 * DocumentRoot được đặt đúng vào public/ trong docker/apache/000-default.conf.
 */

declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <title>Cinema Booking</title>
</head>
<body>
    <h1>Cinema Booking</h1>
    <p>Môi trường phát triển — giai đoạn 1 (Docker + PHP + MySQL).</p>
</body>
</html>
