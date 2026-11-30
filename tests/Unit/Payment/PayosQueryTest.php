<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment;

use App\Contracts\Payment\CancelsPaymentLink;
use App\Contracts\Payment\PacesQueries;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\QueryFailed;
use App\Services\Payment\PayosGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tra cứu payOS (M4): HTTP giả theo hình dạng response thật đo ngày 29/11/2026, dữ liệu giả, ký bằng công thức viết
 * lại trong test.
 */
final class PayosQueryTest extends TestCase
{
    private const KEY = 'payos-query-checksum';
    private const REF = '9000000038363682';

    /** @return array<string,array{0:string,1:int,2:int,3:string,4:?int,5:?int}> */
    public static function classifications(): array
    {
        // trạng thái, amount của link, amountPaid ⇒ trạng thái chuẩn hóa, tiền thu, tiền quan sát
        return [
            'trả đủ' => ['PAID', 2000, 2000, 'captured', 2000, null],
            'PAID thiếu tiền' => ['PAID', 2000, 1000, 'suspect', null, 1000],
            'PAID thừa tiền' => ['PAID', 2000, 3000, 'suspect', null, 3000],
            'PAID không tiền' => ['PAID', 2000, 0, 'suspect', null, null],
            'link khác số tiền, đã trả đủ link' => ['PAID', 3000, 3000, 'suspect', null, 3000],
            'link khác số tiền, chưa trả' => ['PENDING', 3000, 0, 'suspect', null, 3000],
            'đang chờ' => ['PENDING', 2000, 0, 'pending', null, null],
            'đang xử lý' => ['PROCESSING', 2000, 0, 'pending', null, null],
            'chờ nhưng có tiền' => ['PENDING', 2000, 500, 'suspect', null, 500],
            'trả thiếu' => ['UNDERPAID', 2000, 500, 'suspect', null, 500],
            'trả thiếu không tiền' => ['UNDERPAID', 2000, 0, 'suspect', null, null],
            'hủy' => ['CANCELLED', 2000, 0, 'failed', null, null],
            'hết hạn' => ['EXPIRED', 2000, 0, 'failed', null, null],
            'lỗi' => ['FAILED', 2000, 0, 'failed', null, null],
            'hủy nhưng có tiền' => ['CANCELLED', 2000, 2000, 'suspect', null, 2000],
            'hết hạn nhưng có tiền' => ['EXPIRED', 2000, 100, 'suspect', null, 100],
            'trạng thái lạ' => ['REFUNDED', 2000, 0, 'suspect', null, null],
        ];
    }

    #[DataProvider('classifications')]
    public function testClassification(
        string $status,
        int $amount,
        int $paid,
        string $expected,
        ?int $captured,
        ?int $observed
    ): void {
        $result = $this->query($this->found([
            'status' => $status, 'amount' => $amount, 'amountPaid' => $paid, 'amountRemaining' => max(0, $amount - $paid),
        ]));

        $this->assertSame(
            [$expected, $captured, $observed],
            [$result->status, $result->capturedAmountVnd, $result->observedAmountVnd]
        );
        $this->assertSame(['payos_code' => '00', 'payos_status' => $status], $result->rawSafe);
    }

    public function testSingleTransactionGivesReferenceAndTime(): void
    {
        $result = $this->query($this->found(['transactions' => [$this->transaction()]]));

        $this->assertSame(
            ['captured', 'FT26334000000001', '2026-11-29 15:44:18.000000'],
            [$result->status, $result->gatewayTransactionId, $result->providerPaidAt]
        );
        // Không có gì về người chuyển được đưa ra khỏi adapter.
        $this->assertSame(['payos_code' => '00', 'payos_status' => 'PAID'], $result->rawSafe);
    }

    public function testManyTransactionsGiveNullReference(): void
    {
        $result = $this->query($this->found(['transactions' => [
            ['amount' => 1000] + $this->transaction(), ['amount' => 1000, 'reference' => 'FT2'] + $this->transaction(),
        ]]));

        $this->assertSame(['captured', null, null], [$result->status, $result->gatewayTransactionId, $result->providerPaidAt]);
    }

    public function testUnstorableReferenceAndTimeBecomeNull(): void
    {
        $result = $this->query($this->found([
            'transactions' => [['reference' => 'có dấu', 'transactionDateTime' => '2026-11-29 22:44:18'] + $this->transaction()],
        ]));

        $this->assertSame(['captured', null, null], [$result->status, $result->gatewayTransactionId, $result->providerPaidAt]);
    }

    public function testUnknownCodeIsNotFoundOnlyWithoutData(): void
    {
        $result = $this->query(['code' => '101', 'desc' => 'Mã thanh toán không tồn tại']);

        $this->assertSame(['not_found', ['payos_code' => '101']], [$result->status, $result->rawSafe]);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function untrustedResponses(): array
    {
        return [
            'mã lỗi khác' => ['code20', 'api_20'],
            '101 kèm dữ liệu' => ['data101', 'api_101'],
            'thiếu code' => ['nocode', 'format'],
            'thiếu data' => ['nodata', 'signature'],
            'chữ ký sai' => ['signature', 'signature'],
            'đơn khác' => ['ordercode', 'format'],
            'amount chuỗi' => ['amount', 'format'],
            'amountPaid âm' => ['paid', 'format'],
            'trạng thái không phải chuỗi' => ['status', 'format'],
            'trạng thái ký tự lạ' => ['statuschars', 'format'],
            'thiếu transactions' => ['notransactions', 'format'],
        ];
    }

    #[DataProvider('untrustedResponses')]
    public function testUntrustedResponseThrows(string $case, string $reason): void
    {
        $good = $this->found();
        $body = match ($case) {
            'code20' => ['code' => '20', 'desc' => 'x'],
            'data101' => ['code' => '101'] + $good,
            'nocode' => ['desc' => 'x'],
            'nodata' => ['code' => '00'],
            'signature' => ['signature' => str_repeat('0', 64)] + $good,
            'ordercode' => $this->found(['orderCode' => 5]),
            'amount' => $this->found(['amount' => '2000']),
            'paid' => $this->found(['amountPaid' => -1]),
            'status' => $this->found(['status' => 1]),
            'statuschars' => $this->found(['status' => 'PAID!']),
            'notransactions' => $this->found(['transactions' => null]),
        };

        $this->assertFailsWith($reason, fn () => $this->query($body));
    }

    public function testQueryGetsWithHeadersTimeoutsNoRedirect(): void
    {
        $seen = [];
        $body = $this->found();
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(function (Request $request, array $options) use (&$seen, $http, $body) {
            $seen[] = [$request, $options];

            return $http->response($body);
        });

        $this->gateway($http)->query($this->paymentQuery());

        $this->assertCount(1, $seen);
        [$request, $options] = $seen[0];
        $this->assertSame(
            ['GET', 'https://api-merchant.payos.vn/v2/payment-requests/' . self::REF],
            [$request->method(), $request->url()]
        );
        $this->assertSame(['unit-client'], $request->header('x-client-id'));
        $this->assertSame(['unit-api-key'], $request->header('x-api-key'));
        $this->assertSame(['cinema-booking'], $request->header('User-Agent'));
        $this->assertSame([4, 2, false], [$options['timeout'], $options['connect_timeout'], $options['allow_redirects']]);
    }

    /** @return array<string,array{0:int,1:string,2:string}> */
    public static function httpFailures(): array
    {
        return [
            'quá nhiều request' => [429, '', 'http_429'],
            'lỗi máy chủ' => [500, '{}', 'http_500'],
            'không phải JSON' => [200, '<html>', 'format'],
        ];
    }

    #[DataProvider('httpFailures')]
    public function testHttpFailureThrowsOnce(int $status, string $body, string $reason): void
    {
        $calls = 0;
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(function () use (&$calls, $http, $status, $body) {
            $calls++;

            return $http->response($body, $status);
        });

        $this->assertFailsWith($reason, fn () => $this->gateway($http)->query($this->paymentQuery()));
        $this->assertSame(1, $calls);
    }

    public function testTransportFailureCarriesNoRequestDetails(): void
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(static function (): never {
            throw new ConnectionException('x-api-key unit-api-key');
        });

        try {
            $this->gateway($http)->query($this->paymentQuery());
            $this->fail('Lỗi mạng phải ném.');
        } catch (QueryFailed $e) {
            $this->assertSame('transport', $e->reason);
            $this->assertStringNotContainsString('unit-api-key', (string) $e);
        }
    }

    public function testNonNumericRefIsNeverSent(): void
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(fn () => $this->fail('Không được gọi payOS.'));

        $this->assertFailsWith('format', fn () => $this->gateway($http)->query($this->paymentQuery('../abc')));
    }

    public function testCancelPostsWithHeadersTimeoutsNoRedirect(): void
    {
        $seen = [];
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(function (Request $request, array $options) use (&$seen, $http) {
            $seen[] = [$request, $options];

            // Chữ ký và trạng thái của response không được dùng.
            return $http->response(['code' => '00', 'data' => ['status' => 'PAID'], 'signature' => 'sai']);
        });
        $gateway = $this->gateway($http);

        $this->assertInstanceOf(CancelsPaymentLink::class, $gateway);
        $gateway->cancelPayment($this->paymentQuery());

        $this->assertCount(1, $seen);
        [$request, $options] = $seen[0];
        $this->assertSame(
            ['POST', 'https://api-merchant.payos.vn/v2/payment-requests/' . self::REF . '/cancel'],
            [$request->method(), $request->url()]
        );
        $this->assertSame(['cancellationReason' => 'Booking closed'], $request->data());
        $this->assertSame(['unit-client'], $request->header('x-client-id'));
        $this->assertSame(['unit-api-key'], $request->header('x-api-key'));
        $this->assertSame(['cinema-booking'], $request->header('User-Agent'));
        $this->assertSame([4, 2, false], [$options['timeout'], $options['connect_timeout'], $options['allow_redirects']]);
    }

    /** @return array<string,array{0:int,1:string,2:string}> */
    public static function cancelRefusals(): array
    {
        return [
            'quá nhiều request' => [429, '', 'http_429'],
            'cổng từ chối' => [200, '{"code":"231","desc":"x"}', 'api_231'],
            'mã lạ' => [200, '{"code":"x y"}', 'format'],
            'thiếu code' => [200, '{}', 'format'],
            'không phải JSON' => [200, '<html>', 'format'],
        ];
    }

    #[DataProvider('cancelRefusals')]
    public function testCancelRefusalThrowsOnce(int $status, string $body, string $reason): void
    {
        $calls = 0;
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(function () use (&$calls, $http, $status, $body) {
            $calls++;

            return $http->response($body, $status);
        });

        $this->assertFailsWith($reason, fn () => $this->gateway($http)->cancelPayment($this->paymentQuery()));
        $this->assertSame(1, $calls);
    }

    public function testCancelTransportFailureAndBadRef(): void
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(static function (): never {
            throw new ConnectionException('x-api-key unit-api-key');
        });
        $this->assertFailsWith('transport', fn () => $this->gateway($http)->cancelPayment($this->paymentQuery()));

        $this->assertFailsWith('format', fn () => $this->gateway($http)->cancelPayment($this->paymentQuery('../abc')));
    }

    public function testPacesQueries(): void
    {
        $gateway = $this->gateway(new Factory());

        $this->assertInstanceOf(PacesQueries::class, $gateway);
        $this->assertSame([30, 30], [$gateway->firstQueryDelaySeconds(), $gateway->requeryDelaySeconds()]);
    }

    private function assertFailsWith(string $reason, \Closure $work): void
    {
        try {
            $work();
            $this->fail('Phải ném QueryFailed ' . $reason);
        } catch (QueryFailed $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    /** @param array<string,mixed> $body */
    private function query(array $body): \App\Contracts\Payment\QueryResult
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(static fn () => $http->response($body));

        return $this->gateway($http)->query($this->paymentQuery());
    }

    private function gateway(Factory $http): PayosGateway
    {
        return new PayosGateway('unit-client', 'unit-api-key', self::KEY, 'http://localhost:8080', 10000, $http);
    }

    private function paymentQuery(string $ref = self::REF): PaymentQuery
    {
        return new PaymentQuery($ref, 'payos', 'account', null, 'request', 'v2', null, null, null, 2000);
    }

    /** @return array<string,mixed> */
    private function transaction(): array
    {
        return [
            'reference' => 'FT26334000000001', 'amount' => 2000, 'accountNumber' => '0000', 'description' => 'VE8363682',
            'transactionDateTime' => '2026-11-29T22:44:18+07:00', 'virtualAccountName' => null,
            'virtualAccountNumber' => null, 'counterAccountBankId' => '970000', 'counterAccountBankName' => null,
            'counterAccountName' => 'NGUOI CHUYEN', 'counterAccountNumber' => '9704',
        ];
    }

    /**
     * Response tra cứu ký đúng; mặc định đã trả đủ 2.000đ bằng một giao dịch.
     *
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function found(array $override = []): array
    {
        $data = $override + [
            'id' => 'abc123', 'orderCode' => (int) self::REF, 'amount' => 2000, 'amountPaid' => 2000,
            'amountRemaining' => 0, 'status' => 'PAID', 'createdAt' => '2026-11-29T22:24:46+07:00',
            'transactions' => [$this->transaction()], 'canceledAt' => null, 'cancellationReason' => null,
        ];
        $pairs = $data;
        ksort($pairs);
        $canonical = [];
        foreach ($pairs as $key => $value) {
            if (is_array($value)) {
                $value = json_encode(array_map(static function (array $item): array {
                    ksort($item);

                    return $item;
                }, $value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $canonical[] = $key . '=' . $value;
        }

        return [
            'code' => '00', 'desc' => 'success', 'data' => $data,
            'signature' => hash_hmac('sha256', implode('&', $canonical), self::KEY),
        ];
    }
}
