<?php

declare(strict_types=1);

/**
 * Worker CLI cho race test BookingService — KHÔNG phải code production.
 * Khuôn theo tests/Support/hold_worker.php (race test hold, F1d Task 4).
 *
 * Mỗi process dùng một connection MySQL riêng, báo connection id rồi chờ barrier.
 * Coordinator giữ khóa hàng `showtimes` trước khi mở barrier, nên có thể quan sát
 * mọi worker đang chờ đúng mutex suất trước khi nhả khóa.
 *
 * Cách chạy (trong container; password đọc từ env `CINEMA_DB_PASSWORD`, không qua argv):
 *   php tests/Support/booking_worker.php <dsn> <user> <role> <op:create|cancel|expire|hold>
 *       <session_id> <user_id> <showtime_id> <code> <barrier> <ready> <result>
 * Với `hold`, <code> là seat_id cần giữ. Kết quả ghi JSON vào <result>.
 */

use App\Support\ExceptionSummary;
use App\Services\BookingException;
use App\Services\BookingService;
use App\Services\HoldService;
use App\Tests\Support\LaravelConnection;

require __DIR__ . '/../../vendor/autoload.php';

[, $dsn, $user, $role, $op, $sessionId, $userId, $showtimeId, $code, $barrierFile, $readyFile, $resultFile] = $argv + array_fill(0, 12, null);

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
    $connection = LaravelConnection::on($pdo);
    $service = new BookingService($connection);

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
        switch ($op) {
            case 'create':
                $view = $service->createFromHold((int) $sessionId, (int) $userId, (string) $code);
                $write(['outcome' => $view['outcome'], 'code' => $view['code'], 'status' => $view['status']]);
                exit(0);
            case 'cancel':
                $result = $service->cancelPending((int) $userId, (int) $sessionId, (string) $code);
                $write(['outcome' => $result['outcome'], 'code' => $result['code'], 'status' => $result['status']]);
                exit(0);
            case 'expire':
                $count = $service->expireDueBookings((int) $showtimeId);
                $write(['outcome' => 'expired', 'count' => $count]);
                exit(0);
            case 'hold':
                $view = (new HoldService($connection))->create((int) $sessionId, (int) $showtimeId, [(int) $code]);
                $write(['outcome' => $view['outcome'], 'code' => $view['publicCode']]);
                exit(0);
            default:
                throw new RuntimeException('op không hợp lệ');
        }
    } catch (BookingException $e) {
        $write(['outcome' => 'exception', 'reason' => $e->reason()]);
        exit(3);
    }
} catch (Throwable $e) {
    $write(['outcome' => 'worker_error', 'error' => ExceptionSummary::of($e)]);
    exit(1);
}
