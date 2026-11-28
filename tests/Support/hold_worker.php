<?php

declare(strict_types=1);

/**
 * Worker CLI cho race test HoldService — KHÔNG phải code production.
 *
 * Mỗi process dùng một connection MySQL riêng, báo connection id rồi chờ barrier.
 * Coordinator giữ khóa hàng `showtimes` trước khi mở barrier, nên có thể quan sát
 * mọi worker đang chờ đúng mutex suất trước khi nhả khóa.
 *
 * Cách chạy (trong container; password đọc từ env `CINEMA_DB_PASSWORD`, không qua argv):
 *   php tests/Support/hold_worker.php <dsn> <user> <role> <op:create|replace>
 *       <session_id> <showtime_id> <seat_ids_csv> <public_code|-> <barrier> <ready> <result>
 * Kết quả ghi JSON vào <result>.
 */

use App\Support\ExceptionSummary;
use App\Services\HoldException;
use App\Services\HoldService;
use App\Tests\Support\LaravelConnection;

require __DIR__ . '/../../vendor/autoload.php';

[, $dsn, $user, $role, $op, $sessionId, $showtimeId, $seatCsv, $publicCode, $barrierFile, $readyFile, $resultFile] = $argv + array_fill(0, 12, null);

if ($resultFile === null) {
    fwrite(STDERR, "thiếu tham số\n");
    exit(2);
}

$write = static function (array $payload) use ($resultFile, $role): void {
    file_put_contents($resultFile, json_encode(['role' => $role] + $payload));
};

try {
    $pdo = new PDO(
        (string) $dsn,
        (string) $user,
        (string) (getenv('CINEMA_DB_PASSWORD') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $service = new HoldService(LaravelConnection::on($pdo));
    $seatIds = array_map('intval', explode(',', (string) $seatCsv));

    file_put_contents((string) $readyFile, json_encode([
        'role' => $role,
        'connection_id' => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
    ]));

    $deadline = microtime(true) + 30.0;
    while (true) {
        clearstatcache(true, (string) $barrierFile);
        if (@file_get_contents((string) $barrierFile) === 'go') {
            break;
        }
        if (microtime(true) > $deadline) {
            throw new RuntimeException('barrier timeout');
        }
        usleep(500);
    }

    try {
        $view = match ($op) {
            'create' => $service->create((int) $sessionId, (int) $showtimeId, $seatIds),
            'replace' => $service->replace((int) $sessionId, (string) $publicCode, $seatIds),
            default => throw new RuntimeException('op không hợp lệ'),
        };
        $write(['outcome' => $view['outcome'], 'publicCode' => $view['publicCode'], 'seatIds' => $view['seatIds'], 'expiresAt' => $view['expiresAt']]);
        exit(0);
    } catch (HoldException $e) {
        $write(['outcome' => 'exception', 'reason' => $e->reason(), 'seatIds' => $e->context()['seat_ids'] ?? null]);
        exit(3);
    }
} catch (Throwable $e) {
    $write(['outcome' => 'worker_error', 'error' => ExceptionSummary::of($e)]);
    exit(1);
}
