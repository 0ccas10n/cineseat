<?php

declare(strict_types=1);

/**
 * Worker CLI cho race ShowtimeCanceller ↔ ShowtimePublisher (và ShowtimeUpdater từ M8a: vai `update`
 * nhận tham số `updateDraft()` dạng JSON ở argv[8], mốc thời gian là chuỗi UTC `Y-m-d H:i:s.u`).
 *
 * Mỗi process dùng một connection MySQL riêng, báo connection id cho
 * coordinator rồi chờ barrier. Coordinator giữ khóa record của phòng trước
 * khi mở barrier, nhờ đó có thể quan sát cả hai worker đang chờ đúng mutex
 * phòng trước khi nhả khóa.
 */

use App\Services\CancelShowtimeException;
use App\Services\PublishException;
use App\Services\ShowtimeCanceller;
use App\Services\ShowtimePublisher;
use App\Services\ShowtimeUpdater;
use App\Services\UpdateShowtimeException;
use App\Tests\Support\LaravelConnection;

require __DIR__ . '/../../vendor/autoload.php';

$dsn = $argv[1] ?? null;
$user = $argv[2] ?? null;
$showtimeId = (int) ($argv[3] ?? 0);
$role = $argv[4] ?? null;
$barrierFile = $argv[5] ?? null;
$readyFile = $argv[6] ?? null;
$resultFile = $argv[7] ?? null;
$updateArgs = isset($argv[8]) ? json_decode($argv[8], true) : null;

foreach ([$dsn, $user, $role, $barrierFile, $readyFile, $resultFile] as $argument) {
    if ($argument === null) {
        file_put_contents((string) $resultFile, json_encode(['outcome' => 'worker_arg_error']));
        exit(2);
    }
}

$password = (string) (getenv('CINEMA_DB_PASSWORD') ?: '');

try {
    $pdo = new PDO(
        $dsn,
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $connection = LaravelConnection::on($pdo, 'worker');

    file_put_contents((string) $readyFile, json_encode([
        'role' => $role,
        'connection_id' => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
    ]));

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

    try {
        if ($role === 'cancel') {
            $result = (new ShowtimeCanceller($connection))->cancel($showtimeId);
        } elseif ($role === 'publish') {
            $result = (new ShowtimePublisher($connection))->publish($showtimeId);
        } elseif ($role === 'update' && is_array($updateArgs)) {
            $utc = new DateTimeZone('UTC');
            $result = (new ShowtimeUpdater($connection))->updateDraft(
                $showtimeId,
                (string) $updateArgs['expectedUpdatedAt'],
                new DateTimeImmutable((string) $updateArgs['startsAt'], $utc),
                new DateTimeImmutable((string) $updateArgs['salesOpenAt'], $utc),
                new DateTimeImmutable((string) $updateArgs['salesCloseAt'], $utc),
                (string) $updateArgs['format'],
                (string) $updateArgs['language'],
                (int) $updateArgs['cleanupMinutes']
            );
        } else {
            throw new RuntimeException('unknown worker role');
        }

        file_put_contents((string) $resultFile, json_encode([
            'role' => $role,
            'outcome' => $result['outcome'],
        ]));
        exit(0);
    } catch (CancelShowtimeException|PublishException|UpdateShowtimeException $e) {
        file_put_contents((string) $resultFile, json_encode([
            'role' => $role,
            'outcome' => 'exception',
            'reason' => $e->reason(),
        ]));
        exit(3);
    }
} catch (Throwable $e) {
    file_put_contents((string) $resultFile, json_encode([
        'role' => $role,
        'outcome' => 'worker_error',
        'error' => $e->getMessage(),
    ]));
    exit(1);
}
