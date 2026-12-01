<?php

declare(strict_types=1);

// Chỉ worker nạp cấu hình mail. DSN rỗng do adapter xử lý theo môi trường.
$dsn = getenv('CINEMA_MAIL_DSN');
$from = getenv('CINEMA_MAIL_FROM');
$app = require __DIR__ . '/app.php';

return [
    'dsn' => $dsn === false || $dsn === '' ? null : $dsn,
    'from_email' => $from === false || $from === '' ? 'no-reply@example.com' : $from,
    'from_name' => $app['app_name'],
    'timeout_seconds' => 5,
];
