<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PayosGateway;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;

/**
 * Tạo attempt payOS (M4) trên booking thật, HTTP giả: `merchant_ref` là `orderCode` số, URL lưu mã hóa, lượt bị
 * cổng từ chối thôi đối soát.
 *
 * @group integration
 */
final class PayosStartAttemptTest extends TestCase
{
    use BookingFixtureTrait;

    private const CHECKSUM_KEY = 'payos-integration-checksum';
    private const PAYOS = [
        'client_id' => 'integration-client',
        'api_key' => 'integration-api-key',
        'checksum_key' => self::CHECKSUM_KEY,
        'return_base_url' => 'http://localhost:8080',
        // Giá ghế của fixture lớn hơn trần mặc định.
        'max_amount_vnd' => '100000000',
    ];

    private BookingService $bookingService;
    private TokenVault $tokenVault;
    /** @var array{userId:int,sessionId:int} */
    private array $customer;
    /** @var list<array<string,mixed>> body từng request gửi tới payOS giả */
    private array $sent = [];
    /** Response tạo link giả có kèm thông tin chuyển khoản (bin, số tài khoản, QR…). */
    private bool $withTransfer = false;
    private ?PaymentService $service = null;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->bookingService = new BookingService(LaravelConnection::on($this->pdo));
        $this->tokenVault = TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('PayosStartAttemptTest');
    }

    public function testStartAttemptStoresNumericRefAndEncryptedUrl(): void
    {
        $bookingCode = $this->pendingBooking();

        $view = $this->start($bookingCode, 'payos');

        $this->assertSame('pending', $view['status']);
        $row = $this->paymentByCode($view['paymentCode']);
        $this->assertSame(
            ['payos', substr(hash('sha256', 'integration-client'), 0, 32), 'v2'],
            [$row['provider'], $row['merchant_account_code'], $row['protocol_version']]
        );
        $this->assertMatchesRegularExpression('/\A[1-9][0-9]{12,15}\z/', $row['merchant_ref']);
        $this->assertNull($row['gateway_transaction_id']);
        $this->assertSame('pending', $row['reconciliation_state']);
        $this->assertCount(1, $this->sent);
        $this->assertSame((int) $row['merchant_ref'], $this->sent[0]['orderCode']);
        $this->assertSame((int) $row['amount_vnd'], $this->sent[0]['amount']);
        $this->assertStringEndsWith('/payments/return?provider=payos&booking=' . $bookingCode, $this->sent[0]['returnUrl']);
        $this->assertSame($this->sent[0]['returnUrl'], $this->sent[0]['cancelUrl']);
        $this->assertStringNotContainsString('payos', $row['payment_url_ciphertext']);
        $url = $this->tokenVault->decrypt($row['payment_url_ciphertext'], $row['encryption_key_id']);
        $this->assertSame([PayosGateway::CHECKOUT_PREFIX . 'abc123', $view['redirectUrl']], [$url, $url]);
        $this->assertSame(
            substr((string) $this->bookingByCode($bookingCode)['expires_at'], 0, 19) . '.000000',
            $row['gateway_expires_at']
        );
    }

    /** Thông tin chuyển khoản lưu mã hóa cùng link; replay vẫn chỉ trả link, trang chờ đọc được QR. */
    public function testTransferDetailsStoredEncryptedForOwnQrPage(): void
    {
        $this->withTransfer = true;
        $bookingCode = $this->pendingBooking();

        $view = $this->start($bookingCode, 'payos');

        $this->assertSame(['pending', PayosGateway::CHECKOUT_PREFIX . 'abc123'], [$view['status'], $view['redirectUrl']]);
        $row = $this->paymentByCode($view['paymentCode']);
        $this->assertStringNotContainsString('VQRQ0001', $row['payment_url_ciphertext']);
        $link = $this->service->openPaymentLink($this->customer['userId'], $this->customer['sessionId'], $bookingCode);
        $this->assertSame([
            'url' => PayosGateway::CHECKOUT_PREFIX . 'abc123',
            'transfer' => [
                'bin' => '970422', 'accountNumber' => 'VQRQ0001', 'accountName' => 'RAP DEMO',
                'description' => $this->sent[0]['description'], 'qrCode' => '00020101021238570010A000000727',
                'amount' => (int) $row['amount_vnd'],
            ],
        ], $link);
        $replay = $this->service->replayAttempt($this->customer['userId'], $this->customer['sessionId'], (int) $row['id']);
        $this->assertSame(PayosGateway::CHECKOUT_PREFIX . 'abc123', $replay['redirectUrl']);
        // Khách khác (phiên khác) không đọc được QR của đơn.
        $this->assertNull($this->service->openPaymentLink(null, $this->customer['sessionId'] + 100000, $bookingCode));
    }

    public function testReplayWithholdsLinkOfAnotherPayosChannel(): void
    {
        $view = $this->start($this->pendingBooking(), 'payos');
        $id = (int) $this->paymentByCode($view['paymentCode'])['id'];
        $replay = function (array $payos, array $enabled) use ($id): ?string {
            $registry = PaymentGatewayRegistry::fromConfig(['enabled_providers' => $enabled, 'payos' => $payos], 'test');

            return (new PaymentService(LaravelConnection::on($this->pdo), $registry, $this->tokenVault))->replayAttempt(
                $this->customer['userId'],
                $this->customer['sessionId'],
                $id
            )['redirectUrl'];
        };

        $this->assertSame($view['redirectUrl'], $replay(self::PAYOS, ['payos']));
        // Kênh khác (hoặc cổng đã tắt) thì khoản trả qua link cũ không được đối soát: không đưa khách sang đó.
        $this->assertNull($replay(['client_id' => 'another-client'] + self::PAYOS, ['payos']));
        $this->assertNull($replay(self::PAYOS, []));
    }

    public function testOtherProvidersKeepHexRef(): void
    {
        $view = $this->start($this->pendingBooking(), 'fake');

        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{48}\z/',
            $this->paymentByCode($view['paymentCode'])['merchant_ref']
        );
    }

    public function testRejectedAttemptIsSettled(): void
    {
        $bookingCode = $this->pendingBooking();

        $view = $this->start($bookingCode, 'payos', ['code' => '231', 'desc' => 'trùng']);

        $this->assertSame(['failed', null], [$view['status'], $view['redirectUrl']]);
        $row = $this->paymentByCode($view['paymentCode']);
        $this->assertSame(
            ['settled', null, null],
            [$row['reconciliation_state'], $row['next_reconcile_at'], $row['reconcile_locked_by']]
        );
        // Lượt bị từ chối không chặn lượt mới trên cùng đơn.
        $this->assertSame('pending', $this->start($bookingCode, 'payos')['status']);
    }

    public function testRejectedAfterExpiryClosedAttemptIsSettled(): void
    {
        $bookingCode = $this->pendingBooking();

        // Job hết hạn đóng lượt trong lúc payOS chưa trả lời.
        $view = $this->start($bookingCode, 'payos', ['code' => '231', 'desc' => 'trùng'], 200, function () use ($bookingCode): void {
            $this->pdo->prepare(
                "UPDATE payment_transactions p JOIN bookings b ON b.id = p.booking_id
                 SET p.status = 'expired', p.local_closed_at = UTC_TIMESTAMP(6), p.next_reconcile_at = UTC_TIMESTAMP(6)
                 WHERE b.public_code = ?"
            )->execute([$bookingCode]);
        });

        $row = $this->paymentByCode($view['paymentCode']);
        $this->assertSame(
            ['expired', 'settled', null],
            [$row['status'], $row['reconciliation_state'], $row['next_reconcile_at']]
        );
    }

    public function testRejectedLeavesLiveQueryLeaseAlone(): void
    {
        $bookingCode = $this->pendingBooking();

        $view = $this->start($bookingCode, 'payos', ['code' => '231', 'desc' => 'trùng'], 200, function () use ($bookingCode): void {
            $this->pdo->prepare(
                "UPDATE payment_transactions p JOIN bookings b ON b.id = p.booking_id
                 SET p.reconcile_locked_by = 'worker', p.reconcile_locked_until = UTC_TIMESTAMP(6) + INTERVAL 60 SECOND
                 WHERE b.public_code = ?"
            )->execute([$bookingCode]);
        });

        $row = $this->paymentByCode($view['paymentCode']);
        $this->assertSame(
            ['failed', 'pending', 'worker'],
            [$row['status'], $row['reconciliation_state'], $row['reconcile_locked_by']]
        );
    }

    public function testTransportFailureLeavesUnknownAttemptForReconcile(): void
    {
        $view = $this->start($this->pendingBooking(), 'payos', null, 503);

        $this->assertSame(['unknown', null], [$view['status'], $view['redirectUrl']]);
        $this->assertSame('pending', $this->paymentByCode($view['paymentCode'])['reconciliation_state']);
    }

    /**
     * @param ?array<string,mixed> $reply response thay cho response tạo link hợp lệ
     * @param ?\Closure $during chạy trong lúc "payOS" chưa trả lời
     * @return array{outcome:string, paymentCode:string, redirectUrl:?string, status:string}
     */
    private function start(
        string $bookingCode,
        string $provider,
        ?array $reply = null,
        int $status = 200,
        ?\Closure $during = null
    ): array {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(function (Request $request) use ($http, $reply, $status, $during) {
            $this->sent[] = $request->data();
            if ($during !== null) {
                $during();
            }

            return $http->response($reply ?? $this->created($request->data()), $status);
        });
        $registry = PaymentGatewayRegistry::fromConfig(
            ['enabled_providers' => ['fake', 'payos'], 'fake' => ['secret' => 'fake-secret'], 'payos' => self::PAYOS],
            'test',
            [],
            $http
        );

        $this->service = new PaymentService(LaravelConnection::on($this->pdo), $registry, $this->tokenVault);

        return $this->service->startAttempt(
            $bookingCode,
            $provider,
            $this->customer['userId'],
            $this->customer['sessionId']
        );
    }

    /** @param array<string,mixed> $body @return array<string,mixed> */
    private function created(array $body): array
    {
        $data = [
            'amount' => $body['amount'], 'orderCode' => $body['orderCode'], 'status' => 'PENDING',
            'checkoutUrl' => PayosGateway::CHECKOUT_PREFIX . 'abc123', 'expiredAt' => $body['expiredAt'],
        ];
        if ($this->withTransfer) {
            $data += [
                'bin' => '970422', 'accountNumber' => 'VQRQ0001', 'accountName' => 'RAP DEMO',
                'description' => $body['description'], 'qrCode' => '00020101021238570010A000000727',
            ];
        }
        ksort($data);
        $canonical = implode('&', array_map(static fn ($k, $v): string => "{$k}={$v}", array_keys($data), $data));

        return ['code' => '00', 'data' => $data, 'signature' => hash_hmac('sha256', $canonical, self::CHECKSUM_KEY)];
    }

    private function pendingBooking(): string
    {
        $fx = $this->makeFixture();
        $this->customer = $this->makeCustomer();
        $holdCode = $this->holdFor($this->customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);

        return $this->bookingService->createFromHold(
            $this->customer['sessionId'], $this->customer['userId'], $holdCode
        )['code'];
    }

    /** @return array<string,mixed> */
    private function paymentByCode(string $code): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code = ?');
        $statement->execute([$code]);
        $row = $statement->fetch();
        $this->assertIsArray($row, 'Không thấy payment_transactions của test.');

        return $row;
    }
}
