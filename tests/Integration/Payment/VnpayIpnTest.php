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
use App\Http\Middleware\HideGatewayReturnQuery;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentQueries;
use App\Services\Payment\PaymentService;
use App\Services\Payment\VnpayGateway;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\DispatchesHttp;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\TestDatabase as Database;
use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request as HttpRequest;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response as HttpFoundationResponse;

/**
 * IPN VNPay (M3a) qua route thật và DB verify: chữ ký ký lại trong test bằng secret test, ACK chỉ sau commit.
 *
 * @group integration
 */
final class VnpayIpnTest extends TestCase
{
    use BookingFixtureTrait;
    use DispatchesHttp {
        bootLegacyApp as private bootBaseLegacyApp;
    }

    private const PATH = '/api/payments/vnpay/ipn';
    private const SECRET = 'ipn-vnpay-secret';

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
            'enabled_providers' => ['fake', 'vnpay'],
            'fake' => ['secret' => 'ipn-fake-secret'],
            'vnpay' => ['tmn_code' => 'TESTTMN1', 'hash_secret' => self::SECRET, 'return_base_url' => 'http://localhost:8080'],
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->orphanRefs as $ref) {
            $this->pdo->prepare('DELETE FROM payment_notifications WHERE merchant_ref = ? AND transaction_id IS NULL')
                ->execute([$ref]);
        }
        $this->tearDownHoldFixture('VnpayIpnTest');
    }

    public function testIpnRouteOpensNoSession(): void
    {
        [, , $row] = $this->attempt();
        $query = $this->signed($row);
        $sessions = $this->countRows('sessions');

        foreach (['GET', 'HEAD'] as $method) {
            $this->config['payment']['enabled_providers'] = ['fake'];
            $this->dispatch(Request::forTest($method, self::PATH, query: $query));
        }
        $this->config['payment']['enabled_providers'] = ['fake', 'vnpay'];
        $this->assertAck($this->dispatch($this->ipn($query)), '00');

        $this->assertSame($sessions, $this->countRows('sessions'));
    }

    public function testSuccessConfirmsIssuesTicketsAndQueuesOneMail(): void
    {
        [, $booking, $row] = $this->attempt();
        $query = $this->signed($row);

        $response = $this->dispatch($this->ipn($query));

        $this->assertAck($response, '00');
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
        $attempt = $this->attemptById((int) $row['id']);
        $this->assertSame(
            ['succeeded', (int) $row['amount_vnd'], $query['vnp_TransactionNo'], '2026-11-29 12:32:10.000000'],
            [$attempt['status'], (int) $attempt['captured_amount_vnd'], $attempt['gateway_transaction_id'], $attempt['provider_paid_at']]
        );
        $this->assertSame(1, $this->countRows('tickets'));
        $this->assertSame(1, $this->countRows('jobs'));
        $notification = $this->notifications((int) $row['id'])[0];
        $this->assertSame(['vnpay', 'ipn', 'confirmed'], [$notification['provider'], $notification['source'], $notification['result_code']]);
        $this->assertStringNotContainsString($query['vnp_SecureHash'], (string) $notification['safe_payload']);
    }

    public function testRepeatedIpnReturns02WithoutNewTicketOrMail(): void
    {
        [, , $row] = $this->attempt();
        $request = $this->ipn($this->signed($row));
        $this->assertAck($this->dispatch($request), '00');
        $after = $this->databaseState();

        $this->assertAck($this->dispatch($request), '02');

        $this->assertSame($after, $this->databaseState());
    }

    public function testUntrustedNotificationReturns97AndWritesNothing(): void
    {
        [, , $row] = $this->attempt();
        $good = $this->signed($row);
        $before = $this->databaseState();
        $cases = [
            'sai chữ ký' => ['vnp_SecureHash' => str_repeat('0', 128)] + $good,
            'sửa tiền sau khi ký' => ['vnp_Amount' => '100'] + $good,
            'tmn lạ' => $this->signed($row, ['vnp_TmnCode' => 'OTHERTMN']),
            'mảng' => ['vnp_BankCode' => ['NCB']] + $good,
            'rỗng' => [],
            'query quá dài' => $good + ['filler' => str_repeat('x', 8192)],
        ];
        foreach ($cases as $name => $query) {
            $this->assertAck($this->dispatch($this->ipn($query)), '97', $name);
        }
        $this->assertSame($before, $this->databaseState());
    }

    public function testUnknownRefAndFakeAttemptRefReturn01(): void
    {
        [$session, $booking] = $this->fixture();
        $fake = $this->startRow($session, $booking, 'fake');
        $unknown = bin2hex(random_bytes(24));
        $this->orphanRefs = [$unknown, $fake['merchant_ref']];

        $this->assertAck($this->dispatch($this->ipn($this->signed(['merchant_ref' => $unknown] + $fake))), '01');
        $this->assertAck($this->dispatch($this->ipn($this->signed($fake))), '01');

        $this->assertSame('pending', $this->attemptById((int) $fake['id'])['status']);
        $this->assertSame('pending_payment', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame(0, $this->countRows('tickets'));
    }

    public function testAmountMismatchReturns04ThenReplays02(): void
    {
        [, $booking, $row] = $this->attempt();
        $request = $this->ipn($this->signed($row, ['vnp_Amount' => (string) (((int) $row['amount_vnd'] + 1000) * 100)]));

        $this->assertAck($this->dispatch($request), '04');
        $this->assertSame([['amount_mismatch', 'amount_mismatch']], $this->reviews((int) $row['id']));
        $this->assertSame('cancelled', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame(0, $this->countRows('tickets'));
        $this->assertAck($this->dispatch($request), '02');
        $this->assertSame(1, $this->countRows('refunds'));
    }

    #[DataProvider('uncapturedResults')]
    public function testUncapturedResultWithWrongAmountReturns04AndKeepsAttempt(string $responseCode, string $status): void
    {
        [$session, $booking, $row] = $this->attempt();
        $request = $this->ipn($this->signed($row, [
            'vnp_Amount' => (string) (((int) $row['amount_vnd'] + 1000) * 100),
            'vnp_ResponseCode' => $responseCode,
            'vnp_TransactionStatus' => $status,
        ]));
        $seats = $this->seatState($booking['code']);

        $this->assertAck($this->dispatch($request), '04');

        $attempt = $this->attemptById((int) $row['id']);
        $this->assertSame(
            ['pending', null, 'manual_review'],
            [$attempt['status'], $attempt['captured_amount_vnd'], $attempt['reconciliation_state']]
        );
        $this->assertSame(
            [['amount_mismatch', 'amount_mismatch_without_capture']],
            $this->reviews((int) $row['id'])
        );
        $this->assertSame('pending_payment', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame($seats, $this->seatState($booking['code']));
        $this->assertSame(0, $this->countRows('refunds'));
        $this->assertNull($this->service()->replayAttempt(null, $session['id'], (int) $row['id'])['redirectUrl']);
        $this->assertAck($this->dispatch($request), '02');
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function uncapturedResults(): array
    {
        return ['thất bại' => ['24', '02'], 'nghi ngờ' => ['07', '07']];
    }

    public function testWrongAmountOnClosedAttemptStillBlocksNewAttempt(): void
    {
        [$session, $booking, $row] = $this->attempt();
        $cancel = ['vnp_ResponseCode' => '24', 'vnp_TransactionStatus' => '02', 'vnp_TransactionNo' => '0'];
        $this->assertAck($this->dispatch($this->ipn($this->signed($row, $cancel))), '00');
        $this->assertAck($this->dispatch($this->ipn($this->signed($row, [
            'vnp_Amount' => '100', 'vnp_ResponseCode' => '07',
        ]))), '04');

        $this->expectException(PaymentException::class);
        $this->service()->startAttempt($booking['code'], 'vnpay', null, $session['id']);
    }

    public function testReturnMiddlewareDropsGatewayParametersFromRequest(): void
    {
        $request = HttpRequest::create(
            '/payments/return?provider=vnpay&code=abc&vnp_SecureHash=deadbeef&vnp_TxnRef=ref'
        );

        (new HideGatewayReturnQuery())->handle($request, static fn (): HttpFoundationResponse => new HttpFoundationResponse());

        $this->assertSame(['provider' => 'vnpay', 'code' => 'abc'], $request->all());
        $this->assertSame('http://localhost/payments/return?code=abc&provider=vnpay', $request->fullUrl());
    }

    public function testCancelledAttemptsWithZeroTransactionNoCanBeRetried(): void
    {
        [$session, $booking, $first] = $this->attempt();
        $cancel = ['vnp_ResponseCode' => '24', 'vnp_TransactionStatus' => '02', 'vnp_TransactionNo' => '0'];
        $this->assertAck($this->dispatch($this->ipn($this->signed($first, $cancel))), '00');

        $second = $this->startRow($session, $booking);
        $this->assertAck($this->dispatch($this->ipn($this->signed($second, $cancel))), '00');

        foreach ([$first, $second] as $row) {
            $attempt = $this->attemptById((int) $row['id']);
            $this->assertSame(['failed', null], [$attempt['status'], $attempt['gateway_transaction_id']]);
        }
        $this->assertSame('pending_payment', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame('pending', $this->startRow($session, $booking)['status']);
    }

    public function testCaptureAfterFailureConfirmsAndSecondCaptureNeedsReview(): void
    {
        [$session, $booking, $first] = $this->attempt();
        $this->assertAck($this->dispatch($this->ipn($this->signed($first, [
            'vnp_ResponseCode' => '24', 'vnp_TransactionStatus' => '02', 'vnp_TransactionNo' => '0',
        ]))), '00');
        $second = $this->startRow($session, $booking);
        $this->assertAck($this->dispatch($this->ipn($this->signed($second))), '00');
        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);

        // Lượt đầu (đã đóng) sau đó vẫn thu được tiền: ghi capture và yêu cầu hoàn.
        $this->assertAck($this->dispatch($this->ipn($this->signed($first))), '00');

        $this->assertSame('succeeded', $this->attemptById((int) $first['id'])['status']);
        $this->assertSame([['duplicate_capture', 'duplicate_capture']], $this->reviews((int) $first['id']));
        $this->assertSame(1, $this->countRows('tickets'));
        $this->assertSame(1, $this->countRows('refunds'));
    }

    public function testCaptureAfterDeadlineIsLateCapture(): void
    {
        [, $booking, $row] = $this->attempt();
        $this->forceBookingExpired($booking['code']);

        $this->assertAck($this->dispatch($this->ipn($this->signed($row))), '00');

        $this->assertSame('expired', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame([['late_capture', 'late_capture']], $this->reviews((int) $row['id']));
        $this->assertSame(0, $this->countRows('tickets'));
    }

    public function testSuspectResultKeepsBookingAndBlocksNewAttempt(): void
    {
        [$session, $booking, $row] = $this->attempt();
        $request = $this->ipn($this->signed($row, ['vnp_ResponseCode' => '07', 'vnp_TransactionStatus' => '00']));
        $seats = $this->seatState($booking['code']);

        $this->assertAck($this->dispatch($request), '00');

        $attempt = $this->attemptById((int) $row['id']);
        $this->assertSame(
            ['pending', null, 'manual_review'],
            [$attempt['status'], $attempt['captured_amount_vnd'], $attempt['reconciliation_state']]
        );
        $this->assertSame([['unknown_outcome', 'provider_suspect']], $this->reviews((int) $row['id']));
        $this->assertSame('pending_payment', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame($seats, $this->seatState($booking['code']));
        $this->assertSame(0, $this->countRows('tickets'));
        $this->assertSame(0, $this->countRows('refunds'));
        $this->assertAck($this->dispatch($request), '02');
        $pay = $this->dispatch(Request::forTest(
            'POST',
            '/api/bookings/pay',
            post: ['booking_code' => $booking['code'], 'provider' => 'vnpay'],
            server: ['HTTP_X_CSRF_TOKEN' => $session['csrf']],
            cookies: ['cinema_session' => $session['secret']]
        ));
        $this->assertSame(409, $pay->getStatus(), $pay->getBody());
        $this->assertStringContainsString('attempt_in_progress', $pay->getBody());
    }

    #[DataProvider('suspectAndFailureOrders')]
    public function testUnresolvedSuspicionBlocksNewAttemptInEitherOrder(bool $suspectFirst): void
    {
        [$session, $booking, $row] = $this->attempt();
        $suspect = $this->ipn($this->signed($row, ['vnp_ResponseCode' => '07']));
        $failed = $this->ipn($this->signed($row, [
            'vnp_ResponseCode' => '24', 'vnp_TransactionStatus' => '02', 'vnp_TransactionNo' => '0',
        ]));

        foreach ($suspectFirst ? [$suspect, $failed] : [$failed, $suspect] as $request) {
            $this->assertAck($this->dispatch($request), '00');
        }

        $this->assertSame('failed', $this->attemptById((int) $row['id'])['status']);
        $this->assertSame([['unknown_outcome', 'provider_suspect']], $this->reviews((int) $row['id']));
        foreach (['vnpay', 'fake'] as $provider) {
            try {
                $this->service()->startAttempt($booking['code'], $provider, null, $session['id']);
                $this->fail('Đơn còn khoản thu chưa xác định không được mở lượt mới.');
            } catch (PaymentException $e) {
                $this->assertSame(PaymentException::ATTEMPT_IN_PROGRESS, $e->reason());
            }
        }
        $this->assertSame(1, $this->countRows('payment_transactions'));
    }

    /** @return array<string,array{0:bool}> */
    public static function suspectAndFailureOrders(): array
    {
        return ['nghi ngờ rồi thất bại' => [true], 'thất bại rồi nghi ngờ' => [false]];
    }

    public function testSuspicionWithholdsPaymentUrlOfAnyAttempt(): void
    {
        [$session, $booking, $first] = $this->attempt();
        $this->assertAck($this->dispatch($this->ipn($this->signed($first, [
            'vnp_ResponseCode' => '24', 'vnp_TransactionStatus' => '02', 'vnp_TransactionNo' => '0',
        ]))), '00');
        $second = $this->startRow($session, $booking);
        $this->assertNotNull($this->service()->replayAttempt(null, $session['id'], (int) $second['id'])['redirectUrl']);

        $this->assertAck($this->dispatch($this->ipn($this->signed($first, ['vnp_ResponseCode' => '07']))), '00');

        $replayed = $this->service()->replayAttempt(null, $session['id'], (int) $second['id']);
        $this->assertSame(['pending', null], [$replayed['status'], $replayed['redirectUrl']]);
    }

    public function testSuspicionDuringCreateWithholdsUrl(): void
    {
        [$session, $booking] = $this->fixture();
        $gateway = $this->gatewayDouble(function (PaymentRequest $request): void {
            $query = $this->signed(
                ['merchant_ref' => $request->merchantRef, 'amount_vnd' => $request->amountVnd],
                ['vnp_ResponseCode' => '07']
            );
            $adapter = $this->registry()->forProvider('vnpay');
            $this->service()->applyVerified('vnpay', $adapter->verifyNotification($query, [], ''), '', 'ipn');
        });

        $view = $this->service(['vnpay' => $gateway])->startAttempt($booking['code'], 'vnpay', null, $session['id']);

        $this->assertSame(['pending', null], [$view['status'], $view['redirectUrl']]);
        $row = $this->pdo->query(
            'SELECT reconciliation_state FROM payment_transactions ORDER BY id DESC LIMIT 1'
        )->fetchColumn();
        $this->assertSame('manual_review', $row);
    }

    public function testClosingQuarantinedAttemptKeepsManualReview(): void
    {
        [$session, $booking, $row] = $this->attempt();
        $this->assertAck($this->dispatch($this->ipn($this->signed($row, ['vnp_ResponseCode' => '07']))), '00');

        (new BookingService(LaravelConnection::on($this->pdo)))->cancelPending(null, $session['id'], $booking['code']);

        $attempt = $this->attemptById((int) $row['id']);
        $this->assertSame(
            ['expired', 'manual_review', null],
            [$attempt['status'], $attempt['reconciliation_state'], $attempt['next_reconcile_at']]
        );
    }

    public function testSuccessAfterSuspectStillConfirms(): void
    {
        [, $booking, $row] = $this->attempt();
        $this->assertAck($this->dispatch($this->ipn($this->signed($row, ['vnp_ResponseCode' => '07']))), '00');

        $this->assertAck($this->dispatch($this->ipn($this->signed($row))), '00');

        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame(1, $this->countRows('tickets'));
    }

    public function testReusedGatewayTransactionKeepsAuditAndFlagsReview(): void
    {
        [, , $first] = $this->attempt();
        [, $booking, $second] = $this->attempt();
        $number = ['vnp_TransactionNo' => (string) random_int(10_000_000, 99_999_999)];
        $this->assertAck($this->dispatch($this->ipn($this->signed($first, $number))), '00');
        $request = $this->ipn($this->signed($second, $number));
        $seats = $this->seatState($booking['code']);

        $this->assertAck($this->dispatch($request), '00');

        $attempt = $this->attemptById((int) $second['id']);
        $this->assertSame(
            ['pending', null, null, 'manual_review'],
            [$attempt['status'], $attempt['captured_amount_vnd'], $attempt['gateway_transaction_id'], $attempt['reconciliation_state']]
        );
        $this->assertSame([['unknown_outcome', 'gateway_transaction_reused']], $this->reviews((int) $second['id']));
        $this->assertSame('unknown_outcome', $this->notifications((int) $second['id'])[0]['result_code']);
        $this->assertSame('pending_payment', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame($seats, $this->seatState($booking['code']));
        $this->assertSame(1, $this->countRows('tickets'));
        $this->assertAck($this->dispatch($request), '02');
    }

    public function testIpnBeforeCreateResponseConfirms(): void
    {
        [$session, $booking] = $this->fixture();
        $early = null;
        $gateway = $this->gatewayDouble(function (PaymentRequest $request) use (&$early): void {
            $adapter = $this->registry()->forProvider('vnpay');
            $query = $this->signed(['merchant_ref' => $request->merchantRef, 'amount_vnd' => $request->amountVnd]);
            $early = $this->service()->applyVerified('vnpay', $adapter->verifyNotification($query, [], ''), '', 'ipn')->outcome;
        });

        $view = $this->service(['vnpay' => $gateway])->startAttempt($booking['code'], 'vnpay', null, $session['id']);

        $this->assertSame('confirmed', $early);
        $this->assertSame('succeeded', $view['status']);
        $this->assertNull($view['redirectUrl']);
        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
    }

    /** M8a D7: thông báo bị từ chối đếm theo IP và cổng; thông báo đúng chữ ký vẫn được xử lý. */
    public function testRejectedIpnIsLimitedPerIpButSignedIpnStillConfirms(): void
    {
        [, $booking, $row] = $this->attempt();
        $good = $this->signed($row);
        $forged = ['vnp_SecureHash' => str_repeat('0', 128)] + $good;
        $config = ['cinema.app.rate_limit.ipn_rejected.per_ip' => 2];
        $from = fn (array $query, string $ip): Response
            => $this->dispatch(Request::forTest('GET', self::PATH, query: $query, server: ['REMOTE_ADDR' => $ip]), config: $config);

        $this->assertAck($from($forged, '192.0.2.61'), '97');
        $this->assertAck($from($good + ['filler' => str_repeat('x', 8192)], '192.0.2.61'), '97');
        $blocked = $from($forged, '192.0.2.61');
        $this->assertSame(429, $blocked->getStatus(), $blocked->getBody());
        $this->assertNotSame('', (string) ($blocked->getHeaders()['Retry-After'] ?? ''));
        $this->assertAck($from($forged, '192.0.2.62'), '97', 'IP khác có bucket riêng.');
        // Cùng IP, cổng khác: bucket riêng theo cổng.
        $fakeForged = ['merchant_ref' => 'x', 'amount_vnd' => '1', 'result' => 'success', 'sig' => 'bad'];
        $otherGateway = $this->dispatch(new Request('POST', '/api/payments/fake/ipn', postParams: $fakeForged,
            serverParams: ['REMOTE_ADDR' => '192.0.2.61'],
            attributes: ['__rawBody' => http_build_query($fakeForged), '__contentType' => 'application/x-www-form-urlencoded']), config: $config);
        $this->assertSame(400, $otherGateway->getStatus(), $otherGateway->getBody());

        $this->assertAck($from($good, '192.0.2.61'), '00');
        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
    }

    public function testStorageFailureReturns99AndKeepsState(): void
    {
        [, , $row] = $this->attempt();
        $request = $this->ipn($this->signed($row));
        $before = $this->databaseState();
        $fault = $this->faultConnection();
        $fault->failExecute('/from `showtimes`.*for update/s', 2, 1205);

        $this->assertAck($this->dispatch($request, $fault), '99');

        $this->assertSame($before, $this->databaseState());
        $this->assertAck($this->dispatch($request), '00');
    }

    public function testFailureLogCarriesNoSignatureSecretOrReference(): void
    {
        [, , $row] = $this->attempt();
        $query = $this->signed($row);
        $fault = $this->faultConnection();
        $fault->failExecute('/from `showtimes`.*for update/s', 2, 1205);
        $log = (string) tempnam(sys_get_temp_dir(), 'vnpay-ipn-');
        $previous = ini_set('error_log', $log);
        try {
            $this->assertAck($this->dispatch($this->ipn($query), $fault), '99');
            $written = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertStringContainsString('[payments] vnpay ipn failure', $written);
        foreach ([$query['vnp_SecureHash'], self::SECRET, $row['merchant_ref'], 'vnp_'] as $private) {
            $this->assertStringNotContainsString($private, $written);
        }
    }

    public function testLostCommitAcknowledgementReturns99ThenReplays02(): void
    {
        [, , $row] = $this->attempt();
        $request = $this->ipn($this->signed($row));
        $fault = $this->faultConnection();
        $fault->failNextCommit('commit_then_throw');

        $this->assertAck($this->dispatch($request, $fault), '99');
        $this->assertAck($this->dispatch($request), '02');

        $this->assertSame(1, $this->countRows('tickets'));
        $this->assertSame(1, $this->countRows('jobs'));
    }

    public function testMissingEncryptionKeyReturns99WithoutMutation(): void
    {
        [, , $row] = $this->attempt();
        $this->config['app_keys'] = '';
        $before = $this->databaseState();

        $this->assertAck($this->dispatch($this->ipn($this->signed($row))), '99');

        $this->assertSame($before, $this->databaseState());
    }

    public function testDisabledGatewayAndOtherRequestsAreRefused(): void
    {
        [, , $row] = $this->attempt();
        $query = $this->signed($row);
        $before = $this->databaseState();

        foreach (['HEAD', 'POST', 'PUT'] as $method) {
            $response = $this->dispatch(Request::forTest($method, self::PATH, query: $query));
            $this->assertSame(405, $response->getStatus(), $method);
            $this->assertSame('GET', $response->getHeaders()['Allow'] ?? null, $method);
        }
        $slash = $this->dispatch(Request::forTest('GET', self::PATH . '/', query: $query));
        $this->assertSame(404, $slash->getStatus());
        $this->config['payment']['enabled_providers'] = ['fake'];
        foreach (['GET', 'HEAD', 'POST'] as $method) {
            $this->assertSame(404, $this->dispatch(Request::forTest($method, self::PATH, query: $query))->getStatus(), $method);
        }
        $this->assertSame('{"ok":false,"error":"not_found"}', $this->dispatch($this->ipn($query))->getBody());
        $this->assertSame($before, $this->databaseState());
    }

    public function testReturnPageIgnoresGatewayParametersAndWritesNothing(): void
    {
        [$session, $booking, $row] = $this->attempt();
        $signed = $this->signed($row);
        $before = $this->databaseState();

        foreach ([$signed, ['vnp_SecureHash' => str_repeat('0', 128)] + $signed] as $gatewayQuery) {
            $response = $this->dispatch(Request::forTest(
                'GET',
                '/payments/return',
                query: ['provider' => 'vnpay', 'code' => $booking['code']] + $gatewayQuery,
                cookies: ['cinema_session' => $session['secret']]
            ));

            $this->assertSame(200, $response->getStatus(), $response->getBody());
            $this->assertStringContainsString('data-booking-code="' . $booking['code'] . '"', $response->getBody());
            $this->assertStringNotContainsString($gatewayQuery['vnp_SecureHash'], $response->getBody());
            $this->assertSame('no-referrer', $response->getHeaders()['Referrer-Policy'] ?? null);
        }
        $this->assertSame($before, $this->databaseState());
    }

    public function testReturnUrlParametersAreNotStoredInSession(): void
    {
        [$session, $booking, $row] = $this->attempt();
        $signed = $this->signed($row);

        foreach (['/payments/return', '/payments/return/', '/payments/return%2F', '/payments/ret%75rn'] as $path) {
            $this->dispatch(Request::forTest(
                'GET',
                $path,
                query: ['provider' => 'vnpay', 'code' => $booking['code']] + $signed,
                cookies: ['cinema_session' => $session['secret']]
            ));
            $stored = implode(' ', array_map(
                static fn (string $payload): string => (string) base64_decode($payload),
                $this->pdo->query('SELECT payload FROM sessions')->fetchAll(PDO::FETCH_COLUMN)
            ));
            // Đối chứng: phiên đã lưu URL trang, chỉ thiếu tham số của cổng.
            $this->assertStringContainsString('payments', $stored, $path);
            $this->assertStringContainsString($booking['code'], $stored, $path);
            foreach ([$signed['vnp_SecureHash'], $row['merchant_ref'], 'vnp_'] as $private) {
                $this->assertStringNotContainsString($private, $stored, $path);
            }
        }
    }

    public function testIpnConfirmSettlesImmediately(): void
    {
        [, , $row] = $this->attempt();

        $this->assertAck($this->dispatch($this->ipn($this->signed($row))), '00');

        $this->assertReconciliation((int) $row['id'], 'succeeded', 'settled');
        // Trước M3b lượt này còn `pending` và làm lệnh đối soát hỏi lại cổng.
        $this->assertNotContains((int) $row['id'], $this->dueIds());
    }

    #[DataProvider('failedAttemptStates')]
    public function testIpnFailureSettlesImmediately(bool $closeFirst, string $status): void
    {
        [$session, $booking, $row] = $this->attempt();
        if ($closeFirst) {
            (new BookingService(LaravelConnection::on($this->pdo)))->cancelPending(null, $session['id'], $booking['code']);
        }

        $this->assertAck($this->dispatch($this->ipn($this->signed($row, [
            'vnp_ResponseCode' => '24', 'vnp_TransactionStatus' => '02', 'vnp_TransactionNo' => '0',
        ]))), '00');

        $this->assertReconciliation((int) $row['id'], $status, 'settled');
        $this->assertNotContains((int) $row['id'], $this->dueIds());
    }

    public static function failedAttemptStates(): array
    {
        return ['lượt đang mở' => [false, 'failed'], 'lượt đã đóng cùng đơn' => [true, 'expired']];
    }

    public function testIpnLateCaptureGoesToManualReview(): void
    {
        [$session, $booking, $row] = $this->attempt();
        (new BookingService(LaravelConnection::on($this->pdo)))->cancelPending(null, $session['id'], $booking['code']);

        $this->assertAck($this->dispatch($this->ipn($this->signed($row))), '00');

        $this->assertReconciliation((int) $row['id'], 'succeeded', 'manual_review');
    }

    public function testSuspectThenSuccessStaysManualReview(): void
    {
        [, $booking, $row] = $this->attempt();
        $this->assertAck($this->dispatch($this->ipn($this->signed($row, ['vnp_ResponseCode' => '07']))), '00');

        $this->assertAck($this->dispatch($this->ipn($this->signed($row))), '00');

        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
        $this->assertReconciliation((int) $row['id'], 'succeeded', 'manual_review');
    }

    public function testSuccessWithZeroTransactionNoConfirms(): void
    {
        [, $booking, $row] = $this->attempt();

        $this->assertAck($this->dispatch($this->ipn($this->signed($row, ['vnp_TransactionNo' => '0']))), '00');

        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
        $this->assertNull($this->attemptById((int) $row['id'])['gateway_transaction_id']);
    }

    private function assertReconciliation(int $attemptId, string $status, string $state): void
    {
        $attempt = $this->attemptById($attemptId);
        $this->assertSame(
            [$status, $state, null, null],
            [$attempt['status'], $attempt['reconciliation_state'], $attempt['next_reconcile_at'], $attempt['reconcile_locked_by']]
        );
    }

    /** @return list<int> */
    private function dueIds(): array
    {
        $connection = LaravelConnection::on($this->pdo);

        return (new PaymentQueries($connection))->dueReconcileIds(
            '2100-01-01 00:00:00.000000',
            20,
            60,
            $this->registry()->queryTargets()
        );
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>,2:array<string,mixed>} phiên, đơn, attempt vnpay */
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
            ->createFromHold($session['id'], null, $hold, ['name' => 'Khách IPN', 'email' => 'ipn@example.com']);

        return [$session, $booking];
    }

    private function startRow(array $session, array $booking, string $provider = 'vnpay'): array
    {
        $view = $this->service()->startAttempt($booking['code'], $provider, null, $session['id']);
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code = ?');
        $statement->execute([$view['paymentCode']]);

        return $statement->fetch();
    }

    /**
     * Tham số IPN như VNPay gửi, ký bằng công thức viết lại trong test.
     *
     * @param array<string,mixed> $row cần `merchant_ref`, `amount_vnd`
     * @param array<string,string> $override
     * @return array<string,string>
     */
    private function signed(array $row, array $override = []): array
    {
        $fields = $override + [
            'vnp_Amount' => (string) ((int) $row['amount_vnd'] * 100),
            'vnp_BankCode' => 'NCB',
            'vnp_CardType' => 'ATM',
            'vnp_OrderInfo' => 'Thanh toan don ' . $row['merchant_ref'],
            'vnp_PayDate' => '20261129193210',
            'vnp_ResponseCode' => '00',
            'vnp_TmnCode' => 'TESTTMN1',
            'vnp_TransactionNo' => (string) (crc32((string) $row['merchant_ref']) + 1),
            'vnp_TransactionStatus' => '00',
            'vnp_TxnRef' => (string) $row['merchant_ref'],
        ];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = urlencode($key) . '=' . urlencode($value);
        }

        return $fields + ['vnp_SecureHash' => hash_hmac('sha512', implode('&', $pairs), self::SECRET)];
    }

    private function ipn(array $query): Request
    {
        return Request::forTest('GET', self::PATH, query: $query);
    }

    /** @param array<string,mixed> $config ghi đè cấu hình Laravel sau khi app boot */
    private function dispatch(Request $request, ?PDO $pdo = null, array $config = []): Response
    {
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
            'CINEMA_VNPAY_TMN_CODE' => $this->config['payment']['vnpay']['tmn_code'],
            'CINEMA_VNPAY_HASH_SECRET' => self::SECRET,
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

    private function assertAck(Response $response, string $code, string $message = ''): void
    {
        $this->assertSame(200, $response->getStatus(), $message . ' ' . $response->getBody());
        $this->assertSame('application/json', $response->getHeaders()['Content-Type'] ?? null, $message);
        $this->assertSame($code, json_decode($response->getBody(), true, 2, JSON_THROW_ON_ERROR)['RspCode'], $message);
    }

    /** @param array<string,PaymentGateway> $overrides */
    private function registry(array $overrides = []): PaymentGatewayRegistry
    {
        return PaymentGatewayRegistry::fromConfig($this->config['payment'], 'test', $overrides);
    }

    /** @param array<string,PaymentGateway> $overrides */
    private function service(array $overrides = []): PaymentService
    {
        return new PaymentService(
            LaravelConnection::on($this->pdo),
            $this->registry($overrides),
            TokenVault::fromKeySpec($this->config['app_keys'])
        );
    }

    /** Adapter thật, chạy `$duringCreate` trong lúc "đang gọi cổng". */
    private function gatewayDouble(\Closure $duringCreate): PaymentGateway
    {
        $inner = new VnpayGateway('TESTTMN1', self::SECRET, 'http://localhost:8080');

        return new class ($inner, $duringCreate) implements PaymentGateway, RecordsCreateMetadata {
            public function __construct(private readonly VnpayGateway $inner, private readonly \Closure $duringCreate)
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
                ($this->duringCreate)($request);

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

    private function faultConnection(): FaultInjectingPdo
    {
        return new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT')),
            getenv('CINEMA_DB_USER'),
            getenv('CINEMA_DB_PASSWORD')
        );
    }

    private function attemptById(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch();
    }

    /** @return list<array<string,mixed>> */
    private function notifications(int $attemptId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_notifications WHERE transaction_id = ? ORDER BY id');
        $statement->execute([$attemptId]);

        return $statement->fetchAll();
    }

    /** @return list<array{0:string,1:string}> lý do và ghi chú; refund gắn thêm hậu tố nên chỉ lấy phần đầu */
    private function reviews(int $attemptId): array
    {
        $statement = $this->pdo->prepare('SELECT reason, notes FROM payment_reviews WHERE transaction_id = ? ORDER BY id');
        $statement->execute([$attemptId]);

        return array_map(
            static fn (array $row): array => [$row['reason'], $row['notes']],
            $statement->fetchAll()
        );
    }

    /** @return list<array<string,mixed>> */
    private function seatState(string $bookingCode): array
    {
        $statement = $this->pdo->prepare(
            'SELECT s.seat_id, s.status, s.booking_id FROM showtime_seats s
             JOIN bookings b ON b.showtime_id = s.showtime_id WHERE b.public_code = ? ORDER BY s.seat_id'
        );
        $statement->execute([$bookingCode]);

        return $statement->fetchAll();
    }

    private function countRows(string $table): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }
}
