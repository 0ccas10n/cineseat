<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment;

use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\RecordsCreateMetadata;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\PaymentGateway;
use App\Services\Payment\ApplyOutcome;
use App\Services\Payment\VnpayGateway;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Adapter VNPay 2.1.0 (M3a): thuần, không DB/HTTP. Chữ ký đối chiếu golden vector tính bằng openssl;
 * các ca biến thể tự ký bằng công thức viết lại trong test, không gọi helper của class.
 */
final class VnpayGatewayTest extends TestCase
{
    public function testImplementsContractAndReportsProvider(): void
    {
        $gateway = $this->gateway();

        $this->assertInstanceOf(PaymentGateway::class, $gateway);
        $this->assertInstanceOf(RecordsCreateMetadata::class, $gateway);
        $this->assertSame('vnpay', $gateway->provider());
        $this->assertSame('TESTTMN1', $gateway->merchantAccountCode());
        $this->assertSame('2.1.0', $gateway->protocolVersion());
        $this->assertSame('https://sandbox.vnpayment.vn/paymentv2/vpcpay.html', VnpayGateway::PAY_URL);
    }

    public function testCanonicalAndSignatureMatchGoldenVectors(): void
    {
        $vectors = self::vectors();
        $this->assertCount(2, $vectors['pay']);
        foreach ($vectors['pay'] as $vector) {
            $input = $vector['input'];
            $result = $this->gateway($input['returnBaseUrl'])->createPayment($this->request($input));
            $this->assertSame('accepted', $result->outcome, $vector['name']);
            $this->assertNull($result->gatewayTransactionId);
            $this->assertSame(
                VnpayGateway::PAY_URL . '?' . $vector['canonical'] . '&vnp_SecureHash=' . $vector['signature'],
                $result->redirectUrl,
                $vector['name']
            );
            $this->assertSame(
                ['vnp_Amount' => (string) ($input['amountVnd'] * 100), 'vnp_TxnRef' => $input['merchantRef']],
                $result->rawSafe
            );
        }
        $this->assertCount(3, $vectors['notification']);
        foreach ($vectors['notification'] as $vector) {
            // Thứ tự field đảo ngược: adapter phải tự sắp xếp; field ngoài `vnp_*` không tham gia chữ ký.
            $query = array_reverse($vector['query'], true)
                + ['utm_source' => 'x', 'vnp_SecureHash' => $vector['signature']];
            $this->assertSame($vector['canonical'], VnpayGateway::canonical($query), $vector['name']);
            $this->assertSame('ref001', $this->gateway()->verifyNotification($query, [], '')->merchantRef, $vector['name']);
        }
    }

    public function testPayMetadataUsesGmt7AndWholeSeconds(): void
    {
        $this->assertSame([
            'providerCreatedAt' => '2026-12-31 23:59:59.987654',
            'providerCreatedAtRaw' => '20270101065959',
            'gatewayExpiresAt' => '2027-01-01 00:09:59.000000',
        ], $this->gateway()->createMetadata('2026-12-31 23:59:59.987654', '2027-01-01 00:09:59.123456'));
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidRequests(): array
    {
        return [
            'thiếu mã đơn' => [['bookingCode' => null]],
            'thiếu giờ tạo' => [['createdAtUtc' => null]],
            'thiếu hạn' => [['expiresAtUtc' => null]],
            'giờ sai định dạng' => [['createdAtUtc' => 'hom nay']],
            'tiền bằng 0' => [['amountVnd' => 0]],
            'tiền quá 12 chữ số' => [['amountVnd' => 10000000000]],
            'return url quá 255' => [['returnBaseUrl' => 'https://example.test/' . str_repeat('a', 200)]],
            'mã đơn rỗng' => [['bookingCode' => '']],
            'ref rỗng' => [['merchantRef' => '']],
            'ref có dấu câu' => [['merchantRef' => 'ref-001']],
            'ref dài quá' => [['merchantRef' => str_repeat('a', 65)]],
            'ngày không tồn tại' => [['createdAtUtc' => '2026-02-30 10:00:00.000000']],
            'hạn không tồn tại' => [['expiresAtUtc' => '2026-11-29 25:00:00.000000']],
            'giờ có byte NUL' => [['createdAtUtc' => "2026-11-29 12:30:00.000000\0"]],
        ];
    }

    /** @param array<string,mixed> $override */
    #[DataProvider('invalidRequests')]
    public function testCreateRejectsIncompleteRequest(array $override): void
    {
        $input = $override + self::vectors()['pay'][0]['input'];

        $this->expectException(InvalidArgumentException::class);
        $this->gateway($input['returnBaseUrl'])->createPayment($this->request($input));
    }

    /** @return array<string,array{0:?string,1:string}> */
    public static function clientIps(): array
    {
        return [
            'null' => [null, '127.0.0.1'],
            'ipv6 loopback ngắn hơn 7' => ['::1', '127.0.0.1'],
            'không phải ip' => ['unknown-client', '127.0.0.1'],
            'ipv4' => ['10.1.2.3', '10.1.2.3'],
        ];
    }

    #[DataProvider('clientIps')]
    public function testClientIpFallback(?string $ip, string $expected): void
    {
        $input = ['clientIp' => $ip] + self::vectors()['pay'][0]['input'];
        $url = $this->gateway()->createPayment($this->request($input))->redirectUrl;
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame($expected, $query['vnp_IpAddr']);
    }

    public function testVerifiedNotificationFields(): void
    {
        $vector = self::vectors()['notification'][0];
        $verified = $this->gateway()->verifyNotification(
            $vector['query'] + ['vnp_SecureHash' => $vector['signature']],
            [],
            ''
        );

        $this->assertSame('ref001', $verified->merchantRef);
        $this->assertSame('14226112', $verified->gatewayTransactionId);
        $this->assertSame(150000, $verified->amountVnd);
        $this->assertSame(VerifiedNotification::CAPTURED, $verified->outcome);
        $this->assertSame('2026-11-29 12:32:10.000000', $verified->providerPaidAt);
        $this->assertSame(hash('sha256', 'vnpay|ref001|14226112|00|00|15000000', true), $verified->eventKey);
        $this->assertEquals([
            'vnp_TxnRef' => 'ref001', 'vnp_Amount' => '15000000', 'vnp_ResponseCode' => '00',
            'vnp_TransactionStatus' => '00', 'vnp_TransactionNo' => '14226112', 'vnp_BankCode' => 'NCB',
            'vnp_CardType' => 'ATM', 'vnp_PayDate' => '20261129193210',
        ], $verified->rawSafe);
    }

    public function testAcceptsUppercaseHex(): void
    {
        $vector = self::vectors()['notification'][0];
        $query = $vector['query'] + ['vnp_SecureHash' => strtoupper($vector['signature'])];

        $this->assertSame('ref001', $this->gateway()->verifyNotification($query, [], '')->merchantRef);
    }

    /** @return array<string,array{0:string,1:string,2:string}> */
    public static function classifications(): array
    {
        return [
            'thành công' => ['00', '00', 'captured'],
            'khách hủy' => ['24', '02', 'failed'],
            'hết hạn chờ' => ['11', '02', 'failed'],
            'chưa hoàn tất' => ['99', '01', 'suspect'],
            'chưa hoàn tất, khách hủy' => ['24', '01', 'suspect'],
            'status lạ' => ['24', '99', 'suspect'],
            'đang hoàn tiền' => ['24', '05', 'suspect'],
            'hoàn bị từ chối' => ['99', '09', 'suspect'],
            'lỗi giao dịch, mã khác' => ['99', '02', 'failed'],
            'mã 07' => ['07', '00', 'suspect'],
            'mã 07, status lỗi' => ['07', '02', 'suspect'],
            'status đảo' => ['99', '04', 'suspect'],
            'status gian lận' => ['24', '07', 'suspect'],
            'chỉ response 00' => ['00', '02', 'suspect'],
            'response 00, đang hoàn' => ['00', '05', 'suspect'],
            'chỉ status 00' => ['24', '00', 'suspect'],
        ];
    }

    #[DataProvider('classifications')]
    public function testClassifiesCapturedSuspectFailed(string $responseCode, string $status, string $expected): void
    {
        $query = $this->signed(['vnp_ResponseCode' => $responseCode, 'vnp_TransactionStatus' => $status]);

        $this->assertSame($expected, $this->gateway()->verifyNotification($query, [], '')->outcome);
    }

    public function testZeroTransactionNoBecomesNull(): void
    {
        $vector = self::vectors()['notification'][1];
        $verified = $this->gateway()->verifyNotification(
            $vector['query'] + ['vnp_SecureHash' => $vector['signature']],
            [],
            ''
        );

        $this->assertNull($verified->gatewayTransactionId);
        $this->assertSame(VerifiedNotification::FAILED, $verified->outcome);
    }

    public function testMissingOrInvalidPayDateAndOptionalFields(): void
    {
        foreach ([null, 'khong-phai-ngay', '20261399999999', "2026112919321\0", "20261129193210\n"] as $payDate) {
            $query = $this->signed(['vnp_PayDate' => $payDate, 'vnp_BankCode' => null, 'vnp_CardType' => null]);
            $verified = $this->gateway()->verifyNotification($query, [], '');
            $this->assertNull($verified->providerPaidAt);
            $this->assertArrayNotHasKey('vnp_BankCode', $verified->rawSafe);
        }
    }

    /** Giá trị ngoài miền DATETIME của MySQL hay không phải UTF-8 không được làm rollback giao dịch đã ký đúng. */
    public function testSignedButUnstorableOptionalValuesAreDropped(): void
    {
        foreach (['00000101000000', '00010101000000', '09991231235959'] as $payDate) {
            $verified = $this->gateway()->verifyNotification($this->signed(['vnp_PayDate' => $payDate]), [], '');
            $this->assertNull($verified->providerPaidAt, $payDate);
        }
        $this->assertSame(
            '9999-12-31 16:59:59.000000',
            $this->gateway()->verifyNotification($this->signed(['vnp_PayDate' => '99991231235959']), [], '')->providerPaidAt
        );
        foreach (["\xff\xfe", 'co khoang trang', '', str_repeat('A', 21), "NCB\n"] as $bad) {
            $query = $this->signed(['vnp_BankCode' => $bad, 'vnp_CardType' => $bad, 'vnp_PayDate' => $bad]);
            $verified = $this->gateway()->verifyNotification($query, [], '');
            $this->assertEqualsCanonicalizing(
                ['vnp_TxnRef', 'vnp_Amount', 'vnp_ResponseCode', 'vnp_TransactionStatus', 'vnp_TransactionNo'],
                array_keys($verified->rawSafe),
                bin2hex($bad)
            );
            $this->assertIsString(json_encode($verified->rawSafe, JSON_THROW_ON_ERROR));
        }
    }

    /** @return array<string,array{0:array<string,mixed>}> field null ⇒ bỏ hẳn; chữ ký vẫn đúng với dữ liệu gửi */
    public static function malformedButSigned(): array
    {
        return [
            'tmn lạ' => [['vnp_TmnCode' => 'OTHERTMN']],
            'thiếu tmn' => [['vnp_TmnCode' => null]],
            'thiếu ref' => [['vnp_TxnRef' => null]],
            'ref có ký tự lạ' => [['vnp_TxnRef' => 'ref 001']],
            'ref dài quá' => [['vnp_TxnRef' => str_repeat('a', 65)]],
            'thiếu tiền' => [['vnp_Amount' => null]],
            'tiền không chia hết 100' => [['vnp_Amount' => '15000050']],
            'tiền 0' => [['vnp_Amount' => '000']],
            'tiền thập phân' => [['vnp_Amount' => '150000.00']],
            'tiền quá 12 chữ số' => [['vnp_Amount' => '1000000000000']],
            'thiếu response code' => [['vnp_ResponseCode' => null]],
            'response code sai' => [['vnp_ResponseCode' => '0']],
            'thiếu status' => [['vnp_TransactionStatus' => null]],
            'thiếu transaction no' => [['vnp_TransactionNo' => null]],
            'transaction no sai' => [['vnp_TransactionNo' => '12a']],
            'transaction no dài quá' => [['vnp_TransactionNo' => '1234567890123456']],
            'xuống dòng cuối ref' => [['vnp_TxnRef' => "ref001\n"]],
        ];
    }

    /** @param array<string,mixed> $override */
    #[DataProvider('malformedButSigned')]
    public function testRejectsMalformedNotification(array $override): void
    {
        $this->expectException(InvalidSignature::class);
        $this->gateway()->verifyNotification($this->signed($override), [], '');
    }

    public function testRejectsTamperedOrMissingSignature(): void
    {
        $good = $this->signed([]);
        $cases = [
            'sửa tiền' => ['vnp_Amount' => '100'] + $good,
            'thêm field' => $good + ['vnp_Extra' => '1'],
            'chữ ký sai' => ['vnp_SecureHash' => str_repeat('0', 128)] + $good,
            'thiếu chữ ký' => array_diff_key($good, ['vnp_SecureHash' => 1]),
            'chữ ký là mảng' => ['vnp_SecureHash' => ['x']] + $good,
            'field là mảng' => ['vnp_BankCode' => ['NCB']] + $good,
            'rỗng' => [],
        ];
        foreach ($cases as $name => $query) {
            try {
                $this->gateway()->verifyNotification($query, [], '');
                $this->fail($name . ' phải bị từ chối');
            } catch (InvalidSignature) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            (new VnpayGateway('TESTTMN1', 'secret-khac', 'http://localhost:8080'))->verifyNotification($good, [], '');
            $this->fail('secret khác phải bị từ chối');
        } catch (InvalidSignature) {
            $this->addToAssertionCount(1);
        }
    }

    public function testEveryOtherVnpFieldIsSigned(): void
    {
        foreach (['vnp_SecureHashType', 'vnp_SecureHashX'] as $field) {
            $signedWithIt = $this->signed([$field => 'HMACSHA512']);
            $this->assertSame('ref001', $this->gateway()->verifyNotification($signedWithIt, [], '')->merchantRef);
            try {
                $this->gateway()->verifyNotification($this->signed([]) + [$field => 'HMACSHA512'], [], '');
                $this->fail($field . ' thêm sau khi ký phải bị từ chối');
            } catch (InvalidSignature) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSignatureIsCheckedBeforeAnyField(): void
    {
        $query = ['vnp_TmnCode' => 'OTHERTMN', 'vnp_Amount' => 'x', 'vnp_SecureHash' => str_repeat('0', 128)];

        $this->expectException(InvalidSignature::class);
        $this->expectExceptionMessage('Chữ ký VNPay không khớp.');
        $this->gateway()->verifyNotification($query, [], '');
    }

    /** @return array<string,array{0:bool,1:string,2:string}> */
    public static function acknowledgements(): array
    {
        return [
            'confirmed' => [true, ApplyOutcome::CONFIRMED, '00'],
            'failed' => [true, ApplyOutcome::FAILED, '00'],
            'late' => [true, ApplyOutcome::LATE_CAPTURE, '00'],
            'duplicate' => [true, ApplyOutcome::DUPLICATE_CAPTURE, '00'],
            'unknown' => [true, ApplyOutcome::UNKNOWN_OUTCOME, '00'],
            'ignored' => [true, ApplyOutcome::IGNORED, '00'],
            'replayed' => [true, ApplyOutcome::REPLAYED, '02'],
            'lệch tiền' => [true, ApplyOutcome::AMOUNT_MISMATCH, '04'],
            'chữ ký' => [false, 'invalid', '97'],
            'không thấy' => [false, 'not_found', '01'],
            'lỗi' => [false, 'error', '99'],
        ];
    }

    #[DataProvider('acknowledgements')]
    public function testAcknowledgeCodes(bool $accepted, string $reason, string $code): void
    {
        $ack = $this->gateway()->acknowledge(new NotificationOutcome($accepted, $reason));

        $this->assertSame(200, $ack->statusCode);
        $this->assertSame('application/json', $ack->headers['Content-Type']);
        $body = json_decode($ack->body, true, 2, JSON_THROW_ON_ERROR);
        $this->assertSame(['RspCode', 'Message'], array_keys($body));
        $this->assertSame($code, $body['RspCode']);
        $this->assertNotSame('', $body['Message']);
    }

    /** D5: VNPay chặn hỏi lại cùng giao dịch trong 5 phút (bảng mã lỗi, mã 94). */
    public function testPacesQueriesSlowly(): void
    {
        $this->assertSame([180, 300], [$this->gateway()->firstQueryDelaySeconds(), $this->gateway()->requeryDelaySeconds()]);
    }

    public function testQueryThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->gateway()->query(new PaymentQuery('ref001', 'vnpay', 'TESTTMN1', null));
    }

    private function gateway(string $returnBaseUrl = 'http://localhost:8080'): VnpayGateway
    {
        $vectors = self::vectors();

        return new VnpayGateway($vectors['tmn_code'], $vectors['secret'], $returnBaseUrl);
    }

    /** @param array<string,mixed> $input */
    private function request(array $input): PaymentRequest
    {
        return new PaymentRequest(
            7,
            $input['merchantRef'],
            $input['amountVnd'],
            'Thanh toán đơn có dấu',
            $input['bookingCode'],
            $input['createdAtUtc'],
            $input['expiresAtUtc'],
            $input['clientIp']
        );
    }

    /** @param array<string,mixed> $override @return array<string,mixed> */
    private function signed(array $override): array
    {
        $fields = array_filter(
            $override + self::vectors()['notification'][0]['query'],
            static fn (mixed $value): bool => $value !== null
        );
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = urlencode($key) . '=' . urlencode($value);
        }

        return $fields + ['vnp_SecureHash' => hash_hmac('sha512', implode('&', $pairs), self::vectors()['secret'])];
    }

    /** @return array<string,mixed> */
    private static function vectors(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/Support/Fixtures/vnpay/golden-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }
}
