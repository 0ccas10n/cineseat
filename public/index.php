<?php

declare(strict_types=1);

// Câu lệnh đầu tiên: trace của mọi exception sau đó không giữ tham số (có thể là token/PII) — F1c D8.
ini_set('zend.exception_ignore_args', '1');

/**
 * public/index.php — front controller.
 *
 * Luồng: Request → AppContext → Router → (Controller) → View/Response.
 * - Nạp autoload của Composer.
 * - Đọc config ứng dụng (timezone, debug, ...) + DB.
 * - Capture Request từ $_SERVER/$_GET/$_POST.
 * - Đăng ký route + handler 404/405 từ routes/legacy.php.
 * - Dispatch; nếu kết quả là Response → ghi status/headers/body.
 *   Nếu là string → echo. Nếu là mảng (hợp đồng cũ cho test) → bỏ qua
 *   (chỉ status code đã được Router/handler ghi qua http_response_code).
 *
 * Đây là điểm vào duy nhất của web. Apache DocumentRoot được đặt
 * đúng vào public/ trong docker/apache/000-default.conf.
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\ExceptionSummary;
use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;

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

// PHP đặt Content-Type ở CONTENT_TYPE, còn getHeader chỉ đọc các khóa HTTP_*.
$request = Request::capture()->withAttribute('__contentType', (string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$context = new AppContext($appConfig);

$router = new Router();
/** @var callable $registerRoutes */
$registerRoutes = require dirname(__DIR__) . '/routes/legacy.php';
try {
    $registerRoutes($router, $context);
} catch (Throwable $e) {
    // Không log message/trace: lỗi cấu hình có thể mang vật liệu bí mật.
    error_log('[boot] payment configuration invalid: ' . get_class($e));
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8">'
        . '<title>503 — Service Unavailable</title></head><body>'
        . '<h1>503</h1><p>Dịch vụ tạm thời không sẵn sàng. Vui lòng thử lại sau.</p>'
        . '</body></html>';
    return;
}

try {
    $response = $router->dispatch($request);
} catch (PDOException $e) {
    // Lỗi storage ở session lookup / refresh hoặc rate limit. KHÔNG fallback
    // cấp guest mới — lỗi DB ≠ "chưa có session". Log nội bộ, body tối thiểu.
    error_log('[auth] storage failure: ' . ExceptionSummary::of($e));
    $response = Response::serviceUnavailable(
        '<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8">'
        . '<title>503 — Service Unavailable</title></head><body>'
        . '<h1>503</h1><p>Dịch vụ tạm thời không sẵn sàng. Vui lòng thử lại sau.</p>'
        . '</body></html>'
    );
}

if ($response instanceof Response) {
    // Cookie: đúng 1 nơi gắn, sau dispatch, kể cả khi Response đến từ
    // `before` hook (403/429) — guest vừa tạo sẽ mất cookie nếu bỏ qua.
    $response = $context->attachSessionCookie($response);

    // Hợp đồng mới (mục 1+3 yêu cầu giai đoạn 2): ghi status + headers + body.
    http_response_code($response->getStatus());
    foreach ($response->getHeaders() as $name => $value) {
        header(sprintf('%s: %s', $name, $value), true);
    }
    echo $response->getBody();
} elseif (is_string($response)) {
    echo $response;
}