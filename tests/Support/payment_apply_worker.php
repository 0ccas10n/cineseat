<?php

declare(strict_types=1);

/**
 * Worker CLI cho race test PaymentService::applyVerified / startAttempt chạy ĐỒNG THỜI —
 * KHÔNG phải code production. Dùng job JSON cho applyVerified/expiry và gateway barrier
 * của phase create-result; giữ payment_worker.php (M2a) nguyên trạng.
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
use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\GatewayAckResponse;
use App\Contracts\PaymentGateway;
use App\Core\Database;
use App\Services\BookingException;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PaymentReconciler;
use App\Services\Payment\FakeGateway;
use App\Tests\Support\LaravelConnection;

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

    $waitAtBarrier = static function () use ($pdo, $role, $readyFile, $barrierFile): void {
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
    };
    if (in_array($job['action'], ['start_attempt_delayed_create', 'reconcile_once', 'reconcile_delayed_query'], true)) {
        // Barrier đặt ở gateway: tx tạo attempt đã commit trước khi coordinator giữ mutex.
        $gateway = new class ($waitAtBarrier, new FakeGateway((string) $job['fakeSecret']), $job) implements PaymentGateway {
            public int $queryCalls = 0;

            public function __construct(private readonly Closure $barrier, private readonly FakeGateway $fake, private readonly array $job)
            {
            }

            public function provider(): string
            {
                return $this->fake->provider();
            }

            public function merchantAccountCode(): string
            {
                return $this->fake->merchantAccountCode();
            }

            public function protocolVersion(): string
            {
                return $this->fake->protocolVersion();
            }

            public function createPayment(PaymentRequest $request): CreateResult
            {
                if ($this->job['action'] === 'start_attempt_delayed_create') {
                    ($this->barrier)();
                }
                return $this->fake->createPayment($request);
            }

            public function verifyNotification(array $query, array $body, string $rawBody): VerifiedNotification
            {
                return $this->fake->verifyNotification($query, $body, $rawBody);
            }

            public function query(PaymentQuery $query): QueryResult
            {
                $this->queryCalls++;
                if ($this->job['action'] === 'reconcile_delayed_query') {
                    ($this->barrier)();
                }
                return new QueryResult($this->job['queryStatus'] ?? 'not_found', $this->job['queryAmount'] ?? null, []);
            }

            public function acknowledge(NotificationOutcome $outcome): GatewayAckResponse
            {
                return $this->fake->acknowledge($outcome);
            }
        };
        $registry = PaymentGatewayRegistry::fromConfig(
            ['enabled_providers' => ['fake'], 'fake' => ['secret' => (string) $job['fakeSecret']]],
            'test',
            ['fake' => $gateway]
        );
        $service = new PaymentService($database, $registry, $tokenVault);
        if ($job['action'] === 'reconcile_once') {
            $waitAtBarrier();
        }
    } else {
        $waitAtBarrier();
    }

    try {
        if (in_array($job['action'], ['reconcile_once', 'reconcile_delayed_query'], true)) {
            $started = hrtime(true);
            $run = (new PaymentReconciler($database, $registry, $service))->run($job['limit'] ?? 20, $job['budget'] ?? 20);
            $write(['outcome' => 'reconciled', 'run' => $run, 'queryCount' => $gateway->queryCalls,
                'elapsedMs' => (hrtime(true) - $started) / 1_000_000]);
            exit(0);
        }
        if ($job['action'] === 'apply_query') {
            $result = $service->applyVerified('fake', new QueryResult($job['queryStatus'], $job['queryAmount'], []), '', 'query',
                (int) $job['attemptId'], $job['owner']);
            $write(['outcome' => $result->outcome]);
            exit(0);
        }
        if ($job['action'] === 'expire_bookings') {
            $expired = (new BookingService(LaravelConnection::on($database->pdo())))->expireDueBookings((int) $job['showtimeId']);
            $write(['outcome' => 'expired', 'expiredBookings' => $expired]);
            exit(0);
        }
        if ($job['action'] === 'cancel_pending') {
            $view = (new BookingService(LaravelConnection::on($database->pdo())))->cancelPending(
                $job['userId'] === null ? null : (int) $job['userId'],
                (int) $job['sessionId'],
                (string) $job['bookingCode']
            );
            $write(['outcome' => $view['status']]);
            exit(0);
        }
        if (in_array($job['action'], ['start_attempt', 'start_attempt_delayed_create'], true)) {
            $view = $service->startAttempt(
                (string) $job['bookingCode'],
                (string) $job['provider'],
                $job['userId'] === null ? null : (int) $job['userId'],
                (int) $job['sessionId']
            );
            $write(['outcome' => $view['outcome'], 'paymentCode' => $view['paymentCode'], 'redirectUrl' => $view['redirectUrl']]);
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
        $write([
            'outcome' => $outcome->outcome,
            'paymentTransactionId' => $outcome->paymentTransactionId,
            'reviewId' => $outcome->reviewId,
            'refundId' => $outcome->refundId,
        ]);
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
