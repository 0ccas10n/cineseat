<?php

declare(strict_types=1);

/**
 * config/cinema/google.php — đăng nhập bằng Google (Q21).
 *
 * Client ID/secret của OAuth client loại "Web application" trong Google Cloud Console, chỉ đọc từ env. Thiếu một trong
 * hai ⇒ nút Google ẩn và route trả 404. Redirect URI phải khai đúng chuỗi này trong Google Cloud Console.
 */
$appUrl = getenv('CINEMA_APP_URL') ?: 'http://localhost:8080';

return [
    'client_id' => getenv('CINEMA_GOOGLE_CLIENT_ID') ?: '',
    'client_secret' => getenv('CINEMA_GOOGLE_CLIENT_SECRET') ?: '',
    'redirect_uri' => rtrim($appUrl, '/') . '/auth/google/callback',
];
