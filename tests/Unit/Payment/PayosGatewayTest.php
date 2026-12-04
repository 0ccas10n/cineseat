<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\GeneratesMerchantRef;
use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\RecordsCreateMetadata;
use App\Contracts\PaymentGateway;
use App\Services\Payment\PayosGateway;
use App\Services\Payment\PayosSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Adapter payOS (M4): thuần, HTTP giả. Chữ ký đối chiếu vector tính bằng openssl (một vector lấy đúng ví dụ trong
 * tài liệu payOS); response giả tự ký bằng công thức viết lại trong test, không gọi class đang thử.
 */
final class PayosGatewayTest extends TestCase
{
    private const ORDER_CODE = 9000000824571309;

    public function testImplementsContractAndReportsProvider(): void
    {
        $gateway = $this->gateway();

        $this->assertInstanceOf(PaymentGateway::class, $gateway);
        $this->assertInstanceOf(RecordsCreateMetadata::class, $gateway);
        $this->assertInstanceOf(GeneratesMerchantRef::class, $gateway);
        $this->assertSame('payos', $gateway->provider());
        $this->assertSame('v2', $gateway->protocolVersion());
        $this->assertSame(substr(hash('sha256', 'unit-client'), 0, 32), $gateway->merchantAccountCode());
        $this->assertSame('https://api-merchant.payos.vn', PayosGateway::API_URL);
        $this->assertSame('https://pay.payos.vn/web/', PayosGateway::CHECKOUT_PREFIX);
    }

    public function testDocumentedDataVector(): void
    {
        $vector = self::vectors()['documented'];

        $this->assertSame(
            '412e915d2871504ed31be63c8f62a149a4410d34c4c42affc9006ef9917eaa03',
            PayosSignature::forData($vector['data'], $vector['key'])
        );
    }

    public function testListValuesAreSignedAsSortedJson(): void
    {
        $vector = self::vectors()['nested'];

        $this->assertSame($vector['signature'], PayosSignature::forData($vector['data'], $vector['key']));
    }

    /** @return array<string,array{0:array<array-key,mixed>}> */
    public static function unsignableData(): array
    {
        return [
            'key lạ' => [['a b' => '1']],
            'key rỗng' => [['' => '1']],
            'số thực' => [['amount' => 1.5]],
            'object lồng' => [['data' => ['a' => 1]]],
            'chuỗi giả cặp key' => [['description' => 'x&amount=1']],
            'phần tử giả cặp key' => [['transactions' => [['note' => 'x&amount=1']]]],
            'số thực trong phần tử' => [['transactions' => [['amount' => 1.5]]]],
            'hai tầng mảng' => [['transactions' => [[['a' => 1]]]]],
        ];
    }

    /** @param array<array-key,mixed> $data */
    #[DataProvider('unsignableData')]
    public function testSignatureRejectsUnsupportedStructures(array $data): void
    {
        $this->expectException(InvalidSignature::class);
        PayosSignature::forData($data, 'k');
    }

    public function testCreateRequestSignatureMatchesOpensslVector(): void
    {
        $vector = self::vectors()['createRequest'];

        $this->assertSame($vector['signature'], PayosSignature::forPaymentRequest($vector['fields'], $vector['key']));
    }

    public function testCreatePostsHeadersBodyTimeoutsNoRedirect(): void
    {
        $seen = [];
        $http = $this->http(function (Request $request, array $options, Factory $http) use (&$seen) {
            $seen[] = [$request, $options];

            return $http->response($this->created($request));
        });

        $this->gateway($http)->createPayment($this->request());

        $this->assertCount(1, $seen);
        [$request, $options] = $seen[0];
        $this->assertSame(['POST', 'https://api-merchant.payos.vn/v2/payment-requests'], [$request->method(), $request->url()]);
        $this->assertTrue($request->isJson());
        $this->assertSame(['unit-client'], $request->header('x-client-id'));
        $this->assertSame(['unit-api-key'], $request->header('x-api-key'));
        $this->assertSame(['cinema-booking'], $request->header('User-Agent'));
        $this->assertSame([8, 3, false], [$options['timeout'], $options['connect_timeout'], $options['allow_redirects']]);
        $vector = self::vectors()['createRequest'];
        $this->assertSame(
            $vector['fields'] + ['expiredAt' => 1795960800, 'signature' => $vector['signature']],
            array_replace(array_intersect_key($vector['fields'], $request->data()), $request->data())
        );
    }

    public function testDescriptionIsNineCharacters(): void
    {
        $body = null;
        $http = $this->http(function (Request $request, array $options, Factory $http) use (&$body) {
            $body = $request->data();

            return $http->response($this->created($request));
        });

        $this->gateway($http)->createPayment($this->request(merchantRef: '1000000000007'));

        $this->assertSame('VE0000007', $body['description']);
        $this->assertSame(1000000000007, $body['orderCode']);
        $this->assertSame(1795960800, $body['expiredAt']);
    }

    public function testCreateMetadataKeepsWholeSecondExpiry(): void
    {
        $this->assertSame(
            [
                'providerCreatedAt' => '2026-11-29 13:50:00.250000',
                'providerCreatedAtRaw' => '1795960200',
                'gatewayExpiresAt' => '2026-11-29 14:00:00.000000',
            ],
            $this->gateway()->createMetadata('2026-11-29 13:50:00.250000', '2026-11-29 14:00:00.999999')
        );
    }

    public function testAcceptedReturnsCheckoutUrlAndNullTransactionId(): void
    {
        $http = $this->http(fn (Request $request, array $options, Factory $http) => $http->response($this->created($request)));

        $result = $this->gateway($http)->createPayment($this->request());

        $this->assertSame(CreateResult::ACCEPTED, $result->outcome);
        $this->assertSame(PayosGateway::CHECKOUT_PREFIX . 'abc123', $result->redirectUrl);
        $this->assertNull($result->gatewayTransactionId);
        $this->assertSame(['payos_code' => '00', 'orderCode' => self::ORDER_CODE], $result->rawSafe);
    }

    public function testAcceptedCarriesTransferDetailsForOwnQrPage(): void
    {
        $sent = null;
        $http = $this->http(function (Request $request, array $options, Factory $http) use (&$sent) {
            $sent = $request;

            return $http->response($this->created($request, ['accountName' => 'NGUYỄN VĂN A']));
        });

        $result = $this->gateway($http)->createPayment($this->request());

        $this->assertSame([
            'bin' => '970422', 'accountNumber' => '0000', 'accountName' => 'NGUYỄN VĂN A',
            'description' => $sent['description'], 'qrCode' => '000201', 'amount' => $sent['amount'],
        ], $result->transfer);
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function malformedTransferFields(): array
    {
        return [
            'QR rỗng' => [['qrCode' => '']],
            'QR có ký tự điều khiển' => [['qrCode' => "0002\n01"]],
            'BIN sai' => [['bin' => '97042']],
            'số tài khoản có ký tự lạ' => [['accountNumber' => '00-00']],
            'tên có thẻ HTML' => [['accountName' => '<b>A</b>']],
            'nội dung có dấu' => [['description' => 'VÉ 1']],
        ];
    }

    /**
     * Thông tin chuyển khoản sai mẫu chỉ làm mất QR tự hiện; link payOS vẫn dùng được.
     *
     * @param array<string,mixed> $override
     */
    #[DataProvider('malformedTransferFields')]
    public function testMalformedTransferDetailsKeepLinkWithoutTransfer(array $override): void
    {
        $http = $this->http(
            fn (Request $request, array $options, Factory $http) => $http->response($this->created($request, $override))
        );

        $result = $this->gateway($http)->createPayment($this->request());

        $this->assertSame(CreateResult::ACCEPTED, $result->outcome);
        $this->assertSame(PayosGateway::CHECKOUT_PREFIX . 'abc123', $result->redirectUrl);
        $this->assertNull($result->transfer);
    }

    public function testBusinessErrorIsRejected(): void
    {
        $http = $this->http(fn (Request $request, array $options, Factory $http) => $http->response(
            ['code' => '231', 'desc' => 'Đơn thanh toán đã tồn tại']
        ));

        $result = $this->gateway($http)->createPayment($this->request());

        $this->assertSame([CreateResult::REJECTED, ''], [$result->outcome, $result->redirectUrl]);
        $this->assertSame(['payos_code' => '231'], $result->rawSafe);
    }

    /** @return array<string,array{0:string}> */
    public static function untrustedCreateResponses(): array
    {
        return [
            'HTTP 500' => ['http500'],
            'HTTP 429' => ['http429'],
            'không phải JSON' => ['text'],
            'thiếu code' => ['nocode'],
            'code không phải chuỗi' => ['intcode'],
            'thiếu data' => ['nodata'],
            'chữ ký sai' => ['signature'],
            'mã đơn khác' => ['ordercode'],
            'số tiền khác' => ['amount'],
            'checkoutUrl host lạ' => ['host'],
            'checkoutUrl có query' => ['query'],
            'hạn link muộn hơn hạn gửi' => ['later'],
            'thiếu hạn link' => ['noexpiry'],
            'mã lỗi nhưng kèm dữ liệu' => ['errordata'],
        ];
    }

    #[DataProvider('untrustedCreateResponses')]
    public function testUntrustedResponseIsUnknown(string $case): void
    {
        $http = $this->http(function (Request $request, array $options, Factory $http) use ($case) {
            $good = $this->created($request);

            return match ($case) {
                'http500' => $http->response($good, 500),
                'http429' => $http->response('', 429),
                'text' => $http->response('<html>'),
                'nocode' => $http->response(['desc' => 'x']),
                'intcode' => $http->response(['code' => 0] + $good),
                'nodata' => $http->response(['code' => '00', 'desc' => 'success']),
                'signature' => $http->response(['signature' => str_repeat('0', 64)] + $good),
                'ordercode' => $http->response($this->created($request, ['orderCode' => 5])),
                'amount' => $http->response($this->created($request, ['amount' => 1])),
                'host' => $http->response($this->created($request, ['checkoutUrl' => 'https://evil.test/web/abc'])),
                'query' => $http->response($this->created($request, ['checkoutUrl' => PayosGateway::CHECKOUT_PREFIX . 'abc?x=1'])),
                'later' => $http->response($this->created($request, ['expiredAt' => $request['expiredAt'] + 1])),
                'noexpiry' => $http->response($this->created($request, ['expiredAt' => null])),
                'errordata' => $http->response(['code' => '20'] + $good),
            };
        });

        $result = $this->gateway($http)->createPayment($this->request());

        $this->assertSame([CreateResult::UNKNOWN, ''], [$result->outcome, $result->redirectUrl]);
    }

    public function testTransportFailureThrowsWithoutDetails(): void
    {
        $calls = 0;
        $http = $this->http(function () use (&$calls): never {
            $calls++;
            throw new ConnectionException('https://api-merchant.payos.vn unit-api-key');
        });

        try {
            $this->gateway($http)->createPayment($this->request());
            $this->fail('Lỗi mạng phải ném.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('unit-api-key', (string) $e);
        }
        $this->assertSame(1, $calls);
    }

    public function testAmountAboveCapIsRejectedWithoutHttp(): void
    {
        $http = $this->http(fn () => $this->fail('Không được gọi payOS.'));

        $result = $this->gateway($http)->createPayment($this->request(amountVnd: 10001));

        $this->assertSame(CreateResult::REJECTED, $result->outcome);
        $this->assertSame(['reason' => 'amount_above_cap'], $result->rawSafe);
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function incompleteRequests(): array
    {
        return [
            'ref hex' => [['merchantRef' => str_repeat('a', 48)]],
            'ref vượt trần' => [['merchantRef' => '9007199254740992']],
            'ref số 0 đầu' => [['merchantRef' => '0123']],
            'tiền 0' => [['amountVnd' => 0]],
            'thiếu mã đơn' => [['bookingCode' => null]],
            'thiếu hạn' => [['expiresAtUtc' => null]],
        ];
    }

    /** @param array<string,mixed> $override */
    #[DataProvider('incompleteRequests')]
    public function testCreateRejectsIncompleteRequest(array $override): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->gateway($this->http(fn () => $this->fail('Không được gọi payOS.')))->createPayment($this->request(...$override));
    }

    public function testMerchantRefIsDecimalWithinRange(): void
    {
        $gateway = $this->gateway();
        $seen = [];
        for ($i = 0; $i < 200; $i++) {
            $ref = $gateway->newMerchantRef();
            $this->assertMatchesRegularExpression('/\A[1-9][0-9]{12,15}\z/', $ref);
            $this->assertLessThanOrEqual(9007199254740991, (int) $ref);
            $seen[$ref] = true;
        }
        $this->assertCount(200, $seen);
    }

    public function testWebhookReadsDocumentedSample(): void
    {
        $vector = self::vectors()['documented'];
        $gateway = new PayosGateway('c', 'a', $vector['key'], 'http://localhost:8080', 10000);

        $verified = $gateway->verifyNotification(
            [],
            ['code' => '00', 'success' => true, 'data' => $vector['data'], 'signature' => $vector['signature']],
            ''
        );

        $this->assertSame(
            ['123', 'TF230204212323', 3000, 'captured', '2023-02-04 11:25:00.000000'],
            [
                $verified->merchantRef, $verified->gatewayTransactionId, $verified->amountVnd, $verified->outcome,
                $verified->providerPaidAt,
            ]
        );
        $this->assertSame(hash('sha256', 'payos|123|TF230204212323|3000|00', true), $verified->eventKey);
    }

    public function testWebhookVerifiesSignedDataOnly(): void
    {
        $body = $this->webhookBody();
        // `code`, `success` ngoài cùng không được ký nên không được quyết định gì.
        $tampered = ['code' => '99', 'desc' => 'x', 'success' => false] + $body;

        $this->assertEquals(
            $this->gateway()->verifyNotification([], $body, ''),
            $this->gateway()->verifyNotification([], $tampered, '')
        );
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function untrustedWebhookData(): array
    {
        return [
            'dấu bằng' => [['description' => 'a=b']],
            'mảng' => [['items' => []]],
            'bool' => [['flag' => true]],
            'orderCode chuỗi' => [['orderCode' => '5']],
            'orderCode 0' => [['orderCode' => 0]],
            'orderCode vượt trần' => [['orderCode' => 9007199254740992]],
            'tiền 0' => [['amount' => 0]],
            'tiền chuỗi' => [['amount' => '2000']],
            'thiếu code' => [['code' => null]],
            'currency số' => [['currency' => 704]],
        ];
    }

    /** @param array<string,mixed> $override dữ liệu ký ĐÚNG nhưng sai kiểu */
    #[DataProvider('untrustedWebhookData')]
    public function testRejectsSignedButMalformedData(array $override): void
    {
        $this->expectException(InvalidSignature::class);
        $this->gateway()->verifyNotification([], $this->webhookBody($override), '');
    }

    public function testRejectsBadOrMissingSignature(): void
    {
        $good = $this->webhookBody();
        $cases = [
            ['signature' => str_repeat('0', 64)] + $good,
            ['signature' => null] + $good,
            ['data' => ['amount' => 1] + $good['data']] + $good,
            ['data' => null] + $good,
            [],
        ];
        foreach ($cases as $body) {
            try {
                $this->gateway()->verifyNotification([], $body, '');
                $this->fail('Webhook không tin được phải bị từ chối.');
            } catch (InvalidSignature) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function unpaidWebhookData(): array
    {
        return ['mã khác 00' => [['code' => '01']], 'tiền tệ khác' => [['currency' => 'USD']]];
    }

    /** @param array<string,mixed> $override */
    #[DataProvider('unpaidWebhookData')]
    public function testNonSuccessDataIsIgnored(array $override): void
    {
        $this->assertSame('ignored', $this->gateway()->verifyNotification([], $this->webhookBody($override), '')->outcome);
    }

    public function testUnstorableReferenceAndTimeBecomeNull(): void
    {
        foreach ([['', 'x'], [str_repeat('r', 65), '2026-02-30 10:00:00'], ['có dấu', '']] as [$reference, $time]) {
            $verified = $this->gateway()->verifyNotification(
                [],
                $this->webhookBody(['reference' => $reference, 'transactionDateTime' => $time]),
                ''
            );
            $this->assertSame([null, null], [$verified->gatewayTransactionId, $verified->providerPaidAt]);
        }
    }

    public function testSafePayloadHasNoPayerFields(): void
    {
        $verified = $this->gateway()->verifyNotification([], $this->webhookBody(), '');

        $this->assertSame(
            ['orderCode', 'amount', 'code', 'currency', 'reference', 'paymentLinkId', 'transactionDateTime'],
            array_keys($verified->rawSafe)
        );
    }

    /** @return array<string,array{0:bool,1:string,2:int,3:bool}> */
    public static function acknowledgements(): array
    {
        return [
            'đã xử lý' => [true, 'confirmed', 200, true],
            'trùng' => [true, 'replayed', 200, true],
            'không có lượt' => [false, 'not_found', 200, true],
            'chữ ký sai' => [false, 'invalid', 400, false],
            'lỗi hệ thống' => [false, 'error', 500, false],
        ];
    }

    #[DataProvider('acknowledgements')]
    public function testAcknowledge(bool $accepted, string $reason, int $status, bool $success): void
    {
        $ack = $this->gateway()->acknowledge(new NotificationOutcome($accepted, $reason));

        $this->assertSame(
            [$status, json_encode(['success' => $success]), ['Content-Type' => 'application/json']],
            [$ack->statusCode, $ack->body, $ack->headers]
        );
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function webhookBody(array $override = []): array
    {
        $data = $override + [
            'orderCode' => self::ORDER_CODE, 'amount' => 2000, 'description' => 'VE4571309',
            'accountNumber' => '0000', 'reference' => 'FT1', 'transactionDateTime' => '2026-11-29 21:05:06',
            'currency' => 'VND', 'paymentLinkId' => 'abc123', 'code' => '00', 'desc' => 'success',
            'counterAccountName' => 'NGUOI CHUYEN', 'counterAccountNumber' => '9704',
        ];
        $pairs = $data;
        ksort($pairs);
        $canonical = implode('&', array_map(
            static fn ($key, $value): string => $key . '=' . (is_array($value) ? json_encode($value) : (
                is_bool($value) ? ($value ? 'true' : 'false') : $value
            )),
            array_keys($pairs),
            $pairs
        ));

        return [
            'code' => '00', 'desc' => 'success', 'success' => true, 'data' => $data,
            'signature' => hash_hmac('sha256', $canonical, self::vectors()['createRequest']['key']),
        ];
    }

    private function gateway(?Factory $http = null): PayosGateway
    {
        return new PayosGateway(
            'unit-client',
            'unit-api-key',
            self::vectors()['createRequest']['key'],
            'http://localhost:8080/',
            10000,
            $http
        );
    }

    private function http(\Closure $handler): Factory
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(fn (Request $request, array $options) => $handler($request, $options, $http));

        return $http;
    }

    private function request(
        string $merchantRef = '9000000824571309',
        int $amountVnd = 2000,
        ?string $bookingCode = 'abababababababababababababababababababababababab',
        ?string $expiresAtUtc = '2026-11-29 14:00:00.999999'
    ): PaymentRequest {
        return new PaymentRequest(
            1,
            $merchantRef,
            $amountVnd,
            'Thanh toán đơn thử',
            $bookingCode,
            '2026-11-29 13:50:00.250000',
            $expiresAtUtc,
            null
        );
    }

    /**
     * Response tạo link ký đúng cho request vừa gửi; `$override` đổi dữ liệu TRƯỚC khi ký.
     *
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function created(Request $request, array $override = []): array
    {
        $data = $override + [
            'bin' => '970422', 'accountNumber' => '0000', 'accountName' => 'UNIT',
            'amount' => $request['amount'], 'description' => $request['description'],
            'orderCode' => $request['orderCode'], 'currency' => 'VND', 'paymentLinkId' => 'abc123',
            'status' => 'PENDING', 'expiredAt' => $request['expiredAt'],
            'checkoutUrl' => PayosGateway::CHECKOUT_PREFIX . 'abc123', 'qrCode' => '000201',
        ];
        $pairs = $data;
        ksort($pairs);
        $canonical = implode('&', array_map(static fn ($k, $v): string => "{$k}={$v}", array_keys($pairs), $pairs));

        return [
            'code' => '00', 'desc' => 'success', 'data' => $data,
            'signature' => hash_hmac('sha256', $canonical, self::vectors()['createRequest']['key']),
        ];
    }

    /** @return array<string,array<string,mixed>> */
    private static function vectors(): array
    {
        return json_decode(
            (string) file_get_contents(__DIR__ . '/../../Support/Fixtures/payos/golden-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }
}
