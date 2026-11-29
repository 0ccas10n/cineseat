<?php

declare(strict_types=1);

/**
 * config/payment.php — cổng thanh toán (M2a).
 *
 * `enabled_providers` là danh sách THÔ từ env (`CINEMA_PAYMENT_PROVIDERS`, phân cách dấu
 * phẩy); môi trường nào được dùng provider nào do `PaymentGatewayRegistry` quyết: production
 * liệt kê `fake` ⇒ boot thất bại, không âm thầm lọc bỏ.
 *
 * `fake.secret` không phải bí mật thật — FakeGateway không nhận tiền — nhưng vẫn đọc từ env
 * để dev/test có thể đổi; mặc định ghi rõ không dùng cho production.
 *
 * `vnpay` (sandbox) không có mặc định cho mã merchant và secret; return URL dựng từ `CINEMA_APP_URL`,
 * là địa chỉ khách dùng để mở ứng dụng.
 */
$configuredProviders = getenv('CINEMA_PAYMENT_PROVIDERS');
$defaultProviders = (getenv('CINEMA_APP_ENV') ?: 'development') === 'production' ? '' : 'fake';
// Chỉ chưa đặt hoặc rỗng mới dùng mặc định: giá trị sai (kể cả "0") phải bị registry từ chối.
$appUrl = (string) getenv('CINEMA_APP_URL');

return [
    'enabled_providers' => array_values(array_filter(
        array_map('trim', explode(',', $configuredProviders === false ? $defaultProviders : $configuredProviders)),
        static fn (string $provider): bool => $provider !== ''
    )),
    'fake' => [
        'secret' => getenv('CINEMA_PAYMENT_FAKE_SECRET') ?: 'fake-dev-secret-not-for-production',
        'merchant_account_code' => 'FAKE',
        'protocol_version' => 'fake-v1',
    ],
    'vnpay' => [
        'tmn_code' => getenv('CINEMA_VNPAY_TMN_CODE') ?: '',
        'hash_secret' => getenv('CINEMA_VNPAY_HASH_SECRET') ?: '',
        'return_base_url' => $appUrl !== '' ? $appUrl : 'http://localhost:8080',
    ],
];
