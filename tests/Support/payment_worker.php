<?php

declare(strict_types=1);

/**
 * Worker CLI cho race test PaymentService::startAttempt — KHÔNG phải code production.
 * Khuôn theo tests/Support/booking_worker.php (race test booking, Task 5 B01/B04).
 *
 * Mỗi process dùng một connection MySQL riêng, báo connection id rồi chờ barrier.
 * Coordinator giữ khóa hàng `showtimes` trước khi mở barrier, nên có thể quan sát
 * mọi worker đang chờ đúng mutex suất trước khi nhả khóa.
 *
 * Cách chạy (trong container; password đọc từ env CINEMA_DB_PASSWORD, không qua argv):
 *   php tests/Support/payment_worker.php <dsn> <user> <role> <provider> <session_id> <user_id>
 *       <showtime_id> <booking_code> <fake_secret> <barrier> <ready> <result>
 * Kết quả ghi JSON vào <result>.
 */

use App\Tests\Support\LaravelConnection;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;

require __DIR__ . '/../../vendor/autoload.php';

[, $dsn, $user, $role, $provider, $sessionId, $userId, $showtimeId, $bookingCode, $fakeSecret, $barrierFile, $readyFile, $resultFile]
    = $argv + array_fill(0, 13, null);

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
    $registry = PaymentGatewayRegistry::fromConfig(
        ['enabled_providers' => ['fake'], 'fake' => ['secret' => (string) $fakeSecret]],
        'test'
    );
    $tokenVault = TokenVault::fromKeySpec('k1:' . base64_encode(str_repeat('a', 32)));
    $service = new PaymentService($connection, $registry, $tokenVault);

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
        $view = $service->startAttempt((string) $bookingCode, (string) $provider, (int) $userId, (int) $sessionId);
        $write(['outcome' => $view['outcome'], 'paymentCode' => $view['paymentCode']]);
        exit(0);
    } catch (PaymentException $e) {
        $write(['outcome' => 'exception', 'reason' => $e->reason()]);
        exit(3);
    }
} catch (Throwable $e) {
    $write(['outcome' => 'worker_error', 'error' => get_class($e) . ': ' . $e->getMessage()]);
    exit(1);
}
