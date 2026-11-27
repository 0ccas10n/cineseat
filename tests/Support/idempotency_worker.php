<?php

declare(strict_types=1);

/**
 * Worker CLI cho race/crash test IdempotencyService (F1a S3) — KHÔNG phải code production.
 *
 * Mỗi process dùng một connection MySQL riêng, báo connection id rồi chờ barrier để coordinator
 * kiểm soát thời điểm tranh chấp. Không retry: PDOException ghi lại driver code rồi thoát.
 *
 * Cách chạy (trong container; password đọc từ env `CINEMA_DB_PASSWORD`, không qua argv):
 *   php tests/Support/idempotency_worker.php <dsn> <user> <role> <op:claim|crash-mid-business>
 *       <actor_scope> <route> <key> <request_hash_hex> <session_id|-> <showtime_id|-> <seat_ids_csv|->
 *       <barrier> <ready> <result>
 * - `claim`: ghi {outcome, id, leaseTokenHex, resourceType, resourceId, httpStatus}.
 * - `crash-mid-business`: claim → mở tx → khóa suất → tạo hold active → gán ghế → complete → ghi
 *   {outcome:'completed_uncommitted', id, leaseTokenHex, holdId} → chờ file `<barrier>.die` → exit(9)
 *   KHÔNG commit (connection đóng ⇒ InnoDB rollback).
 */

use App\Core\Database;
use App\Legacy\Models\SeatHold;
use App\Legacy\Models\Showtime;
use App\Legacy\Models\ShowtimeSeat;
use App\Services\IdempotencyService;
use App\Tests\Support\LaravelConnection;

require __DIR__ . '/../../vendor/autoload.php';

[, $dsn, $user, $role, $op, $actorScope, $route, $key, $hashHex, $sessionId, $showtimeId, $seatCsv, $barrierFile, $readyFile, $resultFile]
    = $argv + array_fill(0, 15, null);

if ($resultFile === null) {
    fwrite(STDERR, "thiếu tham số\n");
    exit(2);
}

$write = static function (array $payload) use ($resultFile, $role): void {
    // Message lỗi truy vấn có thể chứa binding nhị phân (token, hash): không để json_encode hỏng.
    file_put_contents((string) $resultFile, json_encode(['role' => $role] + $payload, JSON_INVALID_UTF8_SUBSTITUTE));
};

$waitFor = static function (string $file, ?string $content): void {
    $deadline = microtime(true) + 60.0;
    while (true) {
        clearstatcache(true, $file);
        $value = @file_get_contents($file);
        if ($value !== false && ($content === null || $value === $content)) {
            return;
        }
        if (microtime(true) > $deadline) {
            throw new RuntimeException("timeout chờ {$file}");
        }
        usleep(500);
    }
};

try {
    $pdo = new PDO(
        (string) $dsn,
        (string) $user,
        (string) (getenv('CINEMA_DB_PASSWORD') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $database = new Database(null, $pdo);
    $connection = LaravelConnection::on($pdo);
    $service = new IdempotencyService($connection);
    $requestHash = (string) hex2bin((string) $hashHex);

    file_put_contents((string) $readyFile, json_encode([
        'role' => $role,
        'connection_id' => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
    ]));
    $waitFor((string) $barrierFile, 'go');

    try {
        $claim = $service->claim((string) $actorScope, (string) $route, (string) $key, $requestHash);
    } catch (PDOException $e) {
        $write(['outcome' => 'exception', 'driverCode' => $e->errorInfo[1] ?? null, 'message' => $e->getMessage()]);
        exit(3);
    }
    $claimed = [
        'id' => $claim->id,
        'leaseTokenHex' => $claim->leaseToken === null ? null : bin2hex($claim->leaseToken),
    ];

    if ($op === 'claim') {
        $write(['outcome' => $claim->outcome] + $claimed + [
            'resourceType' => $claim->resourceType,
            'resourceId' => $claim->resourceId,
            'httpStatus' => $claim->httpStatus,
        ]);
        exit(0);
    }
    if ($op !== 'crash-mid-business' || $claim->outcome !== 'claimed') {
        throw new RuntimeException("op {$op} không chạy được với outcome {$claim->outcome}");
    }

    $seatIds = array_map('intval', explode(',', (string) $seatCsv));
    $pdo->beginTransaction();
    if ((new Showtime($database))->lockById((int) $showtimeId) === null) {
        throw new RuntimeException('không thấy suất');
    }
    $now = (string) $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
    $expires = (string) $pdo->query('SELECT UTC_TIMESTAMP(6) + INTERVAL 300 SECOND')->fetchColumn();
    $holdId = (new SeatHold($database))->insertActive([
        'publicCode' => bin2hex(random_bytes(24)),
        'sessionId' => (int) $sessionId,
        'showtimeId' => (int) $showtimeId,
        'expiresAt' => $expires,
        'hardExpiresAt' => $expires,
        'now' => $now,
    ]);
    $assigned = (new ShowtimeSeat($database))->assignHeld((int) $showtimeId, $seatIds, $holdId, $expires, $now);
    if ($assigned !== count($seatIds)) {
        throw new RuntimeException("chỉ gán {$assigned} ghế");
    }
    $service->complete($connection, (int) $claim->id, (string) $claim->leaseToken, 'seat_hold', $holdId, 201);

    $write(['outcome' => 'completed_uncommitted', 'holdId' => $holdId] + $claimed);
    $waitFor($barrierFile . '.die', null);
    exit(9);
} catch (Throwable $e) {
    $write(['outcome' => 'worker_error', 'error' => get_class($e) . ': ' . $e->getMessage()]);
    exit(1);
}
