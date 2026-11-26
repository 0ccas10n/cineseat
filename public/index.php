<?php

declare(strict_types=1);

// Câu lệnh đầu tiên: trace của mọi exception sau đó không giữ tham số (có thể là token/PII) — F1c D8.
ini_set('zend.exception_ignore_args', '1');

/**
 * public/index.php — front controller.
 *
 * Kiểm cấu hình bắt buộc trước khi Laravel chuyển request sang router cũ.
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Http\LegacyBridge;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use App\Services\Payment\PaymentGatewayRegistry;
use Illuminate\Http\Request;

/** @var array<string, mixed> $appConfig */
$appConfig = require dirname(__DIR__) . '/config/cinema/app.php';

date_default_timezone_set((string) ($appConfig['timezone'] ?? 'UTC'));

// Guard CINEMA_APP_KEYS (F1c D4): production thiếu/sai khóa ⇒ 503 trước khi dựng
// AppContext/Router/DB; môi trường khác chỉ cảnh báo. Log chỉ dùng safeReason().
$bootError = null;
try {
    $bootWarning = TokenVault::checkBoot((string) $appConfig['app_env'], (string) ($appConfig['app_keys'] ?? ''));
    if ($bootWarning !== null) {
        error_log('[boot] warning: ' . $bootWarning);
    }
} catch (TokenVaultException $e) {
    $bootError = 'app keys invalid: ' . $e->safeReason();
}

if ($bootError === null) {
    $appKey = env('APP_KEY');
    if (empty($appKey)) {
        if ($appConfig['app_env'] === 'production') {
            $bootError = 'APP_KEY is missing';
        } else {
            error_log('[boot] warning: APP_KEY is missing');
        }
    } elseif ($appConfig['app_env'] === 'production') {
        $keyBytes = is_string($appKey) && str_starts_with($appKey, 'base64:')
            ? base64_decode(substr($appKey, 7), true)
            : false;
        if ($keyBytes === false || strlen($keyBytes) !== 32) {
            $bootError = 'APP_KEY must contain 32 bytes encoded as base64 with the base64: prefix';
        } elseif ($keyBytes === str_repeat("\0", 32)) {
            // Khóa toàn 0 là khóa test công khai (phpunit.xml, compose.verify.yaml), không được dùng ở production.
            $bootError = 'APP_KEY must not be the all-zero test key';
        }
    }
}

// Route Laravel không đi qua bridge nên guard cấu hình cổng thanh toán phải nằm ở đây, nếu không trang
// công khai vẫn phục vụ khi production liệt kê cổng giả lập.
if ($bootError === null) {
    try {
        PaymentGatewayRegistry::fromConfig($appConfig['payment'] ?? [], (string) $appConfig['app_env']);
    } catch (Throwable $e) {
        // Ngoại lệ cấu hình có thể chứa bí mật, chỉ ghi tên class.
        $bootError = 'payment configuration invalid: ' . get_class($e);
    }
}

if ($bootError !== null) {
    error_log('[boot] ' . $bootError);
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    // Autoloader đã nạp ở đầu file nên đọc được hằng mà không cần boot Laravel.
    echo LegacyBridge::UNAVAILABLE_HTML;
    return;
}

// Bật render lỗi chi tiết ở dev; tắt ở production.
if (($appConfig['debug'] ?? false) === true) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
}

(require dirname(__DIR__) . '/bootstrap/app.php')->handleRequest(Request::capture());
