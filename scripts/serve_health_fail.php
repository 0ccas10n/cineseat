<?php
declare(strict_types=1);

/**
 * scripts/serve_health_fail.php — chạy PHP built-in server với DB host
 * sai, phục vụ riêng /health để xác minh HTTP 503 end-to-end.
 *
 * KHÔNG dừng MySQL container. Chỉ dùng cổng 9090 trong container.
 *
 * Chạy: docker compose exec app php -S 127.0.0.1:9090 scripts/serve_health_fail.php
 *       curl http://127.0.0.1:9090/health
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\View;
use App\Controllers\HealthController;
use App\Legacy\Models\HealthModel;
use App\Core\Database;

// Ghi đè env: trỏ host vào cổng 1 (đóng), đặt password giả để xác minh
// Controller KHÔNG để lọt vào response.
putenv('CINEMA_DB_HOST=127.0.0.1');
putenv('CINEMA_DB_PORT=1');
putenv('CINEMA_DB_NAME=secret-db');
putenv('CINEMA_DB_USER=app');
putenv('CINEMA_DB_PASSWORD=END-TO-END-FAIL-SECRET-XYZ');

$router = new Router();
$view = new View();
$router->get('/health', static function (Request $r) use ($view): Response {
    $db = new Database();
    $controller = new HealthController($view, new HealthModel($db));
    return $controller->check($r);
});

$result = $router->dispatch(Request::capture());

if ($result instanceof Response) {
    http_response_code($result->getStatus());
    foreach ($result->getHeaders() as $name => $value) {
        header(sprintf('%s: %s', $name, $value), true);
    }
    echo $result->getBody();
} elseif (is_string($result)) {
    echo $result;
}
