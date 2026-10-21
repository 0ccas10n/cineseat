<?php

declare(strict_types=1);

/**
 * public/index.php — front controller.
 *
 * Luồng: Request → AppContext → Router → (Controller) → View/Response.
 * - Nạp autoload của Composer.
 * - Đọc config ứng dụng (timezone, debug, ...) + DB.
 * - Capture Request từ $_SERVER/$_GET/$_POST.
 * - Đăng ký route + handler 404/405 từ routes/web.php.
 * - Dispatch; nếu kết quả là Response → ghi status/headers/body.
 *   Nếu là string → echo. Nếu là mảng (hợp đồng cũ cho test) → bỏ qua
 *   (chỉ status code đã được Router/handler ghi qua http_response_code).
 *
 * Đây là điểm vào duy nhất của web. Apache DocumentRoot được đặt
 * đúng vào public/ trong docker/apache/000-default.conf.
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;

/** @var array<string, mixed> $appConfig */
$appConfig = require dirname(__DIR__) . '/config/app.php';

date_default_timezone_set((string) ($appConfig['timezone'] ?? 'UTC'));

// Bật render lỗi chi tiết ở dev; tắt ở production.
if (($appConfig['debug'] ?? false) === true) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
}

$request = Request::capture();
$context = new AppContext($appConfig);

$router = new Router();
/** @var callable $registerRoutes */
$registerRoutes = require dirname(__DIR__) . '/routes/web.php';
$registerRoutes($router, $context);

try {
    $response = $router->dispatch($request);
} catch (PDOException $e) {
    // Lỗi storage ở session lookup / refresh hoặc rate limit. KHÔNG fallback
    // cấp guest mới — lỗi DB ≠ "chưa có session". Log nội bộ, body tối thiểu.
    error_log('[auth] storage failure: ' . $e->getMessage());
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