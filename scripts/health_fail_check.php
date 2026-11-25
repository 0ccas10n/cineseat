<?php
declare(strict_types=1);

/**
 * scripts/health_fail_check.php — xác minh /health trả 503 khi DB thất bại
 * mà KHÔNG cần dừng/xóa MySQL đang dùng.
 *
 * Cách làm: tạo Database với config cố tình sai (host cổng đóng), gọi
 * HealthController::check() trực tiếp, in status + body để xác nhận:
 *  - HTTP 503
 *  - Body KHÔNG chứa password, DSN, stack trace, SQLSTATE.
 *
 * Đây là kịch bản cô lập: chỉ chạm cổng 127.0.0.1:1 (đóng), KHÔNG tác
 * động MySQL container.
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Controllers\HealthController;
use App\Core\Database;
use App\Core\Request;
use App\Core\View;
use App\Legacy\Models\HealthModel;

$db = new Database([
    'host' => '127.0.0.1',
    'port' => 1, // cổng đóng — PDO sẽ thất bại
    'name' => 'cinema_booking',
    'user' => 'cinema_app',
    'password' => 'TEST-FAIL-PASSWORD-DO-NOT-LOG-12345',
    'charset' => 'utf8mb4',
    'timeout' => 1,
]);

$controller = new HealthController(new View(), new HealthModel($db));
$response = $controller->check(Request::forTest('GET', '/health'));

$status = $response->getStatus();
$body = $response->getBody();

fwrite(STDOUT, "STATUS={$status}\n");
fwrite(STDOUT, "--- BODY ---\n{$body}\n--- END BODY ---\n");

// Xác minh nội dung an toàn.
$forbidden = [
    'TEST-FAIL-PASSWORD-DO-NOT-LOG-12345',
    'password',
    'SQLSTATE',
    'PDOException',
    '127.0.0.1',
    'localhost',
    'Trace',
    '#0 ',
    '#1 ',
    'Stack',
    'cinema_booking', // tên DB cũng nên được xem là DSN
];
$leaked = [];
foreach ($forbidden as $needle) {
    if (stripos($body, $needle) !== false) {
        $leaked[] = $needle;
    }
}
if ($leaked !== []) {
    fwrite(STDERR, "FAIL: body leaks forbidden tokens: " . implode(', ', $leaked) . "\n");
    exit(1);
}
if ($status !== 503) {
    fwrite(STDERR, "FAIL: status must be 503, got {$status}\n");
    exit(2);
}
fwrite(STDOUT, "OK: 503 + body is clean (no leak of password/DSN/stack trace).\n");
