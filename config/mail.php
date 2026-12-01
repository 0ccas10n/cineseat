<?php

declare(strict_types=1);

$mail = require __DIR__ . '/cinema/mail.php';

// Một mailer duy nhất: transport do `MailSettings` kiểm cấu hình rồi dựng (đăng ký ở AppServiceProvider).
return [
    'default' => 'cinema',
    'mailers' => [
        'cinema' => ['transport' => 'cinema'],
    ],
    'from' => ['address' => $mail['from_email'], 'name' => $mail['from_name']],
];
