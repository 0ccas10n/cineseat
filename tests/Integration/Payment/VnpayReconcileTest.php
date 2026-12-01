<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\PacesQueries;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\QueryFailed;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\PaymentGateway;
use App\Database\UtcMySqlConnection;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReconciler;
use App\Services\Payment\PaymentService;
use App\Services\Payment\VnpayGateway;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Đối soát lượt VNPay bằng kết quả query đã chuẩn hóa (M3b): cổng giả đứng thay adapter, pipeline và DB thật.
 *
 * @group integration
 */
final class VnpayReconcileTest extends TestCase
{
    use BookingFixtureTrait;

    private const CONFIG = [
        'enabled_providers' => ['vnpay'],
        'vnpay' => ['tmn_code' => 'TESTTMN1', 'hash_secret' => 'reconcile-secret', 'return_base_url' => 'http://localhost:8080'],
    ];

    private UtcMySqlConnection $database;
    private TokenVault $vault;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->database = LaravelConnection::on($this->pdo);
        $this->vault = TokenVault::fromKeySpec('k1:' . base64_encode(str_repeat('a', 32)));
        $this->lockAndSnapshot();
        $this->assertSame([], $this->baseline['payment_transactions'], 'Fail-closed trước DML: reconciler global không được đụng attempt ngoài fixture.');
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('VnpayReconcileTest');
    }

    public function testQueryRecoversWhenIpnBlocked(): void
    {
        $fx = $this->attempt();

        $run = $this->reconcile(new QueryResult('captured', 75000, [], '14900001', '2026-11-29 08:00:00.000000'));

        $this->assertSame([1, 1, 0], [$run['queried'], $run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['succeeded', 75000, '14900001', 'settled', null],
            [$row['status'], (int) $row['captured_amount_vnd'], $row['gateway_transaction_id'], $row['reconciliation_state'], $row['next_reconcile_at']]
        );
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame(1, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
    }

    public function testQueryCaptureWithoutTransactionNoConfirms(): void
    {
        $fx = $this->attempt();

        $this->reconcile(new QueryResult('captured', 75000, []));

        $row = $this->row($fx['id']);
        $this->assertSame(['succeeded', null, 'settled'], [$row['status'], $row['gateway_transaction_id'], $row['reconciliation_state']]);
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
    }

    public function testQueryFailedUnlocksRetry(): void
    {
        $fx = $this->attempt();

        $this->reconcile(new QueryResult('failed', null, [], null, null, 75000));

        $row = $this->row($fx['id']);
        $this->assertSame(['failed', 'settled'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame('pending', $this->pay($fx)['status']);
    }

    #[DataProvider('undecidedStatuses')]
    public function testQueryPendingAndNotFoundKeepAttemptActive(string $status): void
    {
        $fx = $this->attempt();

        $run = $this->reconcile(new QueryResult($status, null, []));

        $this->assertSame([1, 0], [$run['deferred'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(['pending', 'pending'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame(0, $this->countWhere('payment_reviews', 'transaction_id', $fx['id']));
        // `not_found` và `unknown` tới từ response không đòi chữ ký: audit không được ghi là đã xác thực.
        $this->assertSame($status === 'pending' ? 1 : 0, (int) $this->pdo->query(
            'SELECT signature_valid FROM payment_notifications WHERE transaction_id = ' . $fx['id']
        )->fetchColumn());
        $this->assertPayBlocked($fx);
    }

    public static function undecidedStatuses(): array
    {
        return ['pending' => ['pending'], 'not found' => ['not_found'], 'unknown' => ['unknown']];
    }

    public function testQuerySuspectHoldsForReview(): void
    {
        $fx = $this->attempt();
        $codes = [
            'vnp_ResponseCode' => '00', 'vnp_TransactionStatus' => '07', 'vnp_TransactionType' => '01',
            'vnp_TransactionNo' => '14900002',
        ];

        $run = $this->reconcile(new QueryResult('suspect', null, $codes + [
            'vnp_SecureHash' => 'không-được-lưu', 'vnp_Message' => 'không-được-lưu',
        ], null, null, 75000));

        $this->assertSame([1, 0], [$run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['pending', null, 'manual_review', null],
            [$row['status'], $row['captured_amount_vnd'], $row['reconciliation_state'], $row['next_reconcile_at']]
        );
        $this->assertSame([['unknown_outcome', 'provider_suspect']], $this->reviews($fx['id']));
        $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
        $payload = json_decode((string) $this->pdo->query(
            'SELECT safe_payload FROM payment_notifications WHERE transaction_id = ' . $fx['id']
        )->fetchColumn(), true, 4, JSON_THROW_ON_ERROR);
        $expected = ['status' => 'suspect', 'captured_amount_vnd' => null] + $codes;
        ksort($expected);
        ksort($payload);
        $this->assertSame($expected, $payload);
        $this->assertPayBlocked($fx);
    }

    #[DataProvider('mismatchStatuses')]
    public function testQueryWithWrongAmountRecordsMismatch(string $status): void
    {
        $fx = $this->attempt();

        $this->reconcile(new QueryResult($status, null, [], null, null, 76000));

        $row = $this->row($fx['id']);
        $this->assertSame(['pending', null, 'manual_review'], [$row['status'], $row['captured_amount_vnd'], $row['reconciliation_state']]);
        $this->assertSame([['amount_mismatch', 'amount_mismatch_without_capture']], $this->reviews($fx['id']));
        $this->assertSame(0, $this->countWhere('refunds', 'transaction_id', $fx['id']));
        $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
    }

    public static function mismatchStatuses(): array
    {
        return ['failed' => ['failed'], 'pending' => ['pending'], 'suspect' => ['suspect']];
    }

    public function testQueryAfterExpiryRecordsLateCapture(): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare('UPDATE bookings SET expires_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$fx['booking_id']]);
        $this->assertSame(1, (new BookingService(LaravelConnection::on($this->pdo)))->expireDueBookings($fx['showtimeId']));

        $this->reconcile(new QueryResult('captured', 75000, [], '14900003'));

        $row = $this->row($fx['id']);
        $this->assertSame(['succeeded', 'manual_review'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame([['late_capture', 'late_capture']], $this->reviews($fx['id']));
        $this->assertSame(1, $this->countWhere('refunds', 'transaction_id', $fx['id']));
        $this->assertSame(0, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
    }

    #[DataProvider('ipnOutcomesDuringQuery')]
    public function testCapturedQueryIsNotLostWhenIpnArrivesDuringQuery(string $ipnOutcome): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];

        $run = $this->reconcile(new QueryResult('captured', 75000, [], '14900004'), function () use ($ref, $ipnOutcome): void {
            $ipn = new VerifiedNotification($ref, null, 75000, $ipnOutcome, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
        });

        $this->assertSame([1, 0], [$run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['succeeded', 75000, 'settled', null],
            [$row['status'], (int) $row['captured_amount_vnd'], $row['reconciliation_state'], $row['reconcile_locked_by']]
        );
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame(1, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
        $this->assertSame(2, $this->countWhere('payment_notifications', 'transaction_id', $fx['id']));
    }

    public static function ipnOutcomesDuringQuery(): array
    {
        return ['IPN thất bại' => [VerifiedNotification::FAILED], 'IPN đã thu' => [VerifiedNotification::CAPTURED]];
    }

    public function testFailedIpnDuringQueryIsSettledByThatQuery(): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];

        $this->reconcile(new QueryResult('failed', null, []), function () use ($ref): void {
            $ipn = new VerifiedNotification($ref, null, 75000, VerifiedNotification::FAILED, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
            $this->assertNotNull($this->pdo->query('SELECT reconcile_locked_by FROM payment_transactions')->fetchColumn(),
                'IPN không được xóa lease đang còn hạn.');
        });

        $row = $this->row($fx['id']);
        $this->assertSame(['failed', 'settled', null], [$row['status'], $row['reconciliation_state'], $row['reconcile_locked_by']]);
    }

    #[DataProvider('undecidedStatuses')]
    public function testMismatchedQueryNeverMovesCreatingAttempt(string $status): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare("UPDATE payment_transactions SET status = 'creating', payment_url_ciphertext = NULL,
            created_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 61 SECOND) WHERE id = ?")->execute([$fx['id']]);

        $this->reconcile(new QueryResult($status, null, [], null, null, 76000));

        $row = $this->row($fx['id']);
        $this->assertSame(['creating', 'manual_review'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame([['amount_mismatch', 'amount_mismatch_without_capture']], $this->reviews($fx['id']));
    }

    public function testSuspectWithDifferentProviderCodesIsAuditedAgain(): void
    {
        $fx = $this->attempt();
        $suspect = static fn (string $code): QueryResult => new QueryResult('suspect', null, ['vnp_TransactionStatus' => $code]);

        foreach (['07', '04', '04'] as $code) {
            $this->pdo->prepare("UPDATE payment_transactions SET reconciliation_state = 'pending', next_reconcile_at = NULL
                WHERE id = ?")->execute([$fx['id']]);
            $this->assertSame(0, $this->reconcile($suspect($code))['failed']);
        }

        $this->assertSame(2, $this->countWhere('payment_notifications', 'transaction_id', $fx['id']));
        $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);
    }

    #[DataProvider('ipnReviewsDuringQuery')]
    public function testCapturedQueryIsNotLostWhenIpnOpensReviewDuringQuery(string $outcome, int $amount, string $reason): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];

        $run = $this->reconcile(new QueryResult('captured', 75000, [], '14900011'), function () use ($ref, $outcome, $amount): void {
            $ipn = new VerifiedNotification($ref, null, $amount, $outcome, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
        });

        $this->assertSame([1, 0], [$run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['succeeded', 75000, 'manual_review', null, null],
            [$row['status'], (int) $row['captured_amount_vnd'], $row['reconciliation_state'], $row['next_reconcile_at'], $row['reconcile_locked_by']]
        );
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame([$reason], array_column($this->reviews($fx['id']), 0));
    }

    public static function ipnReviewsDuringQuery(): array
    {
        return [
            'nghi ngờ' => [VerifiedNotification::SUSPECT, 75000, 'unknown_outcome'],
            'thất bại lệch tiền' => [VerifiedNotification::FAILED, 76000, 'amount_mismatch'],
        ];
    }

    /** Lượt đang chờ người đối soát không được hỏi lại: đóng đơn giữa query không được vứt câu trả lời. */
    #[DataProvider('bookingClosures')]
    public function testClosingReviewedAttemptDuringQueryStillRecordsCapture(string $closure): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];

        $run = $this->reconcile(new QueryResult('captured', 75000, [], '14900012'), function () use ($fx, $ref, $closure): void {
            $ipn = new VerifiedNotification($ref, null, 75000, VerifiedNotification::SUSPECT, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
            $bookings = new BookingService(LaravelConnection::on($this->pdo));
            if ($closure === 'cancel') {
                $bookings->cancelPending($fx['customer']['userId'], $fx['customer']['sessionId'], $fx['bookingCode']);
            } else {
                $this->pdo->prepare('UPDATE bookings SET expires_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$fx['booking_id']]);
                $bookings->expireDueBookings($fx['showtimeId']);
            }
        });

        $this->assertSame([1, 0], [$run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['succeeded', 75000, 'manual_review', null],
            [$row['status'], (int) $row['captured_amount_vnd'], $row['reconciliation_state'], $row['reconcile_locked_by']]
        );
        $this->assertSame(['unknown_outcome', 'late_capture'], array_column($this->reviews($fx['id']), 0));
        $this->assertSame(1, $this->countWhere('refunds', 'transaction_id', $fx['id']));
        $this->assertSame(0, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
    }

    public static function bookingClosures(): array
    {
        return ['khách hủy' => ['cancel'], 'hết hạn' => ['expire']];
    }

    /** Thứ tự ngược: đơn đóng trước, thông báo tới sau, vẫn trong lúc query đang chạy. */
    #[DataProvider('ipnsAfterClosure')]
    public function testIpnAfterBookingClosedDuringQueryKeepsCapture(string $outcome): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];

        $run = $this->reconcile(new QueryResult('captured', 75000, [], '14900013'), function () use ($fx, $ref, $outcome): void {
            (new BookingService(LaravelConnection::on($this->pdo)))
                ->cancelPending($fx['customer']['userId'], $fx['customer']['sessionId'], $fx['bookingCode']);
            $this->assertNotNull($this->row($fx['id'])['reconcile_locked_by'], 'Hủy đơn không được nhả lease đang hạn.');
            $ipn = new VerifiedNotification($ref, null, 75000, $outcome, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
        });

        $this->assertSame([1, 0], [$run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['succeeded', 75000, 'manual_review', null],
            [$row['status'], (int) $row['captured_amount_vnd'], $row['reconciliation_state'], $row['reconcile_locked_by']]
        );
        $this->assertSame(1, $this->countWhere('refunds', 'transaction_id', $fx['id']));
        $this->assertSame(0, $this->countWhere('tickets', 'booking_id', $fx['booking_id']));
    }

    public static function ipnsAfterClosure(): array
    {
        return ['nghi ngờ' => [VerifiedNotification::SUSPECT], 'thất bại' => [VerifiedNotification::FAILED]];
    }

    /** Câu trả lời không ghi được (lỗi, quá chậm, kẹt khóa) thì lượt phải còn được hỏi lại dù đã có review. */
    public function testReviewedAttemptIsAskedAgainWhenQueryResultWasNotApplied(): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];

        $run = $this->reconcile(new QueryResult('captured', 75000, []), function () use ($ref): void {
            $ipn = new VerifiedNotification($ref, null, 75000, VerifiedNotification::SUSPECT, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
            throw new QueryFailed('slow');
        });

        $this->assertSame(1, $run['failed']);
        $row = $this->row($fx['id']);
        $this->assertSame(['pending', 'pending', null], [$row['status'], $row['reconciliation_state'], $row['reconcile_locked_by']]);
        $this->assertSame(300, $this->secondsBetween($row['last_queried_at'], $row['next_reconcile_at']));
        $this->assertPayBlocked($fx);

        $this->makeDue($fx['id']);
        $this->reconcile(new QueryResult('captured', 75000, [], '14900014'));

        $row = $this->row($fx['id']);
        $this->assertSame(['succeeded', 'manual_review'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
    }

    /** Có review nhưng lần hỏi bù chưa ngã ngũ (kể cả `94` trong cửa sổ 5 phút) thì còn phải hỏi tiếp. */
    #[DataProvider('undecidedStatuses')]
    public function testUndecidedRequeryKeepsAskingWhileReviewIsOpen(string $status): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];
        $this->reconcile(new QueryResult('captured', 75000, []), function () use ($ref): void {
            $ipn = new VerifiedNotification($ref, null, 75000, VerifiedNotification::SUSPECT, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
            throw new QueryFailed('slow');
        });
        $this->makeDue($fx['id']);

        $this->reconcile(new QueryResult($status, null, []));

        $row = $this->row($fx['id']);
        $this->assertSame('pending', $row['reconciliation_state']);
        $this->assertSame(300, $this->secondsBetween($row['last_queried_at'], $row['next_reconcile_at']));
        $this->assertPayBlocked($fx);

        $this->makeDue($fx['id']);
        $this->reconcile(new QueryResult('captured', 75000, [], '14900015'));

        $this->assertSame(['succeeded', 'manual_review'], [$this->row($fx['id'])['status'], $this->row($fx['id'])['reconciliation_state']]);
    }

    public function testUndecidedRequeryStopsAtHorizon(): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare("INSERT INTO payment_reviews (transaction_id, reason, status, notes, created_at, updated_at)
            VALUES (?, 'unknown_outcome', 'open', 'provider_suspect', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))")->execute([$fx['id']]);
        $this->pdo->prepare('UPDATE payment_transactions SET created_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 25 HOUR)
            WHERE id = ?')->execute([$fx['id']]);

        $this->reconcile(new QueryResult('pending', null, []));

        $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);
    }

    /** Lượt cũ vừa `failed` nhưng đang được hỏi: câu trả lời có thể là "đã thu", chưa được mở link thứ hai. */
    public function testNewAttemptBlockedWhileOldAttemptIsBeingQueried(): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];

        $this->reconcile(new QueryResult('failed', null, []), function () use ($fx, $ref): void {
            $ipn = new VerifiedNotification($ref, null, 75000, VerifiedNotification::FAILED, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
            $this->assertPayBlocked($fx);
        });

        $this->assertSame(1, $this->countWhere('payment_transactions', 'booking_id', $fx['booking_id']));
        $this->assertSame('pending', $this->pay($fx)['status']);
    }

    public function testPendingResultsWithDifferentProviderCodesAreBothAudited(): void
    {
        $fx = $this->attempt();

        foreach (['01', '02', '02'] as $code) {
            $this->makeDue($fx['id']);
            $this->assertSame(0, $this->reconcile(
                new QueryResult('pending', null, ['vnp_TransactionStatus' => $code], null, null, 75000)
            )['failed']);
        }

        $this->assertSame(2, $this->countWhere('payment_notifications', 'transaction_id', $fx['id']));
    }

    public function testInconclusiveQueryAfterFailedIpnRequeries(): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];

        $this->reconcile(new QueryResult('pending', null, []), function () use ($ref): void {
            $ipn = new VerifiedNotification($ref, null, 75000, VerifiedNotification::FAILED, random_bytes(32), null, []);
            (new PaymentService($this->database, $this->registry(), $this->vault))->applyVerified('vnpay', $ipn, '', 'ipn');
        });

        $row = $this->row($fx['id']);
        $this->assertSame(['failed', 'pending', null], [$row['status'], $row['reconciliation_state'], $row['reconcile_locked_by']]);
        $this->assertNotNull($row['next_reconcile_at']);
        $this->makeDue($fx['id']);
        $this->reconcile(new QueryResult('failed', null, []));
        $this->assertSame('settled', $this->row($fx['id'])['reconciliation_state']);
    }

    public function testDisabledGatewayIsSkippedWithoutClaimAndOthersRun(): void
    {
        $vnpay = $this->attempt();
        $fake = $this->attempt('fake');
        $before = $this->row($vnpay['id']);

        $run = $this->runWith($this->fakeOnly());

        $this->assertSame([1, 1, 0, 1], [$run['claimed'], $run['queried'], $run['failed'], $run['skipped']]);
        $this->assertSame($before, $this->row($vnpay['id']));
        $this->assertNotNull($this->row($fake['id'])['last_queried_at']);
    }

    public function testMismatchedMerchantIsSkipped(): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare("UPDATE payment_transactions SET merchant_account_code = 'OTHERTMN' WHERE id = ?")->execute([$fx['id']]);
        $before = $this->row($fx['id']);

        $run = $this->reconcile(new QueryResult('captured', 75000, []));

        $this->assertSame([0, 0, 1], [$run['claimed'], $run['failed'], $run['skipped']]);
        $this->assertSame($before, $this->row($fx['id']));
    }

    public function testNoEnabledGatewayRunsCleanly(): void
    {
        $fx = $this->attempt();
        $before = $this->row($fx['id']);

        $run = $this->runWith(PaymentGatewayRegistry::fromConfig(['enabled_providers' => []], 'test'));

        $this->assertSame(
            ['claimed' => 0, 'queried' => 0, 'resolved' => 0, 'deferred' => 0, 'failed' => 0, 'skipped' => 1],
            $run
        );
        $this->assertSame($before, $this->row($fx['id']));
    }

    public function testVnpayFirstQueryWaits180Seconds(): void
    {
        $fx = $this->created('vnpay');

        $row = $this->row($fx['id']);
        $this->assertSame(180, $this->secondsBetween($row['created_at'], $row['next_reconcile_at']));
        $this->assertSame(substr((string) $row['created_at'], -6), substr((string) $row['next_reconcile_at'], -6));
        $this->assertSame(0, $this->reconcile(new QueryResult('captured', 75000, []))['claimed']);
    }

    public function testFakeAttemptKeepsImmediateSchedule(): void
    {
        $fx = $this->created('fake');

        $this->assertNull($this->row($fx['id'])['next_reconcile_at']);
    }

    public function testVnpayRequeryWaits300Seconds(): void
    {
        $fx = $this->attempt();

        $this->reconcile(new QueryResult('pending', null, []));

        $row = $this->row($fx['id']);
        $this->assertSame(300, $this->secondsBetween($row['last_queried_at'], $row['next_reconcile_at']));
    }

    #[DataProvider('queryAttemptedFlags')]
    public function testDeferralDelayDependsOnWhetherGatewayWasAsked(bool $asked, int $seconds): void
    {
        $fx = $this->attempt();
        $owner = bin2hex(random_bytes(16));
        $this->pdo->prepare('UPDATE payment_transactions SET reconcile_locked_by = ?,
            reconcile_locked_until = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 60 SECOND) WHERE id = ?')->execute([$owner, $fx['id']]);
        $registry = $this->registry(new QueryResult('pending', null, []));

        (new PaymentService($this->database, $registry, $this->vault))->deferReconcile('vnpay', $fx['id'], $owner, $asked);

        $row = $this->row($fx['id']);
        $this->assertSame($seconds, $this->secondsBetween($row['updated_at'], $row['next_reconcile_at']));
    }

    public static function queryAttemptedFlags(): array
    {
        // Hết budget trước khi hỏi thì thử lại sớm; hỏi hỏng thì tôn trọng nhịp của cổng.
        return ['chưa hỏi cổng' => [false, 30], 'hỏi bị lỗi' => [true, 300]];
    }

    public function testExpiryStillQueriesImmediately(): void
    {
        $fx = $this->created('vnpay');
        $this->pdo->prepare('UPDATE bookings SET expires_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$fx['booking_id']]);
        (new BookingService(LaravelConnection::on($this->pdo)))->expireDueBookings($fx['showtimeId']);

        $this->assertSame(1, $this->reconcile(new QueryResult('not_found', null, []))['claimed']);
    }

    #[DataProvider('queryFailures')]
    public function testQueryFailureLogsReasonOnly(\Throwable $failure, string $reason): void
    {
        $fx = $this->attempt();
        $log = (string) tempnam(sys_get_temp_dir(), 'reconcile-');
        $previous = ini_set('error_log', $log);
        try {
            $run = $this->reconcile(new QueryResult('pending', null, []), static function () use ($failure): void {
                throw $failure;
            });
            $written = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertSame(1, $run['failed']);
        $this->assertStringContainsString(
            '[reconcile-payments] query_failed provider=vnpay attempt=' . $fx['id'] . ' reason=' . $reason,
            $written
        );
        foreach (['secret-xyz', (string) $this->row($fx['id'])['merchant_ref']] as $private) {
            $this->assertStringNotContainsString($private, $written);
        }
    }

    public static function queryFailures(): array
    {
        return [
            'lỗi cổng đã phân loại' => [new QueryFailed('api_99'), 'api_99'],
            'lỗi lạ' => [new \RuntimeException('secret-xyz'), 'unexpected'],
        ];
    }

    /** Cột dùng collation không phân biệt hoa thường: bộ lọc phải so đúng từng byte như PHP. */
    #[DataProvider('nearMissMetadata')]
    public function testMetadataDifferingOnlyByCaseOrSpaceIsSkipped(string $column, string $value): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare("UPDATE payment_transactions SET {$column} = ? WHERE id = ?")->execute([$value, $fx['id']]);
        $before = $this->row($fx['id']);

        $run = $this->reconcile(new QueryResult('captured', 75000, []));

        $this->assertSame([0, 0, 1], [$run['claimed'], $run['failed'], $run['skipped']]);
        $this->assertSame($before, $this->row($fx['id']));
    }

    public static function nearMissMetadata(): array
    {
        return [
            'merchant khác hoa thường' => ['merchant_account_code', 'testtmn1'],
            'merchant thừa dấu cách' => ['merchant_account_code', 'TESTTMN1 '],
            'phiên bản thừa dấu cách' => ['protocol_version', '2.1.0 '],
        ];
    }

    #[DataProvider('horizonByAsked')]
    public function testHorizonAppliesOnlyAfterGatewayWasAsked(bool $asked, string $state): void
    {
        $fx = $this->attempt();
        $owner = bin2hex(random_bytes(16));
        $this->pdo->prepare('UPDATE payment_transactions SET created_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 25 HOUR),
            reconcile_locked_by = ?, reconcile_locked_until = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 60 SECOND)
            WHERE id = ?')->execute([$owner, $fx['id']]);
        $registry = $this->registry(new QueryResult('pending', null, []));

        (new PaymentService($this->database, $registry, $this->vault))->deferReconcile('vnpay', $fx['id'], $owner, $asked);

        $this->assertSame($state, $this->row($fx['id'])['reconciliation_state']);
    }

    public static function horizonByAsked(): array
    {
        return ['hết budget, chưa hỏi' => [false, 'pending'], 'đã hỏi mà lỗi' => [true, 'manual_review']];
    }

    public function testFirstScheduleLeavesClaimedAttemptAlone(): void
    {
        $registry = $this->registry(new QueryResult('pending', null, []), null, function (PaymentRequest $request): void {
            $this->pdo->prepare('UPDATE payment_transactions SET reconcile_locked_by = \'worker\',
                reconcile_locked_until = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 60 SECOND) WHERE merchant_ref = ?')
                ->execute([$request->merchantRef]);
        });

        $fx = $this->created('vnpay', $registry);

        $row = $this->row($fx['id']);
        $this->assertSame(['pending', null, 'worker'], [$row['status'], $row['next_reconcile_at'], $row['reconcile_locked_by']]);
    }

    public function testRealAdapterConfirmsFromSignedResponse(): void
    {
        $fx = $this->attempt();
        $ref = (string) $this->row($fx['id'])['merchant_ref'];
        $body = [
            'vnp_ResponseId' => 'r1', 'vnp_Command' => 'querydr', 'vnp_ResponseCode' => '00', 'vnp_Message' => 'OK',
            'vnp_TmnCode' => 'TESTTMN1', 'vnp_TxnRef' => $ref, 'vnp_Amount' => '7500000', 'vnp_BankCode' => 'NCB',
            'vnp_PayDate' => '20261129193210', 'vnp_TransactionNo' => '14900009', 'vnp_TransactionType' => '01',
            'vnp_TransactionStatus' => '00', 'vnp_OrderInfo' => 'x',
        ];
        $body['vnp_SecureHash'] = hash_hmac('sha512', implode('|', $body) . '||', 'reconcile-secret');
        $sent = [];

        $run = $this->runWith($this->httpRegistry(function (HttpRequest $request, Factory $http) use ($body, &$sent) {
            $sent[] = $request->data();
            // Gọi cổng ngoài transaction và sau khi đã claim.
            $this->assertFalse($this->pdo->inTransaction());

            return $http->response($body);
        }));

        $this->assertSame([1, 1, 0], [$run['queried'], $run['resolved'], $run['failed']]);
        $stored = $this->row($fx['id']);
        $this->assertSame([$ref, $stored['provider_created_at_raw']], [$sent[0]['vnp_TxnRef'], $sent[0]['vnp_TransactionDate']]);
        $this->assertSame(['succeeded', '14900009', 'settled'], [$stored['status'], $stored['gateway_transaction_id'], $stored['reconciliation_state']]);
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
    }

    public function testRealAdapterCaptureInWrongUnitHoldsWithoutRefund(): void
    {
        $fx = $this->attempt();

        $run = $this->runWith($this->signedRegistry($fx, ['vnp_Amount' => '75000']));

        $this->assertSame([1, 0], [$run['resolved'], $run['failed']]);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['pending', null, 'manual_review'],
            [$row['status'], $row['captured_amount_vnd'], $row['reconciliation_state']]
        );
        $this->assertSame([['amount_mismatch', 'amount_mismatch_without_capture']], $this->reviews($fx['id']));
        $this->assertSame(0, $this->countWhere('refunds', 'transaction_id', $fx['id']));
        $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
    }

    public function testRealAdapterFailureClosesOnlyAfterPaymentLinkExpired(): void
    {
        $fx = $this->attempt();
        $registry = $this->signedRegistry($fx, ['vnp_TransactionStatus' => '02', 'vnp_TransactionNo' => '0']);

        $this->runWith($registry);

        $row = $this->row($fx['id']);
        $this->assertSame(['pending', 'pending'], [$row['status'], $row['reconciliation_state']]);
        $this->assertPayBlocked($fx);

        $this->pdo->prepare('UPDATE payment_transactions SET gateway_expires_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND),
            next_reconcile_at = NULL WHERE id = ?')->execute([$fx['id']]);
        $this->runWith($registry);

        $row = $this->row($fx['id']);
        $this->assertSame(['failed', 'settled'], [$row['status'], $row['reconciliation_state']]);
    }

    public function testRealAdapterApiErrorChangesNothingButSchedule(): void
    {
        $fx = $this->attempt();
        $log = (string) tempnam(sys_get_temp_dir(), 'reconcile-');
        $previous = ini_set('error_log', $log);
        try {
            $run = $this->runWith($this->httpRegistry(
                static fn (HttpRequest $request, Factory $http) => $http->response(
                    ['vnp_ResponseCode' => '99', 'vnp_Message' => 'Unexpected error']
                )
            ));
            $written = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertSame(1, $run['failed']);
        $this->assertStringContainsString('attempt=' . $fx['id'] . ' reason=api_99', $written);
        $row = $this->row($fx['id']);
        $this->assertSame(['pending', 'pending', null], [$row['status'], $row['reconciliation_state'], $row['reconcile_locked_by']]);
        $this->assertSame(300, $this->secondsBetween($row['last_queried_at'], $row['next_reconcile_at']));
        $this->assertSame(0, $this->countWhere('payment_notifications', 'transaction_id', $fx['id']));
    }

    /** Response `00` ký đúng cho lượt `$fx`; mặc định là đã thu đúng 75.000. @param array<string,string> $override */
    private function signedRegistry(array $fx, array $override): PaymentGatewayRegistry
    {
        $fields = $override + [
            'vnp_Amount' => '7500000', 'vnp_TransactionNo' => '14900010', 'vnp_TransactionStatus' => '00',
        ];
        $body = [
            'vnp_ResponseId' => 'r2', 'vnp_Command' => 'querydr', 'vnp_ResponseCode' => '00', 'vnp_Message' => 'OK',
            'vnp_TmnCode' => 'TESTTMN1', 'vnp_TxnRef' => (string) $this->row($fx['id'])['merchant_ref'],
            'vnp_Amount' => $fields['vnp_Amount'], 'vnp_BankCode' => 'NCB', 'vnp_PayDate' => '20261129193210',
            'vnp_TransactionNo' => $fields['vnp_TransactionNo'], 'vnp_TransactionType' => '01',
            'vnp_TransactionStatus' => $fields['vnp_TransactionStatus'], 'vnp_OrderInfo' => 'x',
        ];
        $body['vnp_SecureHash'] = hash_hmac('sha512', implode('|', $body) . '||', 'reconcile-secret');

        return $this->httpRegistry(static fn (HttpRequest $request, Factory $http) => $http->response($body));
    }

    /** Adapter VNPay thật, HTTP giả: request nào không khai báo trước là lỗi, không bao giờ ra mạng. */
    private function httpRegistry(\Closure $respond): PaymentGatewayRegistry
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(static fn (HttpRequest $request) => $respond($request, $http));

        return PaymentGatewayRegistry::fromConfig(self::CONFIG, 'test', [], $http);
    }

    /** Một lượt đối soát với cổng giả trả đúng `$result`. @return array<string,int> */
    private function reconcile(QueryResult $result, ?\Closure $duringQuery = null): array
    {
        return $this->runWith($this->registry($result, $duringQuery));
    }

    /** @return array<string,int> */
    private function runWith(PaymentGatewayRegistry $registry): array
    {
        return (new PaymentReconciler($this->database, $registry, new PaymentService($this->database, $registry, $this->vault)))->run();
    }

    private function fakeOnly(): PaymentGatewayRegistry
    {
        return PaymentGatewayRegistry::fromConfig(
            ['enabled_providers' => ['fake'], 'fake' => ['secret' => 'reconcile-fake-secret']],
            'test'
        );
    }

    /** Tạo lượt bằng adapter thật; query bị thay bằng cổng giả mang cùng mã merchant. */
    private function registry(
        ?QueryResult $result = null,
        ?\Closure $duringQuery = null,
        ?\Closure $duringCreate = null
    ): PaymentGatewayRegistry
    {
        $overrides = [];
        if ($result !== null) {
            // Nhịp hỏi lấy đúng số của adapter thật (ghim ở `VnpayGatewayTest`).
            $gateway = $this->createStubForIntersectionOfInterfaces([PaymentGateway::class, PacesQueries::class]);
            $gateway->method('firstQueryDelaySeconds')->willReturn(180);
            $gateway->method('requeryDelaySeconds')->willReturn(300);
            $gateway->method('provider')->willReturn('vnpay');
            $gateway->method('merchantAccountCode')->willReturn('TESTTMN1');
            $gateway->method('protocolVersion')->willReturn('2.1.0');
            $gateway->method('createPayment')->willReturnCallback(static function (PaymentRequest $request) use ($duringCreate): CreateResult {
                if ($duringCreate !== null) {
                    $duringCreate($request);
                }

                return new CreateResult('https://example.test/pay', null, [], CreateResult::ACCEPTED);
            });
            $gateway->method('query')->willReturnCallback(static function () use ($result, $duringQuery): QueryResult {
                if ($duringQuery !== null) {
                    $duringQuery();
                }

                return $result;
            });
            $overrides['vnpay'] = $gateway;
        }

        return PaymentGatewayRegistry::fromConfig(self::CONFIG, 'test', $overrides);
    }

    /** @return array<string,mixed> attempt `pending` đã đến hạn đối soát */
    private function attempt(string $provider = 'vnpay'): array
    {
        $fx = $this->created($provider);
        $this->makeDue($fx['id']);

        return $fx;
    }

    private function makeDue(int $id): void
    {
        $this->pdo->prepare('UPDATE payment_transactions SET next_reconcile_at = NULL WHERE id = ?')->execute([$id]);
    }

    /** @return array<string,mixed> attempt vừa tạo qua service, lịch hỏi để nguyên */
    private function created(string $provider, ?PaymentGatewayRegistry $registry = null): array
    {
        $fixture = $this->makeFixture();
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fixture['showtimeId'], [$fixture['seats'][0]]);
        $booking = (new BookingService(LaravelConnection::on($this->pdo)))->createFromHold($customer['sessionId'], $customer['userId'], $hold);
        $fx = ['bookingCode' => $booking['code'], 'showtimeId' => $fixture['showtimeId'], 'customer' => $customer];
        $view = $this->pay($fx, $provider, $registry);
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code = ?');
        $statement->execute([$view['paymentCode']]);
        $row = $statement->fetch();

        return ['id' => (int) $row['id'], 'booking_id' => (int) $row['booking_id']] + $fx;
    }

    private function pay(array $fx, string $provider = 'vnpay', ?PaymentGatewayRegistry $registry = null): array
    {
        $registry ??= $provider === 'fake' ? $this->fakeOnly() : $this->registry();

        return (new PaymentService($this->database, $registry, $this->vault))
            ->startAttempt($fx['bookingCode'], $provider, $fx['customer']['userId'], $fx['customer']['sessionId']);
    }

    private function secondsBetween(string $from, string $to): int
    {
        $utc = new \DateTimeZone('UTC');

        return (new \DateTimeImmutable($to, $utc))->getTimestamp() - (new \DateTimeImmutable($from, $utc))->getTimestamp();
    }

    private function assertPayBlocked(array $fx): void
    {
        try {
            $this->pay($fx);
            $this->fail('Đơn còn khoản chưa xác định không được mở lượt mới.');
        } catch (PaymentException $e) {
            $this->assertSame(PaymentException::ATTEMPT_IN_PROGRESS, $e->reason());
        }
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch();
    }

    /** @return list<array{0:string,1:string}> */
    private function reviews(int $attemptId): array
    {
        $statement = $this->pdo->prepare('SELECT reason, notes FROM payment_reviews WHERE transaction_id = ? ORDER BY id');
        $statement->execute([$attemptId]);

        return array_map(static fn (array $row): array => [$row['reason'], $row['notes']], $statement->fetchAll());
    }

    private function countWhere(string $table, string $column, int $id): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table} WHERE {$column} = " . $id)->fetchColumn();
    }
}
