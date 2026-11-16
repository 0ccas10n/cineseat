<?php

declare(strict_types=1);

/**
 * Worker CLI cho race test PaymentService::applyVerified / startAttempt chạy ĐỒNG THỜI —
 * KHÔNG phải code production. Khuôn tests/Support/payment_worker.php (M2a) — viết file MỚI,
 * KHÔNG sửa payment_worker.php/PaymentServiceStartAttemptTest.php (M2a đã đóng) — vì
 * applyVerified cần nhiều field hơn tiện truyền qua argv positional, nên tham số biến đổi đi
 * qua 1 file JSON ("job") do test ghi trước khi fork.
 *
 * Mỗi process dùng một connection MySQL riêng, báo connection id rồi chờ barrier — khuôn
 * tests/Support/booking_worker.php (B01/B04) + payment_worker.php (P07).
 *
 * Cách chạy (trong container; password đọc từ env CINEMA_DB_PASSWORD, không qua argv):
 *   php tests/Support/payment_apply_worker.php <dsn> <user> <role> <job_file> <barrier> <ready> <result>
 *
 * <job_file> là JSON với 1 trong 2 dạng:
 *   {"action":"start_attempt","provider":...,"sessionId":...,"userId":...,"bookingCode":...,"fakeSecret":...}
 *   {"action":"apply_verified","provider":...,"merchantAccountCode":...,"merchantRef":...,
 *    "amountVnd":...,"outcome":...,"eventKeyHex":...,"gatewayTransactionId":...,"providerPaidAt":...,
 *    "rawSafe":{...},"rawBody":...,"source":...,"fakeSecret":...}
 * Kết quả ghi JSON vào <result>.
 */

use App\Contracts\Payment\VerifiedNotification;
use App\Core\Database;
use App\Services\BookingException;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;

require __DIR__ . '/../../vendor/autoload.php';

[, $dsn, $user, $role, $jobFile, $barrierFile, $readyFile, $resultFile] = $argv + array_fill(0, 8, null);

if ($resultFile === null) {
    fwrite(STDERR, "thiếu tham số\n");
    exit(2);
}

$write = static function (array $payload) use ($resultFile, $role): void {
    file_put_contents($resultFile, json_encode(['role' => $role] + $payload));
};

try {
    $job = json_decode((string) file_get_contents((string) $jobFile), true, 512, JSON_THROW_ON_ERROR);

    $pdo = new PDO(
        (string) $dsn,
        (string) $user,
        (string) (getenv('CINEMA_DB_PASSWORD') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $database = new Database(null, $pdo);
    $registry = PaymentGatewayRegistry::fromConfig(
        ['enabled_providers' => ['fake'], 'fake' => ['secret' => (string) $job['fakeSecret']]],
        'test'
    );
    $tokenVault = TokenVault::fromKeySpec('k1:' . base64_encode(str_repeat('a', 32)));
    $service = new PaymentService($database, $registry, $tokenVault);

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
        if ($job['action'] === 'cancel_pending') {
            $view = (new BookingService($database))->cancelPending(
                $job['userId'] === null ? null : (int) $job['userId'],
                (int) $job['sessionId'],
                (string) $job['bookingCode']
            );
            $write(['outcome' => $view['status']]);
            exit(0);
        }
        if ($job['action'] === 'start_attempt') {
            $view = $service->startAttempt(
                (string) $job['bookingCode'],
                (string) $job['provider'],
                $job['userId'] === null ? null : (int) $job['userId'],
                (int) $job['sessionId']
            );
            $write(['outcome' => $view['outcome'], 'paymentCode' => $view['paymentCode']]);
            exit(0);
        }

        if (!in_array($job['action'], ['apply_verified', 'reprocess_deferred'], true)) {
            throw new RuntimeException('Job payment không được hỗ trợ.');
        }
        $notification = new VerifiedNotification(
            (string) $job['merchantRef'],
            $job['gatewayTransactionId'] ?? null,
            (int) $job['amountVnd'],
            (string) $job['outcome'],
            (string) hex2bin((string) $job['eventKeyHex']),
            $job['providerPaidAt'] ?? null,
            (array) $job['rawSafe']
        );
        $outcome = $service->applyVerified(
            (string) $job['provider'],
            $notification,
            (string) $job['rawBody'],
            (string) $job['source']
        );
        $write(['outcome' => $outcome->outcome, 'paymentTransactionId' => $outcome->paymentTransactionId]);
        exit(0);
    } catch (PaymentException $e) {
        $write(['outcome' => 'exception', 'reason' => $e->reason()]);
        exit(3);
    } catch (BookingException $e) {
        $write(['outcome' => 'exception', 'reason' => $e->reason()]);
        exit(3);
    }
} catch (Throwable $e) {
    $write(['outcome' => 'worker_error', 'error' => get_class($e) . ': ' . $e->getMessage()]);
    exit(1);
}
