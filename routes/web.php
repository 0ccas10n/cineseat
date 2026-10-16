<?php

declare(strict_types=1);

use App\Controllers\HealthController;
use App\Controllers\HomeController;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\View;
use App\Models\HealthModel;

/**
 * routes/web.php — khai báo route cho web.
 *
 * Trả về closure nhận Router, đăng ký route + handler 404/405.
 * Front controller (public/index.php) require file này rồi gọi
 * closure để nhận Router đã cấu hình xong.
 *
 * Lưu ý bảo mật (theo AGENTS.md mục 3.1 + docs/architecture.md mục 3):
 * - Không truyền dữ liệu user vào class/method để instantiate tùy ý.
 * - Controller được tạo với View + Database đã cấu hình sẵn.
 */

return static function (Router $router): void {
    $view = new View();
    $database = new Database();

    $homeControllerFactory = static fn(): HomeController => new HomeController($view);
    $healthControllerFactory = static fn(): HealthController => new HealthController(
        $view,
        new HealthModel($database)
    );

    $router->get('/', static fn(Request $request): string => $homeControllerFactory()->index($request));

    // GET /health: Router → HealthController → HealthModel → View.
    // Model thực hiện SELECT NOW(); controller và view không truy vấn DB.
    $router->get('/health', static function (Request $request) use ($healthControllerFactory): Response {
        return $healthControllerFactory()->check($request);
    });

    $router->setNotFoundHandler(
        static function (Request $request) use ($homeControllerFactory): string {
            http_response_code(404);
            return $homeControllerFactory()->notFound($request);
        }
    );

    $router->setMethodNotAllowedHandler(
        static function (Request $request, array $allowed) use ($homeControllerFactory): string {
            http_response_code(405);
            header('Allow: ' . implode(', ', $allowed));
            return $homeControllerFactory()->methodNotAllowed($request, $allowed);
        }
    );
};
