<?php

declare(strict_types=1);

/**
 * Child runner cho FrontControllerBootTest (F1c) — KHÔNG phải test tự động.
 *
 * Chạy public/index.php thật trong một process CLI riêng để kiểm wiring boot
 * (zend.exception_ignore_args, guard CINEMA_APP_KEYS) rồi in JSON một dòng.
 *
 * Usage: php -d zend.exception_ignore_args=0 front_controller_runner.php <mode> <requestUri> <errorLogFile> <sentinel>
 *   mode = front   : require public/index.php với $_SERVER tối thiểu
 *          control : không require (đối chứng: trace còn giữ tham số)
 *          sleep   : ngủ 30 s (chỉ để test timeout của harness)
 */

if ($argc !== 5) {
    fwrite(STDERR, "usage: <mode> <requestUri> <errorLogFile> <sentinel>\n");
    exit(2);
}
[, $mode, $requestUri, $errorLogFile, $sentinel] = $argv;

function f1cTraceProbe(string $s): string
{
    return (new \Exception())->getTraceAsString();
}

if ($mode === 'sleep') {
    sleep(30);
    exit(0);
}

$body = '';
if ($mode === 'front') {
    // CLI không giữ header() nên headers_list() rỗng: báo ID phiên Laravel qua stderr để test dọn
    // hàng `sessions`; shutdown vẫn chạy khi runner lỗi giữa chừng.
    register_shutdown_function(static function (): void {
        if (!class_exists(\Illuminate\Container\Container::class, false)) {
            return;
        }
        $app = \Illuminate\Container\Container::getInstance();
        if ($app->resolved('session')) {
            fwrite(STDERR, 'F1C_SESSION_ID=' . $app['session']->driver()->getId() . "\n");
        }
    });
    ini_set('error_log', $errorLogFile);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $requestUri;
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    ob_start();
    require dirname(__DIR__, 2) . '/public/index.php';
    $body = (string) ob_get_clean();
} elseif ($mode !== 'control') {
    fwrite(STDERR, "unknown mode\n");
    exit(2);
}

$loaded = [];
foreach (
    [
        'Application' => 'Illuminate\Foundation\Application',
        'Request' => 'Illuminate\Http\Request',
        'Router' => 'Illuminate\Routing\Router',
        'Database' => 'Illuminate\Database\DatabaseManager',
    ] as $name => $class
) {
    $loaded[$name] = class_exists($class, false);
}

echo json_encode([
    'status' => http_response_code(),
    'body' => $body,
    'headers' => headers_list(),
    'loaded' => $loaded,
    'ignoreArgs' => ini_get('zend.exception_ignore_args'),
    'trace' => f1cTraceProbe($sentinel),
], JSON_THROW_ON_ERROR), "\n";
