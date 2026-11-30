<?php

declare(strict_types=1);

/**
 * Worker CLI cho race test tạo giá vé chồng nhau (M7 D14) — KHÔNG phải code production. Mỗi process một
 * connection: báo connection id, chờ barrier, gọi `AdminPriceRuleService::create()`.
 *
 *   php tests/Support/price_rule_worker.php <dsn> <user> <cinema_id> <seat_type_id> <barrier> <ready> <result>
 * Password đọc từ env CINEMA_DB_PASSWORD, không qua argv.
 */

use App\Services\Admin\AdminCatalogException;
use App\Services\Admin\AdminPriceRuleService;
use App\Tests\Support\LaravelConnection;

require __DIR__ . '/../../vendor/autoload.php';

[, $dsn, $user, $cinemaId, $seatTypeId, $barrier, $ready, $result] = $argv + array_fill(0, 8, null);

if ($result === null) {
    fwrite(STDERR, "thiếu tham số\n");
    exit(2);
}

try {
    $pdo = new PDO(
        (string) $dsn,
        (string) $user,
        (string) (getenv('CINEMA_DB_PASSWORD') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $service = new AdminPriceRuleService(LaravelConnection::on($pdo));
    file_put_contents((string) $ready, json_encode([
        'connection_id' => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
    ]));
    $deadline = microtime(true) + 30.0;
    while (@file_get_contents((string) $barrier) !== 'go') {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('barrier timeout');
        }
        usleep(500);
        clearstatcache(true, (string) $barrier);
    }
    try {
        $service->create([
            'cinema_id' => (int) $cinemaId, 'seat_type_id' => (int) $seatTypeId, 'format' => '2D',
            'price_vnd' => 90000, 'priority' => 0, 'weekday_mask' => null, 'valid_from' => null,
            'valid_until' => null, 'local_start_time' => null, 'local_end_time' => null,
        ]);
        file_put_contents((string) $result, json_encode(['outcome' => 'created']));
    } catch (AdminCatalogException $e) {
        file_put_contents((string) $result, json_encode(['outcome' => $e->reason()]));
    }
    exit(0);
} catch (Throwable $e) {
    file_put_contents((string) $result, json_encode(['outcome' => 'worker_error', 'error' => get_class($e)]));
    exit(1);
}
