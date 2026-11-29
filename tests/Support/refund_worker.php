<?php

declare(strict_types=1);

/**
 * Worker CLI cho race test duyệt hoàn tiền (R02) — KHÔNG phải code production. Mỗi process một connection:
 * báo connection id, chờ barrier, gọi `RefundLedger::approve()`.
 *
 *   php tests/Support/refund_worker.php <dsn> <user> <refund_id> <actor_id> <barrier> <ready> <result>
 * Password đọc từ env CINEMA_DB_PASSWORD, không qua argv.
 */

use App\Services\Audit\AuditActor;
use App\Services\Payment\RefundException;
use App\Services\Payment\RefundLedger;
use App\Tests\Support\LaravelConnection;

require __DIR__ . '/../../vendor/autoload.php';

[, $dsn, $user, $refundId, $actorId, $barrier, $ready, $result] = $argv + array_fill(0, 8, null);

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
    $ledger = new RefundLedger(LaravelConnection::on($pdo));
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
        $ledger->approve((int) $refundId, 1, new AuditActor('staff', (int) $actorId, null, null));
        file_put_contents((string) $result, json_encode(['outcome' => 'approved']));
    } catch (RefundException $e) {
        file_put_contents((string) $result, json_encode(['outcome' => $e->reason()]));
    }
    exit(0);
} catch (Throwable $e) {
    file_put_contents((string) $result, json_encode(['outcome' => 'worker_error', 'error' => get_class($e)]));
    exit(1);
}
