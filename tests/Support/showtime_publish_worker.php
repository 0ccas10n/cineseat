<?php

declare(strict_types=1);

/**
 * Worker CLI cho test concurrency của ShowtimePublisher — KHÔNG phải code
 * production.
 *
 * Mỗi process giữ 1 connection MySQL RIÊNG, tự tạo publisher trên connection
 * đó, chờ barrier rồi cùng gọi `publish($showtimeId)`. Nhờ vậy test chứng minh
 * hành vi dưới contention thật, không phải gọi tuần tự rồi kết luận race-safe.
 *
 * Barrier có vị trí và điều kiện rõ ràng: process báo "đã sẵn sàng" bằng cách
 * ghi file `ready`, rồi chờ coordinator ghi `go` vào file barrier (timeout 30s).
 * KHÔNG dùng sleep để chứng minh thứ tự.
 *
 * Cách chạy (trong container, KHÔNG truyền password qua argv):
 *   php tests/Support/showtime_publish_worker.php \
 *       <dsn> <user> <showtime_id> <barrier_file> <ready_file> <result_file>
 *
 * Password đọc từ env `CINEMA_DB_PASSWORD`. Kết quả ghi JSON vào $result_file.
 */

use App\Services\PublishException;
use App\Services\ShowtimePublisher;
use App\Tests\Support\LaravelConnection;

require __DIR__ . '/../../vendor/autoload.php';

$dsn = $argv[1] ?? null;
$user = $argv[2] ?? null;
$showtimeId = (int) ($argv[3] ?? 0);
$barrierFile = $argv[4] ?? null;
$readyFile = $argv[5] ?? null;
$resultFile = $argv[6] ?? null;

foreach ([$dsn, $user, $barrierFile, $readyFile, $resultFile] as $a) {
    if ($a === null) {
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

    $publisher = new ShowtimePublisher(LaravelConnection::on($pdo, 'worker'));

    // Báo "sẵn sàng" SAU khi đã có connection + đã dựng publisher. Coordinator
    // chỉ ghi `go` khi mọi ready_file tồn tại ⇒ không worker nào có thể chạy
    // publish trước lúc cả hai cùng sẵn sàng.
    file_put_contents((string) $readyFile, 'ready');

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
        $result = $publisher->publish($showtimeId);
        file_put_contents((string) $resultFile, json_encode([
            'outcome' => $result['outcome'],
            'showtimeId' => $result['showtimeId'],
            'totalSeats' => $result['totalSeats'],
        ]));
        exit(0);
    } catch (PublishException $e) {
        file_put_contents((string) $resultFile, json_encode([
            'outcome' => 'exception',
            'reason' => $e->reason(),
        ]));
        exit(3);
    }
} catch (Throwable $e) {
    file_put_contents((string) $resultFile, json_encode([
        'outcome' => 'worker_error',
        'error' => $e->getMessage(),
    ]));
    exit(1);
}