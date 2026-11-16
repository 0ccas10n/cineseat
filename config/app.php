<?php
declare(strict_types=1);

return [
    'app_env'    => getenv('CINEMA_APP_ENV') ?: 'development',
    'debug'      => getenv('CINEMA_APP_ENV') !== 'production',
    'timezone'   => 'Asia/Ho_Chi_Minh',
    'app_name'   => 'Cinema Booking',
    'app_url'    => getenv('CINEMA_APP_URL') ?: 'http://localhost:8080',
    // Khóa TokenVault "kid:base64[,…]", khóa đầu active (F1c). Bắt buộc ở production.
    'app_keys'   => getenv('CINEMA_APP_KEYS') ?: '',

    // Session + CSRF config (đợt Identity/Auth, batch A — chưa wired toàn bộ).
    // Cookie Secure flag điều khiển bằng app_env: production bắt buộc bật.
    'session'    => [
        'cookie_name'              => 'cinema_session',
        'cookie_path'              => '/',
        'cookie_httponly'          => true,
        'cookie_samesite'          => 'Lax',
        // TTL idle: guest & auth đều 24h.
        'ttl_guest_idle_seconds'   => 86400,
        'ttl_auth_idle_seconds'    => 86400,
        // TTL absolute (chỉ auth): 7 ngày từ auth_started_at trong payload.
        'ttl_auth_absolute_seconds' => 604800,
    ],
    'csrf'       => [
        'field_name'    => '_csrf_token',
        'header_name'   => 'X-CSRF-Token',
        'payload_key'   => 'csrf',
    ],

    // Rate limit config (batch rate limit nền)
    'rate_limit' => [
        'login' => [
            'window_seconds' => 900,    // 15 phút
            'per_session'   => 10,
            'per_ip'        => 50,
            'per_email_ip'  => 5,
        ],
        'register' => [
            'window_seconds' => 900,    // 15 phút
            'per_session'   => 5,
            'per_ip'        => 20,
            'per_email_ip'  => 3,
        ],
        // Chỉ áp cho POST /api/holds (tạo hold); đổi/bỏ giữ không tính.
        // Request giữ ghế không có email nên scope email_ip không phát sinh.
        'hold' => [
            'window_seconds' => 900,    // 15 phút
            'per_session'   => 20,
            'per_ip'        => 200,
        ],
    ],

    // RBAC theo permission (F1b); AppContext dựng App\Core\Permissions từ khoá này.
    'permissions' => require __DIR__ . '/permissions.php',

    // Cổng thanh toán (M2a); registry chặn `fake` ở production.
    'payment' => require __DIR__ . '/payment.php',
];
