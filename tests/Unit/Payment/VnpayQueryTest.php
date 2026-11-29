<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment;

use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\QueryFailed;
use App\Contracts\Payment\QueryResult;
use App\Services\Payment\VnpayGateway;
use App\Services\Payment\VnpayQueryDr;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** QueryDR VNPay (M3b): chuỗi ký, kiểm và phân loại response, lời gọi HTTP. Không gọi mạng thật. */
final class VnpayQueryTest extends TestCase
{
    public function testRequestCanonicalMatchesGoldenVector(): void
    {
        $vector = self::vectors()['request'];

        $body = $this->queryDr()->request($this->query(), $vector['requestId'], $this->at($vector['nowUtc']));

        $this->assertSame($vector['signature'], $body['vnp_SecureHash']);
        $this->assertSame(hash_hmac('sha512', $vector['canonical'], self::vectors()['secret']), $body['vnp_SecureHash']);
        $this->assertSame(
            [
                'vnp_RequestId', 'vnp_Version', 'vnp_Command', 'vnp_TmnCode', 'vnp_TxnRef', 'vnp_OrderInfo',
                'vnp_TransactionDate', 'vnp_CreateDate', 'vnp_IpAddr', 'vnp_SecureHash',
            ],
            array_keys($body)
        );
        $this->assertSame(
            ['2.1.0', 'querydr', '20261129193500', '127.0.0.1'],
            [$body['vnp_Version'], $body['vnp_Command'], $body['vnp_CreateDate'], $body['vnp_IpAddr']]
        );
    }

    #[DataProvider('unusableDates')]
    public function testTransactionDateComesFromStoredRaw(?string $raw): void
    {
        $this->assertSame(
            '20261129193000',
            $this->queryDr()->request($this->query(), 'id1', $this->at('2027-01-01 00:00:00.000000'))['vnp_TransactionDate']
        );
        $this->assertFailsWith('metadata', fn () => $this->queryDr()->request($this->query($raw), 'id1', $this->at('2027-01-01 00:00:00.000000')));
    }

    public static function unusableDates(): array
    {
        return ['thiếu' => [null], 'rỗng' => [''], 'sai dạng' => ['2026-11-29 19:30:00']];
    }

    #[DataProvider('goldenResponses')]
    public function testGoldenResponses(array $body, array $expected): void
    {
        $result = $this->interpret($body, $this->query());

        $this->assertSame($expected, [
            $result->status, $result->capturedAmountVnd, $result->observedAmountVnd,
            $result->gatewayTransactionId, $result->providerPaidAt,
        ]);
        $this->assertSame(
            ['vnp_ResponseCode', 'vnp_TransactionStatus', 'vnp_TransactionType', 'vnp_TransactionNo'],
            array_keys($result->rawSafe)
        );
    }

    public static function goldenResponses(): iterable
    {
        foreach (self::vectors()['responses'] as $vector) {
            yield $vector['name'] => [$vector['body'], $vector['expected']];
        }
    }

    #[DataProvider('classification')]
    public function testClassification(string $type, string $status, string $expected): void
    {
        $response = $this->signed(['vnp_TransactionType' => $type, 'vnp_TransactionStatus' => $status]);

        $this->assertSame($expected, $this->interpret($response, $this->query())->status);
    }

    public static function classification(): array
    {
        $cases = [
            'thành công' => ['01', '00', 'captured'],
            'chưa hoàn tất' => ['01', '01', 'pending'],
            'lỗi' => ['01', '02', 'failed'],
        ];
        foreach (['04', '05', '06', '07', '09', '99'] as $status) {
            $cases['nghi ngờ ' . $status] = ['01', $status, 'suspect'];
        }

        return $cases + [
            'hoàn toàn phần' => ['02', '00', 'suspect'],
            'hoàn một phần' => ['03', '02', 'suspect'],
        ];
    }

    /** `02` chỉ là kết luận cuối khi link thanh toán không còn trả được. */
    #[DataProvider('linkExpiries')]
    public function testFailureClosesAttemptOnlyAfterPaymentLinkExpired(?string $expiresAt, string $expected): void
    {
        $response = $this->signed(['vnp_TransactionStatus' => '02', 'vnp_TransactionNo' => '0']);

        $result = $this->interpret($response, $this->query(expiresAt: $expiresAt));

        $this->assertSame([$expected, 75000], [$result->status, $result->observedAmountVnd]);
    }

    public static function linkExpiries(): array
    {
        // Giờ hỏi của vector: 12:35:00.500000.
        return [
            'đã hết hạn' => ['2026-11-29 12:35:00.499999', 'failed'],
            'đúng thời điểm hết hạn' => ['2026-11-29 12:35:00.500000', 'pending'],
            'còn hạn' => ['2026-11-29 12:40:00.000000', 'pending'],
            'không có hạn' => [null, 'pending'],
            'hạn sai dạng' => ['mai', 'pending'],
        ];
    }

    /** Đơn vị `vnp_Amount` chưa đối chiếu được: lệch tiền thì chờ người, không ghi thu và không hoàn. */
    #[DataProvider('unexpectedAmounts')]
    public function testCaptureWithUnexpectedAmountIsOnlySuspect(?int $expected, string $reported, int $observed): void
    {
        $response = $this->signed(['vnp_Amount' => $reported]);

        $result = $this->interpret($response, $this->query(amountVnd: $expected));

        $this->assertSame(
            ['suspect', null, $observed, '00'],
            [$result->status, $result->capturedAmountVnd, $result->observedAmountVnd, $result->rawSafe['vnp_TransactionStatus']]
        );
    }

    public static function unexpectedAmounts(): array
    {
        return [
            'trả về VND không nhân 100' => [75000, '75000', 750],
            'thu nhiều hơn' => [75000, '7600000', 76000],
            'không biết số phải thu' => [null, '7500000', 75000],
        ];
    }

    public function testResponseWithoutCommandFieldIsAccepted(): void
    {
        $fields = self::vectors()['responses'][0]['body'];
        unset($fields['vnp_Command'], $fields['vnp_SecureHash']);
        $data = 'resp001||00|QueryDR Success|TESTTMN1|' . self::vectors()['ref']
            . '|7500000|NCB|20261129193210|14900001|01|00|Thanh toan don ' . self::vectors()['ref'] . '||';
        $response = $fields + ['vnp_SecureHash' => hash_hmac('sha512', $data, self::vectors()['secret'])];

        $this->assertSame('captured', $this->interpret($response, $this->query())->status);
    }

    public function testZeroTransactionNoBecomesNull(): void
    {
        $result = $this->interpret($this->signed(['vnp_TransactionNo' => '0']), $this->query());

        $this->assertSame(['captured', null], [$result->status, $result->gatewayTransactionId]);
    }

    public function testAcceptsUppercaseSignatureAndNumericJsonValues(): void
    {
        $response = $this->signed();
        $response['vnp_SecureHash'] = strtoupper($response['vnp_SecureHash']);
        $response['vnp_Amount'] = (int) $response['vnp_Amount'];

        $this->assertSame(75000, $this->interpret($response, $this->query())->capturedAmountVnd);
    }

    #[DataProvider('untrustedResponses')]
    public function testRejectsBadSignatureWrongRefWrongMerchantBadAmount(array $override, bool $resign, string $reason): void
    {
        $response = $resign ? $this->signed($override) : $override + $this->signed();

        $this->assertFailsWith($reason, fn () => $this->interpret($response, $this->query()));
    }

    public static function untrustedResponses(): array
    {
        return [
            'chữ ký sai' => [['vnp_SecureHash' => str_repeat('0', 128)], false, 'signature'],
            'thiếu chữ ký' => [['vnp_SecureHash' => null], false, 'signature'],
            'sửa tiền sau khi ký' => [['vnp_Amount' => '100'], false, 'signature'],
            'field là mảng' => [['vnp_Amount' => ['7500000']], false, 'format'],
            'ref của lượt khác' => [['vnp_TxnRef' => 'ref0000000000000000000002'], true, 'mismatch'],
            'merchant khác' => [['vnp_TmnCode' => 'OTHERTMN'], true, 'mismatch'],
            'tiền không chia hết 100' => [['vnp_Amount' => '7500050'], true, 'amount'],
            'tiền bằng 0' => [['vnp_Amount' => '0'], true, 'amount'],
            'thiếu tiền' => [['vnp_Amount' => ''], true, 'amount'],
            'thiếu trạng thái' => [['vnp_TransactionStatus' => ''], true, 'format'],
            'thiếu loại' => [['vnp_TransactionType' => ''], true, 'format'],
            'mã giao dịch lạ' => [['vnp_TransactionNo' => 'abc'], true, 'format'],
            'thiếu mã giao dịch' => [['vnp_TransactionNo' => ''], true, 'format'],
            'lệnh khác' => [['vnp_Command' => 'refund'], true, 'mismatch'],
            // Chỉ được bỏ hẳn field; có mặt thì phải đúng.
            'lệnh rỗng' => [['vnp_Command' => ''], true, 'mismatch'],
            'lệnh null' => [['vnp_Command' => null], true, 'mismatch'],
            // Dấu nối trong giá trị làm ranh giới field của chuỗi ký không còn chắc chắn.
            'dấu nối trong giá trị' => [['vnp_OrderInfo' => 'a|b'], true, 'format'],
        ];
    }

    #[DataProvider('unsignedApiCodes')]
    public function testNotFoundAndDuplicateNeedNoSignature(string $code, string $expected): void
    {
        $result = $this->interpret(['vnp_ResponseCode' => $code, 'vnp_Message' => 'x'], $this->query());

        $this->assertSame([$expected, null, null], [$result->status, $result->capturedAmountVnd, $result->observedAmountVnd]);
        // Mã API vẫn được giữ làm bằng chứng đối soát (D11).
        $this->assertSame(['vnp_ResponseCode' => $code], $result->rawSafe);
    }

    public static function unsignedApiCodes(): array
    {
        return ['không thấy giao dịch' => ['91', 'not_found'], 'request trùng' => ['94', 'unknown']];
    }

    #[DataProvider('apiErrors')]
    public function testApiErrorsThrow(array $response, string $reason): void
    {
        $this->assertFailsWith($reason, fn () => $this->interpret($response, $this->query()));
    }

    public static function apiErrors(): array
    {
        return [
            '02' => [['vnp_ResponseCode' => '02'], 'api_02'],
            '03' => [['vnp_ResponseCode' => '03'], 'api_03'],
            '97' => [['vnp_ResponseCode' => '97'], 'api_97'],
            '99 như sandbox 29/11' => [['vnp_ResponseCode' => '99', 'vnp_Message' => 'Unexpected error'], 'api_99'],
            'thiếu mã' => [[], 'format'],
            'mã lạ dạng chữ' => [['vnp_ResponseCode' => 'OK; secret'], 'format'],
        ];
    }

    public function testQueryPostsJsonWithTimeoutsAndNoRedirect(): void
    {
        $seen = [];
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(function (Request $request, array $options) use (&$seen, $http) {
            $seen[] = [$request, $options];

            return $http->response(self::vectors()['responses'][0]['body']);
        });

        $result = $this->gateway($http)->query($this->query());

        $this->assertSame('captured', $result->status);
        $this->assertCount(1, $seen);
        [$request, $options] = $seen[0];
        $this->assertSame(
            ['POST', 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction'],
            [$request->method(), $request->url()]
        );
        $this->assertTrue($request->isJson());
        $this->assertSame(['cinema-booking'], $request->header('User-Agent'));
        $this->assertSame([4, 2, false], [$options['timeout'], $options['connect_timeout'], $options['allow_redirects']]);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $request['vnp_RequestId']);
        $this->assertSame('20261129193500', $request['vnp_CreateDate']);
    }

    #[DataProvider('httpFailures')]
    public function testHttpFailureThrows(int $status, string $body, string $reason): void
    {
        $calls = 0;
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(function () use (&$calls, $http, $status, $body) {
            $calls++;

            return $http->response($body, $status);
        });

        $this->assertFailsWith($reason, fn () => $this->gateway($http)->query($this->query()));
        $this->assertSame(1, $calls, 'Không retry: hỏi lại trong 5 phút bị coi là request trùng.');
    }

    public static function httpFailures(): array
    {
        return [
            'WAF chặn' => [403, '<html>403</html>', 'http_403'],
            'lỗi máy chủ' => [500, '{}', 'http_500'],
            'chuyển hướng' => [302, '', 'http_302'],
            'không phải JSON' => [200, '<html>ok</html>', 'format'],
            'JSON không phải object' => [200, '"ok"', 'format'],
        ];
    }

    /** Câu trả lời mô tả lúc cổng được hỏi: hạn xét theo giờ gửi, không theo giờ nhận. */
    public function testLinkExpiryIsJudgedAtTheTimeTheQueryWasSent(): void
    {
        $times = [$this->at('2026-11-29 12:39:59.000000'), $this->at('2026-11-29 12:40:03.000000')];
        $http = new Factory();
        $http->preventStrayRequests();
        $response = $this->signed(['vnp_TransactionStatus' => '02', 'vnp_TransactionNo' => '0']);
        $http->fake(static fn () => $http->response($response));
        $gateway = new VnpayGateway(
            self::vectors()['tmn_code'],
            self::vectors()['secret'],
            'http://localhost:8080',
            $http,
            static function () use (&$times): DateTimeImmutable {
                return count($times) > 1 ? array_shift($times) : $times[0];
            }
        );

        $this->assertSame('pending', $gateway->query($this->query(expiresAt: '2026-11-29 12:40:00.000000'))->status);
    }

    public function testTransportErrorCarriesNoRequestData(): void
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(static function (): never {
            throw new ConnectionException('cURL error 28 for secret-url');
        });

        try {
            $this->gateway($http)->query($this->query());
            $this->fail('Lỗi kết nối phải ném.');
        } catch (QueryFailed $e) {
            $this->assertSame(['transport', null], [$e->reason, $e->getPrevious()]);
            $this->assertStringNotContainsString('secret-url', $e->getMessage());
        }
    }

    private function assertFailsWith(string $reason, callable $work): void
    {
        try {
            $work();
            $this->fail('Phải ném QueryFailed ' . $reason);
        } catch (QueryFailed $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    /** Response ký bằng công thức viết lại trong test. @param array<string,string> $override */
    private function signed(array $override = []): array
    {
        $fields = $override + self::vectors()['responses'][0]['body'];
        $data = implode('|', array_map(static fn (string $key): string => (string) ($fields[$key] ?? ''), [
            'vnp_ResponseId', 'vnp_Command', 'vnp_ResponseCode', 'vnp_Message', 'vnp_TmnCode', 'vnp_TxnRef', 'vnp_Amount',
            'vnp_BankCode', 'vnp_PayDate', 'vnp_TransactionNo', 'vnp_TransactionType', 'vnp_TransactionStatus',
            'vnp_OrderInfo', 'vnp_PromotionCode', 'vnp_PromotionAmount',
        ]));

        return ['vnp_SecureHash' => hash_hmac('sha512', $data, self::vectors()['secret'])] + $fields;
    }

    private function interpret(array $response, PaymentQuery $query): QueryResult
    {
        return $this->queryDr()->interpret($response, $query, $this->at(self::vectors()['request']['nowUtc']));
    }

    private function queryDr(): VnpayQueryDr
    {
        return new VnpayQueryDr(self::vectors()['tmn_code'], self::vectors()['secret']);
    }

    private function gateway(Factory $http): VnpayGateway
    {
        $now = $this->at(self::vectors()['request']['nowUtc']);

        return new VnpayGateway(
            self::vectors()['tmn_code'],
            self::vectors()['secret'],
            'http://localhost:8080',
            $http,
            static fn (): DateTimeImmutable => $now
        );
    }

    private function query(
        ?string $raw = '20261129193000',
        ?string $expiresAt = '2026-11-29 12:30:00.000000',
        ?int $amountVnd = 75000
    ): PaymentQuery {
        return new PaymentQuery(
            self::vectors()['ref'], 'vnpay', self::vectors()['tmn_code'], null, null, '2.1.0', null, $raw,
            $expiresAt, $amountVnd
        );
    }

    private function at(string $utc): DateTimeImmutable
    {
        return new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    }

    private static function vectors(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/Support/Fixtures/vnpay/querydr-vectors.json'),
            true,
            16,
            JSON_THROW_ON_ERROR
        );
    }
}
