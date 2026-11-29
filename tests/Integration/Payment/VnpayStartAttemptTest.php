<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\GatewayAckResponse;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\RecordsCreateMetadata;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\PaymentGateway;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Services\Payment\VnpayGateway;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tạo attempt VNPay (M3a) trên booking thật: metadata cho QueryDR được ghi ngay lúc INSERT, URL lưu mã hóa.
 *
 * @group integration
 */
final class VnpayStartAttemptTest extends TestCase
{
    use BookingFixtureTrait;

    private const VNPAY = [
        'tmn_code' => 'TESTTMN1',
        'hash_secret' => 'vnpay-integration-secret',
        'return_base_url' => 'http://localhost:8080',
    ];

    private BookingService $bookingService;
    private TokenVault $tokenVault;
    /** @var array{userId:int,sessionId:int} */
    private array $customer;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->bookingService = new BookingService(LaravelConnection::on($this->pdo));
        $this->tokenVault = TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('VnpayStartAttemptTest');
    }

    public function testStartAttemptStoresMetadataAndSignedSandboxUrl(): void
    {
        $bookingCode = $this->pendingBooking();

        $view = $this->service()->startAttempt(
            $bookingCode,
            'vnpay',
            $this->customer['userId'],
            $this->customer['sessionId'],
            null,
            '203.0.113.9'
        );

        $this->assertSame('pending', $view['status']);
        $row = $this->paymentByCode($view['paymentCode']);
        $booking = $this->bookingByCode($bookingCode);
        $this->assertSame(['vnpay', 'TESTTMN1', '2.1.0'], [$row['provider'], $row['merchant_account_code'], $row['protocol_version']]);
        $this->assertMetadata($row, $booking);
        $this->assertStringNotContainsString('vnpayment', $row['payment_url_ciphertext']);
        $url = $this->tokenVault->decrypt($row['payment_url_ciphertext'], $row['encryption_key_id']);
        $this->assertSame($view['redirectUrl'], $url);
        $this->assertStringStartsWith(VnpayGateway::PAY_URL . '?', $url);

        [$signed, $signature] = explode('&vnp_SecureHash=', explode('?', $url, 2)[1]);
        $this->assertSame(hash_hmac('sha512', $signed, self::VNPAY['hash_secret']), $signature);
        parse_str($signed, $query);
        $this->assertSame((string) ((int) $row['amount_vnd'] * 100), $query['vnp_Amount']);
        $this->assertSame($row['merchant_ref'], $query['vnp_TxnRef']);
        $this->assertSame($row['provider_created_at_raw'], $query['vnp_CreateDate']);
        $this->assertSame($this->gmt7($booking['expires_at']), $query['vnp_ExpireDate']);
        $this->assertSame('203.0.113.9', $query['vnp_IpAddr']);
        $this->assertSame(
            'http://localhost:8080/payments/return?provider=vnpay&code=' . $bookingCode,
            $query['vnp_ReturnUrl']
        );
    }

    public function testMetadataPresentWhenCreateThrows(): void
    {
        $bookingCode = $this->pendingBooking();
        $seen = null;
        $gateway = $this->gatewayDouble(function () use (&$seen, $bookingCode): void {
            $statement = $this->pdo->prepare(
                'SELECT p.provider_created_at_raw FROM payment_transactions p
                 JOIN bookings b ON b.id = p.booking_id WHERE b.public_code = ?'
            );
            $statement->execute([$bookingCode]);
            $seen = $statement->fetchColumn();
            throw new RuntimeException('create lỗi giả lập');
        });

        $view = $this->service(['vnpay' => $gateway])->startAttempt(
            $bookingCode, 'vnpay', $this->customer['userId'], $this->customer['sessionId']
        );

        $this->assertSame('unknown', $view['status']);
        $this->assertNull($view['redirectUrl']);
        $row = $this->paymentByCode($view['paymentCode']);
        $this->assertMetadata($row, $this->bookingByCode($bookingCode));
        // Metadata đã có trong DB trước khi gọi cổng.
        $this->assertSame($row['provider_created_at_raw'], $seen);
    }

    public function testUrlIsNotReturnedOncePastGatewayExpiry(): void
    {
        $bookingCode = $this->pendingBooking();
        // Hạn gửi cho cổng trôi qua trong lúc chờ cổng, còn hạn đơn và hạn bán vẫn còn.
        $gateway = $this->gatewayDouble(function () use ($bookingCode): void {
            $this->pdo->prepare(
                'UPDATE payment_transactions p JOIN bookings b ON b.id = p.booking_id
                 SET p.gateway_expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE b.public_code = ?'
            )->execute([$bookingCode]);
        });

        $view = $this->service(['vnpay' => $gateway])->startAttempt(
            $bookingCode, 'vnpay', $this->customer['userId'], $this->customer['sessionId']
        );

        $this->assertSame('pending', $view['status']);
        $this->assertNull($view['redirectUrl']);
    }

    public function testReplayReturnsSameUrl(): void
    {
        $bookingCode = $this->pendingBooking();
        $view = $this->service()->startAttempt(
            $bookingCode, 'vnpay', $this->customer['userId'], $this->customer['sessionId']
        );
        $row = $this->paymentByCode($view['paymentCode']);

        $replayed = $this->service()->replayAttempt(
            $this->customer['userId'], $this->customer['sessionId'], (int) $row['id']
        );

        $this->assertSame($view['redirectUrl'], $replayed['redirectUrl']);
        $this->assertSame('pending', $replayed['status']);
    }

    public function testFakeAttemptLeavesProviderTimesNull(): void
    {
        $view = $this->service()->startAttempt(
            $this->pendingBooking(), 'fake', $this->customer['userId'], $this->customer['sessionId']
        );

        $row = $this->paymentByCode($view['paymentCode']);
        $this->assertSame(
            [null, null, null],
            [$row['provider_created_at'], $row['provider_created_at_raw'], $row['gateway_expires_at']]
        );
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $booking */
    private function assertMetadata(array $row, array $booking): void
    {
        $this->assertSame($row['created_at'], $row['provider_created_at']);
        $this->assertSame($this->gmt7($row['created_at']), $row['provider_created_at_raw']);
        $this->assertSame(substr((string) $booking['expires_at'], 0, 19) . '.000000', $row['gateway_expires_at']);
    }

    private function gmt7(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('+07:00'))->format('YmdHis');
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

    /** @param array<string,PaymentGateway> $overrides */
    private function service(array $overrides = []): PaymentService
    {
        return new PaymentService(
            LaravelConnection::on($this->pdo),
            PaymentGatewayRegistry::fromConfig(
                ['enabled_providers' => ['fake', 'vnpay'], 'fake' => ['secret' => 'fake-secret'], 'vnpay' => self::VNPAY],
                'test',
                $overrides
            ),
            $this->tokenVault
        );
    }

    /** Adapter thật, chạy `$beforeCreate` ngay trước `createPayment` (có thể ném). */
    private function gatewayDouble(\Closure $beforeCreate): PaymentGateway
    {
        $inner = new VnpayGateway(
            self::VNPAY['tmn_code'],
            self::VNPAY['hash_secret'],
            self::VNPAY['return_base_url']
        );

        return new class ($inner, $beforeCreate) implements PaymentGateway, RecordsCreateMetadata {
            public function __construct(private readonly VnpayGateway $inner, private readonly \Closure $beforeCreate)
            {
            }

            public function provider(): string
            {
                return $this->inner->provider();
            }

            public function merchantAccountCode(): string
            {
                return $this->inner->merchantAccountCode();
            }

            public function protocolVersion(): string
            {
                return $this->inner->protocolVersion();
            }

            public function createMetadata(string $createdAtUtc, string $expiresAtUtc): array
            {
                return $this->inner->createMetadata($createdAtUtc, $expiresAtUtc);
            }

            public function createPayment(PaymentRequest $request): CreateResult
            {
                ($this->beforeCreate)();

                return $this->inner->createPayment($request);
            }

            public function verifyNotification(array $query, array $body, string $rawBody): VerifiedNotification
            {
                return $this->inner->verifyNotification($query, $body, $rawBody);
            }

            public function query(PaymentQuery $query): QueryResult
            {
                return $this->inner->query($query);
            }

            public function acknowledge(NotificationOutcome $outcome): GatewayAckResponse
            {
                return $this->inner->acknowledge($outcome);
            }
        };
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
