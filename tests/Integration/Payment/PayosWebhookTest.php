<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PayosGateway;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\DispatchesHttp;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\TestDatabase as Database;
use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Webhook payOS (M4) qua route thật và DB verify: chữ ký ký lại trong test, ACK chỉ sau commit.
 *
 * @group integration
 */
final class PayosWebhookTest extends TestCase
{
    use BookingFixtureTrait;
    use DispatchesHttp {
        bootLegacyApp as private bootBaseLegacyApp;
    }

    private const PATH = '/api/payments/payos/webhook';
    private const CHECKSUM_KEY = 'webhook-payos-checksum';
    /** Thông tin người chuyển: không được vào DB hay log. */
    private const PAYER = ['PAYER-NAME-SENTINEL', '9704000011112222', 'PAYER-MEMO-SENTINEL'];

    private Database $database;
    private array $config;
    /** @var list<string> ref không khớp attempt nào: audit mồ côi phải dọn tay. */
    private array $orphanRefs = [];

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
        $this->database = new Database(null, $this->pdo);
        $this->config = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $this->config['app_env'] = 'test';
        $this->config['app_keys'] = 'k1:' . base64_encode(random_bytes(32));
        $this->config['payment'] = [
            'enabled_providers' => ['fake', 'payos'],
            'fake' => ['secret' => 'webhook-fake-secret'],
            'payos' => [
                'client_id' => 'webhook-client', 'api_key' => 'webhook-api-key', 'checksum_key' => self::CHECKSUM_KEY,
                'return_base_url' => 'http://localhost:8080', 'max_amount_vnd' => '100000000',
            ],
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->orphanRefs as $ref) {
            $this->pdo->prepare('DELETE FROM payment_notifications WHERE merchant_ref = ? AND transaction_id IS NULL')
                ->execute([$ref]);
        }
        $this->tearDownHoldFixture('PayosWebhookTest');
    }

    public function testWebhookConfirmsBookingOnce(): void
    {
        [, $booking, $row] = $this->attempt();
        $sessions = $this->countRows('sessions');

        $response = $this->dispatch($this->webhook($this->signed($row)));

        $this->assertAck($response, 200, true);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame($sessions, $this->countRows('sessions'));
        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
        $attempt = $this->attemptById((int) $row['id']);
        $this->assertSame(
            ['succeeded', (int) $row['amount_vnd'], 'FT' . $row['merchant_ref'], '2026-11-29 14:05:06.000000', 'settled'],
            [
                $attempt['status'], (int) $attempt['captured_amount_vnd'], $attempt['gateway_transaction_id'],
                $attempt['provider_paid_at'], $attempt['reconciliation_state'],
            ]
        );
        $this->assertSame(1, $this->countRows('tickets'));
        $this->assertSame(1, $this->countRows('jobs'));
        $notification = $this->notifications((int) $row['id'])[0];
        $this->assertSame(['payos', 'ipn', 'confirmed'], [$notification['provider'], $notification['source'], $notification['result_code']]);
        foreach (self::PAYER as $private) {
            $this->assertStringNotContainsString($private, (string) $notification['safe_payload']);
        }
    }

    public function testReplayIsAcknowledged(): void
    {
        [, , $row] = $this->attempt();
        $request = $this->webhook($this->signed($row));
        $this->assertAck($this->dispatch($request), 200, true);
        $after = $this->databaseState();

        $this->assertAck($this->dispatch($request), 200, true);

        $this->assertSame($after, $this->databaseState());
    }

    public function testUnknownOrderCodeReturns200WithoutStateChange(): void
    {
        [, $booking, $row] = $this->attempt();
        // payOS gửi dữ liệu mẫu (`orderCode` 123) khi đăng ký URL webhook.
        $sample = $this->webhook($this->signed(['merchant_ref' => '123'] + $row));
        $this->orphanRefs = ['123'];

        $this->assertAck($this->dispatch($sample), 200, true);
        $this->assertAck($this->dispatch($sample), 200, true);

        $this->assertSame('pending', $this->attemptById((int) $row['id'])['status']);
        $this->assertSame('pending_payment', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame(0, $this->countRows('tickets'));
    }

    public function testRefOfAnotherProviderIsNotApplied(): void
    {
        [$session, $booking] = $this->fixture();
        $fake = $this->startRow($session, $booking, 'fake');
        $ref = (string) random_int(1_000_000_000_000, 9_000_000_000_000);
        $this->pdo->prepare('UPDATE payment_transactions SET merchant_ref = ? WHERE id = ?')->execute([$ref, $fake['id']]);
        $this->orphanRefs = [$ref];

        $this->assertAck($this->dispatch($this->webhook($this->signed(['merchant_ref' => $ref] + $fake))), 200, true);

        $this->assertSame('pending', $this->attemptById((int) $fake['id'])['status']);
        $this->assertSame('pending_payment', $this->bookingByCode($booking['code'])['status']);
    }

    public function testUnpaidWebhookChangesNothing(): void
    {
        [, $booking, $row] = $this->attempt();
        $before = $this->attemptById((int) $row['id']);

        $this->assertAck($this->dispatch($this->webhook($this->signed($row, ['code' => '01']))), 200, true);
        // Báo sai số tiền mà không phải đã thu cũng không đổi gì.
        $this->assertAck(
            $this->dispatch($this->webhook($this->signed($row, ['code' => '02', 'amount' => 1]))),
            200,
            true
        );

        $this->assertSame($before, $this->attemptById((int) $row['id']));
        $this->assertSame('pending_payment', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame([], $this->reviews((int) $row['id']));
        $this->assertSame(
            ['ignored', 'ignored'],
            array_column($this->notifications((int) $row['id']), 'result_code')
        );
        // Webhook đã thu tới sau vẫn xác nhận bình thường.
        $this->assertAck($this->dispatch($this->webhook($this->signed($row))), 200, true);
        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
    }

    public function testUnpaidWebhookLeavesAttemptWithOpenReviewInReconciliation(): void
    {
        [, , $row] = $this->attempt();
        // Review mở mà lượt còn đang đối soát (query đang chạy lúc tiền về): "chưa thanh toán" không được chốt hộ.
        $this->pdo->prepare(
            "INSERT INTO payment_reviews (transaction_id, reason, status, notes, created_at, updated_at)
             VALUES (?, 'unknown_outcome', 'open', 'test', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute([$row['id']]);
        $before = $this->attemptById((int) $row['id']);

        $this->assertAck($this->dispatch($this->webhook($this->signed($row, ['code' => '01']))), 200, true);

        $this->assertSame($before, $this->attemptById((int) $row['id']));
    }

    public function testInvalidSignatureReturns400(): void
    {
        [, , $row] = $this->attempt();
        $good = $this->signed($row);
        $before = $this->databaseState();
        $tampered = $good;
        $tampered['data']['amount'] = 1;
        $cases = [
            'sai chữ ký' => ['signature' => str_repeat('0', 64)] + $good,
            'sửa tiền sau khi ký' => $tampered,
            'thiếu data' => ['code' => '00'],
            'data không phải object' => ['data' => 'x', 'signature' => 'y'],
            'dấu bằng trong chuỗi' => $this->signed($row, ['description' => 'a=b']),
            'tiền âm' => $this->signed($row, ['amount' => -1]),
        ];
        foreach ($cases as $name => $body) {
            $this->assertAck($this->dispatch($this->webhook($body)), 400, false, $name);
        }
        $this->assertAck($this->dispatch($this->raw('{không phải json')), 400, false);
        $this->assertSame($before, $this->databaseState());
    }

    /** M8a D7: thông báo bị từ chối đếm theo IP và cổng; thông báo đúng chữ ký vẫn được xử lý. */
    public function testRejectedWebhookIsLimitedPerIpButSignedWebhookStillConfirms(): void
    {
        [, $booking, $row] = $this->attempt();
        $good = $this->signed($row);
        $config = ['cinema.app.rate_limit.ipn_rejected.per_ip' => 2];
        $from = function (string $body, string $ip) use ($config): Response {
            $request = new Request('POST', self::PATH, serverParams: ['REMOTE_ADDR' => $ip],
                attributes: ['__rawBody' => $body, '__contentType' => 'application/json']);

            return $this->dispatch($request, config: $config);
        };
        $forged = json_encode(['signature' => str_repeat('0', 64)] + $good, JSON_THROW_ON_ERROR);

        $this->assertAck($from($forged, '192.0.2.71'), 400, false);
        $this->assertAck($from('{không phải json', '192.0.2.71'), 400, false);
        $blocked = $from($forged, '192.0.2.71');
        $this->assertSame(429, $blocked->getStatus(), $blocked->getBody());
        foreach (self::PAYER as $private) {
            $this->assertStringNotContainsString($private, $blocked->getBody());
        }
        $this->assertAck($from($forged, '192.0.2.72'), 400, false, 'IP khác có bucket riêng.');

        $this->assertAck($from(json_encode($good, JSON_THROW_ON_ERROR), '192.0.2.71'), 200, true);
        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
    }

    public function testOversizedBodyRejected(): void
    {
        [, , $row] = $this->attempt();
        $before = $this->databaseState();

        $this->assertAck(
            $this->dispatch($this->webhook($this->signed($row) + ['filler' => str_repeat('x', 16384)])),
            400,
            false
        );

        $this->assertSame($before, $this->databaseState());
    }

    public function testDisabledProviderIsNotFound(): void
    {
        [, , $row] = $this->attempt();
        $request = $this->webhook($this->signed($row));
        $before = $this->databaseState();
        $this->config['payment']['enabled_providers'] = ['fake'];

        $this->assertSame(404, $this->dispatch($request)->getStatus());

        $this->assertSame($before, $this->databaseState());
    }

    public function testSystemErrorReturns500WithoutLoggingPayload(): void
    {
        [, , $row] = $this->attempt();
        $body = $this->signed($row);
        $fault = new FaultInjectingPdo(
            sprintf(
                'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
                getenv('CINEMA_DB_HOST') ?: 'db',
                getenv('CINEMA_DB_PORT') ?: '3306'
            ),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $fault->failExecute('/from `showtimes`.*for update/s', 2, 1205);
        $log = (string) tempnam(sys_get_temp_dir(), 'payos-webhook-');
        $previous = ini_set('error_log', $log);
        try {
            $this->assertAck($this->dispatch($this->webhook($body), $fault), 500, false);
            $written = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertStringContainsString('[payments] payos webhook failure', $written);
        foreach ([$body['signature'], self::CHECKSUM_KEY, $row['merchant_ref'], ...self::PAYER] as $private) {
            $this->assertStringNotContainsString($private, $written);
        }
        $this->assertSame('pending', $this->attemptById((int) $row['id'])['status']);
    }

    public function testUnderpaidCancelsAndRequestsRefund(): void
    {
        [, $booking, $row] = $this->attempt();

        $this->assertAck(
            $this->dispatch($this->webhook($this->signed($row, ['amount' => (int) $row['amount_vnd'] - 1000]))),
            200,
            true
        );

        $this->assertSame('cancelled', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame([['amount_mismatch', 'amount_mismatch']], $this->reviews((int) $row['id']));
        $this->assertSame(['payos'], $this->refundProviders((int) $row['id']));
        $this->assertSame(0, $this->countRows('tickets'));
    }

    public function testLateCaptureAfterExpiryRequestsRefund(): void
    {
        [, $booking, $row] = $this->attempt();
        $this->pdo->prepare('UPDATE bookings SET expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE public_code = ?')
            ->execute([$booking['code']]);

        $this->assertAck($this->dispatch($this->webhook($this->signed($row))), 200, true);

        $this->assertSame('expired', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame([['late_capture', 'late_capture']], $this->reviews((int) $row['id']));
        $this->assertSame(['payos'], $this->refundProviders((int) $row['id']));
        $this->assertSame(0, $this->countRows('tickets'));
    }

    public function testCaptureOnFailedAttemptAfterNewPaymentIsDuplicate(): void
    {
        [$session, $booking, $first] = $this->attempt();
        $this->pdo->prepare("UPDATE payment_transactions SET status = 'failed' WHERE id = ?")->execute([$first['id']]);
        $second = $this->startRow($session, $booking);
        $this->assertAck($this->dispatch($this->webhook($this->signed($second))), 200, true);

        $this->assertAck($this->dispatch($this->webhook($this->signed($first))), 200, true);

        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame([['duplicate_capture', 'duplicate_capture']], $this->reviews((int) $first['id']));
        $this->assertSame(['payos'], $this->refundProviders((int) $first['id']));
        $this->assertSame(1, $this->countRows('tickets'));
    }

    /** @return array<string,mixed> */
    private function attemptById(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    private function notifications(int $attemptId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_notifications WHERE transaction_id = ? ORDER BY id');
        $statement->execute([$attemptId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array{0:string,1:string}> */
    private function reviews(int $attemptId): array
    {
        $statement = $this->pdo->prepare('SELECT reason, notes FROM payment_reviews WHERE transaction_id = ? ORDER BY id');
        $statement->execute([$attemptId]);

        return $statement->fetchAll(PDO::FETCH_NUM);
    }

    /** @return list<string> */
    private function refundProviders(int $attemptId): array
    {
        $statement = $this->pdo->prepare('SELECT provider FROM refunds WHERE transaction_id = ? ORDER BY id');
        $statement->execute([$attemptId]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    private function countRows(string $table): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>,2:array<string,mixed>} phiên, đơn, attempt payos */
    private function attempt(): array
    {
        [$session, $booking] = $this->fixture();

        return [$session, $booking, $this->startRow($session, $booking)];
    }

    private function fixture(): array
    {
        $fx = $this->makeFixture();
        $login = $this->guestCookie($this->pdo);
        $this->trackSessionId($login['visitorId']);
        $session = ['id' => $login['visitorId'], 'secret' => $login['cookie'], 'csrf' => $login['token']];
        $hold = $this->holdFor($session['id'], $fx['showtimeId'], [$fx['seats'][0]]);
        $booking = (new BookingService(LaravelConnection::on($this->database->pdo())))
            ->createFromHold($session['id'], null, $hold, ['name' => 'Khách webhook', 'email' => 'webhook@example.com']);

        return [$session, $booking];
    }

    private function startRow(array $session, array $booking, string $provider = 'payos'): array
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(function (ClientRequest $request) use ($http) {
            $data = [
                'amount' => $request['amount'], 'checkoutUrl' => PayosGateway::CHECKOUT_PREFIX . 'abc123',
                'expiredAt' => $request['expiredAt'], 'orderCode' => $request['orderCode'],
            ];

            return $http->response(['code' => '00', 'data' => $data, 'signature' => $this->sign($data)]);
        });
        $service = new PaymentService(
            LaravelConnection::on($this->pdo),
            PaymentGatewayRegistry::fromConfig($this->config['payment'], 'test', [], $http),
            TokenVault::fromKeySpec($this->config['app_keys'])
        );
        $view = $service->startAttempt($booking['code'], $provider, null, $session['id']);
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code = ?');
        $statement->execute([$view['paymentCode']]);

        return $statement->fetch();
    }

    /**
     * Body webhook như payOS gửi, ký bằng công thức viết lại trong test. `$override` đổi `data` trước khi ký.
     *
     * @param array<string,mixed> $row cần `merchant_ref`, `amount_vnd`
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function signed(array $row, array $override = []): array
    {
        $data = $override + [
            'orderCode' => (int) $row['merchant_ref'],
            'amount' => (int) $row['amount_vnd'],
            'description' => self::PAYER[2],
            'accountNumber' => '12345678',
            'reference' => 'FT' . $row['merchant_ref'],
            'transactionDateTime' => '2026-11-29 21:05:06',
            'currency' => 'VND',
            'paymentLinkId' => 'abc123',
            'code' => '00',
            'desc' => 'success',
            'counterAccountBankId' => null,
            'counterAccountBankName' => '',
            'counterAccountName' => self::PAYER[0],
            'counterAccountNumber' => self::PAYER[1],
            'virtualAccountName' => '',
            'virtualAccountNumber' => '',
        ];

        return ['code' => '00', 'desc' => 'success', 'success' => true, 'data' => $data, 'signature' => $this->sign($data)];
    }

    /** @param array<string,mixed> $data */
    private function sign(array $data): string
    {
        ksort($data);
        $pairs = [];
        foreach ($data as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }

        return hash_hmac('sha256', implode('&', $pairs), self::CHECKSUM_KEY);
    }

    /** @param array<string,mixed> $body */
    private function webhook(array $body): Request
    {
        return $this->raw(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function raw(string $body): Request
    {
        return new Request('POST', self::PATH, attributes: ['__rawBody' => $body, '__contentType' => 'application/json']);
    }

    /** @param array<string,mixed> $config ghi đè cấu hình Laravel sau khi app boot */
    private function dispatch(Request $request, ?PDO $pdo = null, array $config = []): Response
    {
        $payos = $this->config['payment']['payos'];
        $configure = static function (Application $app) use ($config): void {
            foreach ($config as $key => $value) {
                $app['config']->set($key, $value);
            }
        };

        return $this->withLegacyEnv([
            'CINEMA_APP_ENV' => (string) $this->config['app_env'],
            'CINEMA_APP_KEYS' => (string) $this->config['app_keys'],
            'CINEMA_PAYMENT_PROVIDERS' => implode(',', $this->config['payment']['enabled_providers']),
            'CINEMA_PAYMENT_FAKE_SECRET' => $this->config['payment']['fake']['secret'],
            'CINEMA_PAYOS_CLIENT_ID' => $payos['client_id'],
            'CINEMA_PAYOS_API_KEY' => $payos['api_key'],
            'CINEMA_PAYOS_CHECKSUM_KEY' => $payos['checksum_key'],
            'CINEMA_PAYOS_MAX_AMOUNT_VND' => $payos['max_amount_vnd'],
        ], fn (): Response => $this->dispatchLegacy($request, $pdo ?? $this->pdo, $configure));
    }

    private function bootLegacyApp(?PDO $pdo): Application
    {
        $app = $this->bootBaseLegacyApp($pdo);
        if ($pdo !== null) {
            // Service bỏ connection sau deadlock hay lỗi commit: lần dùng sau vẫn là PDO tiêm lỗi.
            $app['db']->connection('mysql')->setReconnector(static function ($connection) use ($pdo): void {
                $connection->setPdo($pdo)->setReadPdo($pdo);
            });
        }

        return $app;
    }

    private function assertAck(Response $response, int $status, bool $success, string $message = ''): void
    {
        $this->assertSame($status, $response->getStatus(), $message . ' ' . $response->getBody());
        $this->assertSame('application/json', $response->getHeaders()['Content-Type'] ?? null, $message);
        $this->assertSame(['success' => $success], json_decode($response->getBody(), true, 2, JSON_THROW_ON_ERROR), $message);
    }
}
