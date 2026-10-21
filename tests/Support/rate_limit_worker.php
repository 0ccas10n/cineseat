<?php

declare(strict_types=1);

/**
 * Worker CLI cho test concurrency của RateLimitService.
 *
 * KHÔNG phải code production. Mỗi process giữ 1 connection MySQL riêng, tất cả
 * chờ tới barrier rồi cùng gọi RateLimitService::check() cho CÙNG một bucket.
 * Nhờ vậy test chứng minh upsert atomic thật sự (không phải gọi tuần tự rồi
 * kết luận race-safe).
 *
 * Cách chạy (trong container, KHÔNG truyền password qua argv):
 *   php tests/Support/rate_limit_worker.php \
 *       <dsn> <user> <scope_key> <quota> <barrier_file> <result_file>
 *
 * Password đọc từ env CINEMA_DB_PASSWORD. Output JSON vào $result_file.
 */

use App\Core\Database;
use App\Core\Request;
use App\Services\Auth\TooManyRequestsException;
use App\Services\RateLimitService;

require __DIR__ . '/../../vendor/autoload.php';

$dsn = $argv[1] ?? null;
$user = $argv[2] ?? null;
$scopeKey = $argv[3] ?? null;
$quotaRaw = $argv[4] ?? null;
$barrierFile = $argv[5] ?? null;
$resultFile = $argv[6] ?? null;

foreach ([$dsn, $user, $scopeKey, $quotaRaw, $barrierFile, $resultFile] as $a) {
    if ($a === null) {
        file_put_contents((string) $resultFile, json_encode(['allowed' => false, 'error' => 'missing argv']));
        exit(2);
    }
}

$quota = (int) $quotaRaw;
$password = (string) (getenv('CINEMA_DB_PASSWORD') ?: '');

try {
    $pdo = new PDO(
        $dsn,
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $service = new RateLimitService(new Database(null, $pdo), [
        'login' => [
            'window_seconds' => 900,
            'per_session' => 1_000_000_000,
            'per_ip' => $quota,
            'per_email_ip' => 1_000_000_000,
        ],
    ]);

    // Barrier: chờ coordinator ghi "go" (tối đa 30s).
    $deadline = microtime(true) + 30.0;
    while (true) {
        clearstatcache(true, $barrierFile);
        if (@file_get_contents($barrierFile) === 'go') {
            break;
        }
        if (microtime(true) > $deadline) {
            throw new RuntimeException('barrier timeout');
        }
        usleep(500);
    }

    $request = Request::forTest('POST', '/login', [], [], ['REMOTE_ADDR' => $scopeKey]);
    try {
        $service->check($request, 'login', null);
        $allowed = true;
    } catch (TooManyRequestsException) {
        $allowed = false;
    }

    file_put_contents($resultFile, json_encode(['allowed' => $allowed]));
    exit(0);
} catch (Throwable $e) {
    file_put_contents($resultFile, json_encode([
        'allowed' => false,
        'error' => $e->getMessage(),
    ]));
    exit(1);
}