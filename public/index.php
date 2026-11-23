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

use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use Illuminate\Http\Request;

/** @var array<string, mixed> $appConfig */
$appConfig = require dirname(__DIR__) . '/config/cinema/app.php';

date_default_timezone_set((string) ($appConfig['timezone'] ?? 'UTC'));

// Guard CINEMA_APP_KEYS (F1c D4): production thiếu/sai khóa ⇒ 503 trước khi dựng
// AppContext/Router/DB; môi trường khác chỉ cảnh báo. Log chỉ dùng safeReason().
try {
    $bootWarning = TokenVault::checkBoot((string) $appConfig['app_env'], (string) ($appConfig['app_keys'] ?? ''));
    if ($bootWarning !== null) {
        error_log('[boot] warning: ' . $bootWarning);
    }
} catch (TokenVaultException $e) {
    error_log('[boot] app keys invalid: ' . $e->safeReason());
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8">'
        . '<title>503 — Service Unavailable</title></head><body>'
        . '<h1>503</h1><p>Dịch vụ tạm thời không sẵn sàng. Vui lòng thử lại sau.</p>'
        . '</body></html>';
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
