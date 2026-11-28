<?php

declare(strict_types=1);

/**
 * Bên đối đầu của deadlock InnoDB thật — KHÔNG phải code production. Giữ khóa ghế của một đơn, ghi nhiều
 * hàng (để InnoDB chọn bên kia làm nạn nhân), chờ cờ rồi đòi khóa suất; cuối cùng luôn ROLLBACK.
 *
 *   php tests/Support/deadlock_worker.php <showtime_id> <booking_id> <room_id> <ready> <go> <result>
 */

use App\Tests\Support\TestDatabase as Database;
use App\Support\ExceptionSummary;
use App\Tests\Support\VerifyDatabaseIdentity;

require __DIR__ . '/../../vendor/autoload.php';

[, $showtimeId, $bookingId, $roomId, $readyFile, $goFile, $resultFile] = $argv + array_fill(0, 7, null);

if ($resultFile === null || getenv('CINEMA_VERIFY_STACK') !== '1' || getenv('CINEMA_DB_NAME') !== 'cinema_booking_test') {
    fwrite(STDERR, "thiếu tham số hoặc sai môi trường\n");
    exit(2);
}

try {
    $pdo = Database::fromConfig(require __DIR__ . '/../../config/cinema/database.php')->pdo();
    VerifyDatabaseIdentity::assert($pdo);
    $pdo->beginTransaction();
    // Trọng số undo lớn hơn hẳn transaction của service.
    $weight = $pdo->prepare('UPDATE seats SET updated_at = DATE_ADD(COALESCE(updated_at, UTC_TIMESTAMP(6)), INTERVAL 1 SECOND) WHERE room_id = ?');
    $weight->execute([(int) $roomId]);
    $seats = $pdo->prepare('SELECT seat_id FROM showtime_seats WHERE showtime_id = ? AND booking_id = ? FOR UPDATE');
    $seats->execute([(int) $showtimeId, (int) $bookingId]);
    file_put_contents((string) $readyFile, json_encode([
        'connection_id' => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
        'weight' => $weight->rowCount(),
        'locked' => count($seats->fetchAll()),
    ]));
    $deadline = microtime(true) + 60.0;
    while (!file_exists((string) $goFile)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Không nhận được cờ chạy.');
        }
        usleep(5000);
    }
    $lock = $pdo->prepare('SELECT id FROM showtimes WHERE id = ? FOR UPDATE');
    $lock->execute([(int) $showtimeId]);
    $pdo->rollBack();
    file_put_contents((string) $resultFile, json_encode(['status' => 'granted']));
    exit(0);
} catch (Throwable $e) {
    file_put_contents((string) $resultFile, json_encode(['status' => 'error', 'error' => ExceptionSummary::of($e)]));
    exit(1);
}
