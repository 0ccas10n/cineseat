<?php

declare(strict_types=1);

/**
 * Worker CLI cho test concurrency của ShowtimeCreator — KHÔNG phải code
 * production.
 *
 * Mỗi process giữ 1 connection MySQL RIÊNG, tự tạo creator trên connection
 * đó, chờ barrier rồi cùng gọi `createDraft()` với CÙNG một cặp phòng/lịch. Nhờ
 * vậy test chứng minh hành vi dưới contention thật: chỉ một process được tạo
 * draft, process còn lại phải nhận `ROOM_BUSY`.
 *
 * Barrier có vị trí và điều kiện rõ ràng: process báo "đã sẵn sàng" bằng cách
 * ghi file `ready`, rồi chờ coordinator ghi `go` vào file barrier (timeout 30s).
 * KHÔNG dùng sleep để chứng minh thứ tự.
 *
 * Mốc thời gian truyền vào dạng chuỗi `Y-m-d H:i:s.u` UTC, KHÔNG suy ra từ
 * timezone mặc định của PHP: hai process phải nhắm cùng một khoảng chiếm phòng
 * bất kể `date.timezone` của host.
 *
 * Cách chạy (trong container, KHÔNG truyền password qua argv):
 *   php tests/Support/showtime_create_worker.php \
 *       <dsn> <user> <movie_id> <room_id> <starts_at> <sales_open_at> \
 *       <sales_close_at> <format> <language> <cleanup_minutes> \
 *       <barrier_file> <ready_file> <result_file>
 *
 * Password đọc từ env `CINEMA_DB_PASSWORD`. Kết quả ghi JSON vào $result_file.
 */

use App\Services\CreateShowtimeException;
use App\Services\ShowtimeCreator;
use App\Tests\Support\LaravelConnection;

require __DIR__ . '/../../vendor/autoload.php';

$dsn = $argv[1] ?? null;
$user = $argv[2] ?? null;
$movieId = (int) ($argv[3] ?? 0);
$roomId = (int) ($argv[4] ?? 0);
$startsAt = $argv[5] ?? null;
$salesOpenAt = $argv[6] ?? null;
$salesCloseAt = $argv[7] ?? null;
$format = $argv[8] ?? null;
$language = $argv[9] ?? null;
$cleanupMinutes = (int) ($argv[10] ?? 0);
$barrierFile = $argv[11] ?? null;
$readyFile = $argv[12] ?? null;
$resultFile = $argv[13] ?? null;

foreach ([$dsn, $user, $startsAt, $salesOpenAt, $salesCloseAt, $format, $language, $barrierFile, $readyFile, $resultFile] as $a) {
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

    $creator = new ShowtimeCreator(LaravelConnection::on($pdo, 'worker'));

    // Báo "sẵn sàng" SAU khi đã có connection + đã dựng creator. Coordinator
    // chỉ ghi `go` khi mọi ready_file tồn tại ⇒ không worker nào có thể tạo draft
    // trước lúc cả hai cùng sẵn sàng.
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

    $utc = new DateTimeZone('UTC');

    try {
        $showtimeId = $creator->createDraft(
            $movieId,
            $roomId,
            new DateTimeImmutable($startsAt, $utc),
            new DateTimeImmutable($salesOpenAt, $utc),
            new DateTimeImmutable($salesCloseAt, $utc),
            $format,
            $language,
            $cleanupMinutes
        );

        file_put_contents((string) $resultFile, json_encode([
            'outcome' => 'created',
            'showtimeId' => $showtimeId,
        ]));
        exit(0);
    } catch (CreateShowtimeException $e) {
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