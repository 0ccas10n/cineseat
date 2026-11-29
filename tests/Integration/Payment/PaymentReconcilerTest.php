<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Database\UtcMySqlConnection;
use App\Services\Payment\PaymentRecordQueries;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\PaymentGateway;
use App\Tests\Support\TestDatabase as Database;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReconciler;
use App\Services\Payment\PaymentService;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\TestCase;

/** Test consumer thật với fixture sở hữu; không coi fake not_found là bằng chứng thất bại. */
final class PaymentReconcilerTest extends TestCase
{
    use BookingFixtureTrait;

    private const SECRET = 'unit-secret';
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
        $this->tearDownHoldFixture('PaymentReconcilerTest');
    }

    public function testStaleCreatingNotFoundBecomesUnknownWithoutSecondCreate(): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare("UPDATE payment_transactions SET status='creating', payment_url_ciphertext=NULL,
            created_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 61 SECOND) WHERE id=?")->execute([$fx['id']]);
        $run = $this->reconciler()->run();
        $this->assertSame(1, $run['queried']);
        $row = $this->row($fx['id']);
        $this->assertSame('unknown', $row['status']);
        $this->assertSame($fx['merchant_ref'], $row['merchant_ref']);
        $this->assertNotNull($row['last_queried_at']);
        $this->assertNull($row['reconcile_locked_by']);
        $this->assertSame('pending', $row['reconciliation_state']);
        $this->assertSame(30, $this->utc($row['next_reconcile_at'])->getTimestamp() - $this->utc($row['last_queried_at'])->getTimestamp());
    }

    public function testVerifyFixtureBaselineHasNoOwnedResidue(): void
    {
        $inventory = [];
        foreach (['showtimes','bookings','payment_transactions','payment_notifications','payment_reviews','refunds','tickets'] as $table) {
            $inventory[$table] = (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        }
        $inventory['holdtest_showtimes'] = (int) $this->pdo->query("SELECT COUNT(*) FROM showtimes WHERE movie_title_snapshot LIKE 'holdtest-show-%'")->fetchColumn();
        $inventory['holdtest_movies'] = (int) $this->pdo->query("SELECT COUNT(*) FROM movies WHERE slug LIKE 'holdtest-%'")->fetchColumn();
        fwrite(STDOUT, 'M2D1B_BASELINE=' . json_encode($inventory) . "\n");
        $bookings = $this->pdo->query('SELECT b.id,b.status,p.id AS payment_id,p.status AS payment_status,
            p.reconciliation_state,p.next_reconcile_at FROM bookings b LEFT JOIN payment_transactions p ON p.booking_id=b.id ORDER BY b.id,p.id')->fetchAll();
        fwrite(STDOUT, 'M2D1B_EXISTING_BOOKINGS=' . json_encode($bookings) . "\n");
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM seat_types WHERE code='vip' AND is_active=1")->fetchColumn());
        // Test này không tạo worker/session phụ; kiểm session theo ID ở runJobRace, không quét toàn processlist.
        $this->assertSame(0, $inventory['holdtest_showtimes']);
        $this->assertSame(0, $inventory['holdtest_movies']);
        foreach (['payment_transactions','payment_notifications','payment_reviews','refunds','tickets','booking_access_tokens','jobs'] as $table) {
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(), $table . ' residue');
        }
    }

    public function testQueryUsesPersistedMerchantRefRequestIdProtocolAndNullableProviderTimes(): void
    {
        $fx = $this->attempt();
        $seen = null;
        $this->reconciler(function (PaymentQuery $query) use (&$seen): QueryResult {
            $seen = $query;
            return new QueryResult('pending', null, []);
        })->run();
        $this->assertInstanceOf(PaymentQuery::class, $seen);
        $this->assertSame($fx['merchant_ref'], $seen->merchantRef);
        $this->assertSame($fx['request_id'], $seen->requestId);
        $this->assertSame('fake-v1', $seen->protocolVersion);
        $this->assertSame('FAKE', $seen->merchantAccountCode);
        $this->assertNull($seen->providerCreatedAt);
        $this->assertNull($seen->providerCreatedAtRaw);
        $this->assertNull($seen->gatewayExpiresAt);
    }

    public function testQueryRunsOutsideTransactionAndDoesNotHoldShowtimeLock(): void
    {
        $fx = $this->attempt();
        $observed = false;
        $this->reconciler(function () use ($fx, &$observed): QueryResult {
            $this->assertFalse($this->pdo->inTransaction());
            $other = $this->secondary();
            $other->beginTransaction();
            try {
                foreach ([['showtimes', $fx['showtimeId']], ['bookings', $fx['booking_id']], ['payment_transactions', $fx['id']]] as [$table, $id]) {
                    $stmt = $other->prepare("SELECT id FROM {$table} WHERE id=? FOR UPDATE NOWAIT");
                    $stmt->execute([$id]);
                    $this->assertSame($id, (int) $stmt->fetchColumn());
                }
                $observed = true;
            } finally {
                $other->rollBack();
            }
            return new QueryResult('pending', null, []);
        })->run();
        $this->assertTrue($observed, 'NOWAIT phải lấy đủ ba khóa trong lúc query đang pause.');
    }

    /** @dataProvider nonfinancialStatuses */
    public function testPendingQueryApiSuccessNeverIssuesTickets(string $status): void
    {
        $fx = $this->attempt();
        $this->reconciler(static fn (): QueryResult => new QueryResult($status, null, ['api_success' => true, 'payment_url' => 'secret']))->run();
        $row = $this->row($fx['id']);
        $this->assertNull($row['captured_amount_vnd']);
        $this->assertSame('pending', $row['status']);
        $this->assertSame(0, $this->countFor('tickets', 'booking_id', $fx['booking_id']));
        $this->assertSame(0, $this->countFor('refunds', 'transaction_id', $fx['id']));
        $audit = $this->pdo->query("SELECT observed_amount_vnd,safe_payload FROM payment_notifications WHERE transaction_id=" . $fx['id'])->fetch();
        $this->assertNull($audit['observed_amount_vnd']);
        $this->assertStringNotContainsString('secret', $audit['safe_payload']);
        $this->assertSame('pending', $row['reconciliation_state']);
    }

    public static function nonfinancialStatuses(): array
    {
        return [['pending'], ['not_found'], ['unknown']];
    }

    public function testGatewayTimeoutRecoveryReusesSameMerchantRef(): void
    {
        $fx = $this->attempt();
        $run = $this->reconciler(static function (): never { throw new \RuntimeException('transport secret'); })->run();
        $this->assertSame(1, $run['failed']);
        $row = $this->row($fx['id']);
        $this->assertSame($fx['merchant_ref'], $row['merchant_ref']);
        $this->assertSame($fx['request_id'], $row['request_id']);
        $this->assertSame('pending', $row['reconciliation_state']);
        $this->assertNull($row['reconcile_locked_by']);
        $this->assertSame(0, $this->countFor('payment_notifications', 'transaction_id', $fx['id']));
    }

    public function testUnresolvedAtHorizonBecomesManualReviewWithoutRefund(): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare('UPDATE payment_transactions SET created_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 24 HOUR) WHERE id=?')->execute([$fx['id']]);
        $this->reconciler()->run();
        $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);
        $this->assertSame(1, $this->countFor('payment_reviews', 'transaction_id', $fx['id']));
        $this->assertSame(0, $this->countFor('refunds', 'transaction_id', $fx['id']));
        $review = $this->pdo->query('SELECT reason,notes FROM payment_reviews WHERE transaction_id=' . $fx['id'])->fetch();
        $this->assertSame(['reason' => 'unknown_outcome', 'notes' => 'reconcile_horizon'], $review);
        $this->reconciler()->run();
        $this->assertSame(1, $this->countFor('payment_reviews', 'transaction_id', $fx['id']));
    }

    public function testReplayedQueryStillAdvancesLastQueriedAndNextDue(): void
    {
        $fx = $this->attempt();
        $clock = $this->dbNow()->getTimestamp();
        try {
            $this->pdo->exec('SET timestamp=' . $clock . '.500000');
            $this->reconciler()->run();
            $first = $this->row($fx['id']);
            $this->pdo->exec('SET timestamp=' . ($clock + 30) . '.500000');
            $this->reconciler()->run();
            $second = $this->row($fx['id']);
            $this->assertSame($this->utc($first['last_queried_at'])->modify('+30 seconds')->format('Y-m-d H:i:s.u'), $second['last_queried_at']);
            $this->assertSame($this->utc($first['next_reconcile_at'])->modify('+30 seconds')->format('Y-m-d H:i:s.u'), $second['next_reconcile_at']);
            $this->assertSame(1, $this->countFor('payment_notifications', 'transaction_id', $fx['id']));
        } finally {
            $this->pdo->exec('SET timestamp=0');
        }
    }

    public function testExpiredLeaseCanBeTakenOver(): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare("UPDATE payment_transactions SET reconcile_locked_by='dead-owner', reconcile_locked_until=UTC_TIMESTAMP(6) WHERE id=?")->execute([$fx['id']]);
        $seen = null;
        $this->reconciler(function () use ($fx, &$seen): QueryResult {
            $seen = $this->row($fx['id']);
            return new QueryResult('not_found', null, []);
        })->run();
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/D', $seen['reconcile_locked_by']);
        $this->assertNotSame('dead-owner', $seen['reconcile_locked_by']);
        $this->assertSame(60, $this->utc($seen['reconcile_locked_until'])->getTimestamp() - $this->utc($seen['updated_at'])->getTimestamp());
        $this->assertNull($this->row($fx['id'])['reconcile_locked_by']);
    }

    public function testStaleOwnerCannotApplyOrClearNewOwnersLease(): void
    {
        $fx = $this->attempt();
        $newOwner = bin2hex(random_bytes(16));
        $newState = null;
        $this->reconciler(function () use ($fx, $newOwner, &$newState): QueryResult {
            $other = $this->secondary();
            $other->beginTransaction();
            try {
                $other->query('SELECT id FROM showtimes WHERE id=' . $fx['showtimeId'] . ' FOR UPDATE');
                $other->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
                $other->query('SELECT id FROM bookings WHERE id=' . $fx['booking_id'] . ' FOR UPDATE');
                $other->query('SELECT id FROM payment_transactions WHERE booking_id=' . $fx['booking_id'] . ' ORDER BY id FOR UPDATE');
                $other->prepare('UPDATE payment_transactions SET reconcile_locked_by=?, reconcile_locked_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 60 SECOND) WHERE id=?')->execute([$newOwner, $fx['id']]);
                $other->commit();
            } finally {
                if ($other->inTransaction()) { $other->rollBack(); }
            }
            $newState = $this->row($fx['id']);
            return new QueryResult('captured', 75000, []);
        })->run();
        $this->assertSame($newState, $this->row($fx['id']), 'Owner cũ không được ghi bất kỳ cột nào hoặc clear lease mới.');
        $this->assertSame(0, $this->countFor('payment_notifications', 'transaction_id', $fx['id']));
    }

    public function testIpnDuringQueryCannotBeDowngradedByLatePendingResult(): void
    {
        $fx = $this->attempt();
        $this->reconciler(function () use ($fx): QueryResult {
            $registry = $this->registry();
            $ipn = new VerifiedNotification($fx['merchant_ref'], null, 75000, 'captured', hash('sha256', $fx['merchant_ref'], true), null, []);
            (new PaymentService($this->database, $registry, $this->vault))->applyVerified('fake', $ipn, '', 'ipn');
            return new QueryResult('pending', null, []);
        })->run();
        $row = $this->row($fx['id']);
        $this->assertSame('succeeded', $row['status']);
        $this->assertSame(75000, $row['captured_amount_vnd']);
        $this->assertSame('settled', $row['reconciliation_state']);
        $this->assertSame(1, $this->countFor('tickets', 'booking_id', $fx['booking_id']));
    }

    public function testDeferredReviewAttemptIsQuarantinedWithoutQueryOrFinancialWrites(): void
    {
        $fx = $this->attempt();
        $now = $this->at($this->dbNow());
        $model = new PaymentRecordQueries($this->database);
        $id = $model->insertNotification(['provider' => 'fake','eventKey' => random_bytes(32),'merchantRef' => $fx['merchant_ref'],
            'transactionId' => $fx['id'],'source' => 'ipn','observedAmountVnd' => 75000,'signatureValid' => true,
            'payloadHash' => random_bytes(32),'safePayload' => '{}','now' => $now]);
        $model->markNotificationProcessed($id, 'deferred_review', $now);
        $before = $this->databaseState();
        $calls = 0;
        $job = $this->reconciler(function () use (&$calls): QueryResult { $calls++; return new QueryResult('captured', 75000, []); });
        $run = $job->run();
        $after = $this->databaseState();
        unset($before['payment_transactions'], $after['payment_transactions']);
        $this->assertSame($before, $after);
        $row = $this->row($fx['id']);
        $this->assertSame('manual_review', $row['reconciliation_state']);
        $this->assertNull($row['next_reconcile_at']);
        $this->assertNull($row['reconcile_locked_by']);
        $this->assertSame('pending', $row['status']);
        $this->assertNull($row['captured_amount_vnd']);
        $this->assertSame(1, $run['deferred']);
        $again = $this->databaseState();
        $job->run();
        $this->assertSame($again, $this->databaseState());
        $this->assertSame(0, $calls);
    }

    public function testQueryCapturedExpiredCreatesLateCaptureRefund(): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare('UPDATE bookings SET expires_at=UTC_TIMESTAMP(6) WHERE id=?')->execute([$fx['booking_id']]);
        $this->assertSame(1, (new BookingService(LaravelConnection::on($this->pdo)))->expireDueBookings($fx['showtimeId']));
        $this->assertSame('expired', $this->bookingByCode($fx['bookingCode'])['status']);
        $run = $this->reconciler(static fn (): QueryResult => new QueryResult('captured', 75000, []))->run();
        $this->assertSame(1, $run['resolved']);
        $this->assertSame('succeeded', $this->row($fx['id'])['status']);
        $this->assertSame(75000, $this->row($fx['id'])['captured_amount_vnd']);
        $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);
        $this->assertSame(1, $this->countFor('refunds','transaction_id', $fx['id']));
        $this->assertSame(0, $this->countFor('tickets','booking_id', $fx['booking_id']));
    }

    /** @dataProvider captureEligibleStatuses */
    public function testQueryCaptureUsesCommonPipelineFromEveryEligibleAttemptState(string $status): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare('UPDATE payment_transactions SET status=?,created_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 61 SECOND) WHERE id=?')
            ->execute([$status, $fx['id']]);
        $this->reconciler(static fn (): QueryResult => new QueryResult('captured', 75000, []))->run();
        $row = $this->row($fx['id']);
        $this->assertSame('succeeded', $row['status']);
        $this->assertSame(75000, $row['captured_amount_vnd']);
        $this->assertSame('settled', $row['reconciliation_state']);
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame(1, $this->countFor('tickets', 'booking_id', $fx['booking_id']));
    }

    public static function captureEligibleStatuses(): array
    {
        return [['creating'], ['pending'], ['unknown'], ['failed'], ['expired']];
    }

    /** @dataProvider nonfinancialStatuses */
    public function testCreatingObservationNeverInventsPaymentUrl(string $status): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare("UPDATE payment_transactions SET status='creating',payment_url_ciphertext=NULL,
            created_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 61 SECOND) WHERE id=?")->execute([$fx['id']]);
        $this->reconciler(static fn (): QueryResult => new QueryResult($status, null, []))->run();
        $row = $this->row($fx['id']);
        $this->assertSame($status === 'pending' ? 'pending' : 'unknown', $row['status']);
        $this->assertNull($row['payment_url_ciphertext']);
        $this->assertNull($row['captured_amount_vnd']);
        $this->assertSame(0, $this->countFor('tickets', 'booking_id', $fx['booking_id']));
    }

    public function testDefaultRunQueriesAtMost20PersistedAttempts(): void
    {
        $fixtures = [];
        for ($index = 0; $index < 21; $index++) {
            $fixtures[] = $this->attempt();
        }
        $run = $this->reconciler()->run();
        $this->assertSame(20, $run['claimed']);
        $this->assertSame(20, $run['queried']);
        $this->assertNull($this->row($fixtures[20]['id'])['last_queried_at']);
        $this->assertSame(21, count($this->pdo->query('SELECT id FROM payment_transactions')->fetchAll()));
    }

    public function testQueryCapturedAfterSeatsResoldLeavesNewOwnersTicketsUntouched(): void
    {
        $fx = $this->attempt();
        $bookingService = new BookingService(LaravelConnection::on($this->pdo));
        $bookingService->cancelPending($fx['customer']['userId'], $fx['customer']['sessionId'], $fx['bookingCode']);
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $booking = $bookingService->createFromHold($customer['sessionId'], $customer['userId'], $hold);
        $registry = $this->registry();
        $service = new PaymentService($this->database, $registry, $this->vault);
        $view = $service->startAttempt($booking['code'],'fake', $customer['userId'], $customer['sessionId']);
        $stmt = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code=?');
        $stmt->execute([$view['paymentCode']]);
        $winner = $stmt->fetch();
        $service->applyVerified('fake', new VerifiedNotification($winner['merchant_ref'], null, 75000,'captured', random_bytes(32), null, []),'','ipn');
        $before = $this->databaseState();
        $this->reconciler(static fn (): QueryResult => new QueryResult('captured', 75000, []))->run(1);
        $after = $this->databaseState();
        foreach (['tickets','booking_access_tokens','jobs','bookings','showtime_seats'] as $table) {
            $this->assertSame($before[$table], $after[$table], $table . ' của booking mới không bị đổi.');
        }
        $this->assertSame(1, $this->countFor('refunds','transaction_id', $fx['id']));
    }

    public function testQueryFailedDoesNotDowngradeCapturedAttempt(): void
    {
        $fx = $this->attempt();
        $registry = $this->registry();
        (new PaymentService($this->database, $registry, $this->vault))->applyVerified('fake',
            new VerifiedNotification($fx['merchant_ref'], null, 75000,'captured', random_bytes(32), null, []),'','ipn');
        // IPN đã `settled` lượt này; mở lại để còn kiểm đường query trên lượt đã thu (dòng cũ trước M3b).
        $this->pdo->prepare("UPDATE payment_transactions SET reconciliation_state='pending' WHERE id=?")->execute([$fx['id']]);
        $run = $this->reconciler(static fn (): QueryResult => new QueryResult('failed', null, []))->run();
        $this->assertSame(1, $run['queried']);
        $row = $this->row($fx['id']);
        $this->assertSame('succeeded', $row['status']);
        $this->assertSame(75000, $row['captured_amount_vnd']);
        $this->assertSame('settled', $row['reconciliation_state']);
        $this->assertSame(1, $this->countFor('tickets','booking_id', $fx['booking_id']));
        $this->assertSame(0, $this->countFor('refunds','transaction_id', $fx['id']));
        $audit = $this->pdo->query("SELECT observed_amount_vnd FROM payment_notifications WHERE source='query' AND transaction_id=" . $fx['id'])->fetch();
        $this->assertNull($audit['observed_amount_vnd']);
    }

    public function testQueryCaptureAllocationMismatchPreservesMoneyAndEndsLeaseInManualReview(): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare("UPDATE showtime_seats SET status='available', booking_id=NULL,hold_id=NULL,expires_at=NULL
            WHERE showtime_id=? AND seat_id=?")->execute([$fx['showtimeId'], $fx['seats'][0]]);
        $this->reconciler(static fn (): QueryResult => new QueryResult('captured', 75000, []))->run();
        $row = $this->row($fx['id']);
        $this->assertSame(75000, $row['captured_amount_vnd']);
        $this->assertSame('manual_review', $row['reconciliation_state']);
        $this->assertNull($row['reconcile_locked_by']);
        $this->assertNotNull($row['last_queried_at']);
        $this->assertSame('cancelled', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame(0, $this->countFor('tickets', 'booking_id', $fx['booking_id']));
        $this->assertSame(0, $this->countFor('refunds', 'transaction_id', $fx['id']));
        $this->assertSame(1, $this->countFor('payment_reviews', 'transaction_id', $fx['id']));
    }

    public function testQueryCapturedAmountMismatchUsesObservedMoneyAndOneCompensation(): void
    {
        $fx = $this->attempt();
        $this->reconciler(static fn (): QueryResult => new QueryResult('captured', 75001, []))->run();
        $row = $this->row($fx['id']);
        $this->assertSame(75001, $row['captured_amount_vnd']);
        $this->assertSame('manual_review', $row['reconciliation_state']);
        $refund = $this->pdo->query('SELECT amount_vnd,status FROM refunds WHERE transaction_id=' . $fx['id'])->fetch();
        $this->assertSame(['amount_vnd'=>75001, 'status'=>'requested'], $refund);
        $this->assertSame(0, $this->countFor('tickets', 'booking_id', $fx['booking_id']));
        $this->assertSame(1, $this->countFor('payment_reviews', 'transaction_id', $fx['id']));
    }

    /** @dataProvider queryOpenStatuses */
    public function testQueryFailedSettlesWithoutInventingCapturedAmount(string $status): void
    {
        $fx = $this->attempt();
        $this->pdo->prepare('UPDATE payment_transactions SET status=?,created_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 61 SECOND) WHERE id=?')->execute([$status, $fx['id']]);
        $this->reconciler(static fn (): QueryResult => new QueryResult('failed', null, []))->run();
        $this->assertSame('failed', $this->row($fx['id'])['status']);
        $this->assertNull($this->row($fx['id'])['captured_amount_vnd']);
        $this->assertSame('settled', $this->row($fx['id'])['reconciliation_state']);
        $this->assertSame(0, $this->countFor('tickets','booking_id', $fx['booking_id']));
    }

    public static function queryOpenStatuses(): array
    {
        return [['creating'], ['pending'], ['unknown'], ['failed']];
    }

    public function testQueryNotFoundDoesNotUnlockProviderSwitchBeforeExpiry(): void
    {
        $fx = $this->attempt();
        $this->reconciler()->run();
        $caught = null;
        try {
            (new PaymentService($this->database, $this->registry(), $this->vault))->startAttempt($fx['bookingCode'],'fake', $fx['customer']['userId'], $fx['customer']['sessionId']);
        } catch (\App\Services\Payment\PaymentException $e) {
            $caught = $e->reason();
        }
        $this->assertSame('ATTEMPT_IN_PROGRESS', $caught);
        $this->assertSame(1, $this->countFor('payment_transactions','booking_id', $fx['booking_id']));
    }

    public function testNullGatewayExpiryDoesNotBecomeLocalExpiryProof(): void
    {
        $fx = $this->attempt();
        $this->reconciler()->run();
        $row = $this->row($fx['id']);
        $this->assertNull($row['gateway_expires_at']);
        $this->assertNull($row['local_closed_at']);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('pending', $row['reconciliation_state']);
    }

    /** @dataProvider graceBoundaries */
    public function testCreatingGraceUsesFull60Seconds(string $age, int $queries): void
    {
        $fx = $this->attempt();
        try {
            $this->pdo->exec('SET timestamp=' . $this->dbNow()->getTimestamp() . '.500000');
            $created = $this->at($this->dbNow()->modify($age));
            $this->pdo->prepare("UPDATE payment_transactions SET status='creating',payment_url_ciphertext=NULL,created_at=? WHERE id=?")->execute([$created, $fx['id']]);
            $this->assertSame($queries, $this->reconciler()->run()['queried']);
        } finally { $this->pdo->exec('SET timestamp=0'); }
    }

    public static function graceBoundaries(): array
    {
        return [['-60 seconds +1 microsecond', 0], ['-60 seconds', 1]];
    }

    public function testCrashAfterClaimIsRecoveredAfterLeaseExpiry(): void
    {
        $fx = $this->attempt();
        try {
            $clock = $this->dbNow()->getTimestamp();
            $this->pdo->exec('SET timestamp=' . $clock . '.500000');
            $this->pdo->prepare("UPDATE payment_transactions SET reconcile_locked_by='crashed',reconcile_locked_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 60 SECOND) WHERE id=?")->execute([$fx['id']]);
            $this->pdo->exec('SET timestamp=' . ($clock + 60) . '.499999');
            $this->assertSame(0, $this->reconciler()->run()['queried']);
            $this->pdo->exec('SET timestamp=' . ($clock + 60) . '.500000');
            $this->assertSame(1, $this->reconciler()->run()['queried']);
            $this->assertNull($this->row($fx['id'])['reconcile_locked_by']);
        } finally { $this->pdo->exec('SET timestamp=0'); }
    }

    /** @dataProvider claimFaults */
    public function testClaimRetriesOnlyRollbackSafeDeadlocks(int $code, int $times): void
    {
        $fx = $this->attempt();
        $fault = $this->faultConnection();
        $fault->failExecute('/UPDATE payment_transactions SET reconcile_locked_by=/', $times, $code, $code === 1213);
        $database = LaravelConnection::reusing($fault);
        $calls = 0;
        $registry = $this->registry(function () use (&$calls): QueryResult { $calls++; return new QueryResult('not_found', null, []); });
        $caught = null;
        try { (new PaymentReconciler($database, $registry, new PaymentService($database, $registry, $this->vault)))->run(); }
        catch (\PDOException $e) { $caught = $e; }
        $this->assertSame(2, $fault->executeCount('/UPDATE payment_transactions SET reconcile_locked_by=/'));
        $this->assertSame($times === 1 ? 1 : 0, $calls);
        $this->assertSame($times === 2, $caught !== null);
        $this->assertFalse($fault->inTransaction());
        $this->assertNull($this->row($fx['id'])['reconcile_locked_by']);
    }

    /** Claim deadlock cả hai lần thử: kết nối nhận 1213 lần cuối cũng bị bỏ. */
    public function testSecondClaimDeadlockDiscardsItsConnection(): void
    {
        $this->attempt();
        $fault = $this->faultConnection();
        $fault->failExecute('/UPDATE payment_transactions SET reconcile_locked_by=/', 2, 1213);
        $database = LaravelConnection::reusing($fault);
        $registry = $this->registry();
        $caught = null;
        try { (new PaymentReconciler($database, $registry, new PaymentService($database, $registry, $this->vault)))->run(); }
        catch (\PDOException $e) { $caught = $e; }
        $this->assertSame($fault->lastInjected(), $caught);
        $this->assertSame(2, $fault->executeCount('/UPDATE payment_transactions SET reconcile_locked_by=/'));
        $this->assertNull($database->getRawPdo());
        $this->assertFalse($fault->inTransaction());
    }

    public static function claimFaults(): array
    {
        return [[1213, 1], [1205, 1], [1213, 2], [1205, 2]];
    }

    /** @dataProvider uncertainCommits */
    public function testClaimUncertainCommitDoesNotQueryOrRetry(string $mode): void
    {
        $fx = $this->attempt();
        $fault = $this->faultConnection();
        $fault->failNextCommit($mode);
        $database = LaravelConnection::reusing($fault);
        $calls = 0;
        $registry = $this->registry(function () use (&$calls): QueryResult { $calls++; return new QueryResult('not_found', null, []); });
        $caught = null;
        try { (new PaymentReconciler($database, $registry, new PaymentService($database, $registry, $this->vault)))->run(); }
        catch (\App\Services\Payment\PaymentException $e) { $caught = $e->reason(); }
        $this->assertSame('COMMIT_OUTCOME_UNKNOWN', $caught);
        $this->assertSame(0, $calls);
        $this->assertSame(1, $fault->executeCount('/UPDATE payment_transactions SET reconcile_locked_by=/'));
        $this->assertFalse($fault->inTransaction());
        $this->assertSame($mode === 'commit_then_throw', $this->row($fx['id'])['reconcile_locked_by'] !== null);
    }

    public static function uncertainCommits(): array
    {
        return [['rollback_then_throw'], ['commit_then_throw']];
    }

    public function testClaimRollbackFailureStopsWithoutQueryOrRetry(): void
    {
        $this->attempt();
        $fault = $this->faultConnection();
        $fault->failExecute('/UPDATE payment_transactions SET reconcile_locked_by=/', 1, 1205);
        $fault->failNextRollback();
        $database = LaravelConnection::reusing($fault);
        $registry = $this->registry();
        $caught = null;
        try { (new PaymentReconciler($database, $registry, new PaymentService($database, $registry, $this->vault)))->run(); }
        catch (\App\Services\Payment\PaymentException $e) { $caught = $e->reason(); }
        $this->assertSame('ROLLBACK_FAILED', $caught);
        $this->assertSame(1, $fault->executeCount('/UPDATE payment_transactions SET reconcile_locked_by=/'));
        $this->assertFalse($fault->inTransaction());
    }

    public function testLimitAndBudgetAreBoundedBeforeDatabaseAccess(): void
    {
        $registry = $this->registry();
        $database = new UtcMySqlConnection(
            static fn () => throw new \LogicException('Giới hạn phải bị từ chối trước khi chạm DB.'),
            '',
            '',
            ['driver' => 'mysql', 'name' => 'unreachable']
        );
        $job = new PaymentReconciler($database, $registry, new PaymentService($database, $registry, $this->vault));
        foreach ([[0, 20], [21, 20], [20, 0], [20, 21]] as [$limit, $budget]) {
            $error = null;
            try { $job->run($limit, $budget); } catch (\InvalidArgumentException $e) { $error = $e; }
            $this->assertInstanceOf(\InvalidArgumentException::class, $error);
        }
    }

    public function testBudgetExhaustedAfterClaimDoesNotPretendQueryRan(): void
    {
        $fx = $this->attempt();
        $fault = $this->faultConnection();
        $originalWait = $fault->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        $fault->afterExecute('/from `showtimes`.*for update/s', static function (): void { usleep(1200000); });
        $database = LaravelConnection::reusing($fault);
        $calls = 0;
        $registry = $this->registry(function () use (&$calls): QueryResult { $calls++; return new QueryResult('not_found', null, []); });
        $run = (new PaymentReconciler($database, $registry, new PaymentService($database, $registry, $this->vault)))->run(20, 6);
        $this->assertSame(0, $calls);
        $this->assertSame(0, $run['queried']);
        $this->assertNull($this->row($fx['id'])['last_queried_at']);
        $this->assertNull($this->row($fx['id'])['reconcile_locked_by']);
        $this->assertSame($originalWait, $fault->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn());
    }

    public function testQuarantineDoesNotStartAnotherMutexWaitWithLessThanOneSecondLeft(): void
    {
        $first = $this->attempt();
        $blocked = $this->attempt();
        $notifications = new PaymentRecordQueries($this->database);
        foreach ([$first, $blocked] as $fx) {
            $now = $this->at($this->dbNow());
            $id = $notifications->insertNotification([
                'provider' => 'fake', 'eventKey' => random_bytes(32), 'merchantRef' => $fx['merchant_ref'],
                'transactionId' => $fx['id'], 'source' => 'ipn', 'observedAmountVnd' => 75000,
                'signatureValid' => true, 'payloadHash' => random_bytes(32), 'safePayload' => '{}', 'now' => $now,
            ]);
            $notifications->markNotificationProcessed($id, 'deferred_review', $now);
        }
        $before = $this->row($blocked['id']);
        $fault = $this->faultConnection();
        $originalWait = $fault->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        // Cửa sổ elapsed (0,9s; 1,9s): candidate sau còn <1,1s reserve, candidate đầu vẫn kịp commit.
        $fault->afterExecute('/UPDATE payment_transactions SET reconciliation_state =/', static function (): void { usleep(1000000); });
        $database = LaravelConnection::reusing($fault);
        $calls = 0;
        $registry = $this->registry(function () use (&$calls): QueryResult { $calls++; return new QueryResult('captured', 75000, []); });
        $coordinator = $this->secondary();
        $coordinator->beginTransaction();
        $coordinator->query('SELECT id FROM showtimes WHERE id=' . $blocked['showtimeId'] . ' FOR UPDATE');
        try {
            $started = hrtime(true);
            $run = (new PaymentReconciler($database, $registry, new PaymentService($database, $registry, $this->vault)))->run(2, 2);
            $elapsedMs = (hrtime(true) - $started) / 1_000_000;
        } finally {
            $coordinator->rollBack();
        }
        $this->assertSame(1, $fault->executeCount('/from `showtimes`.*for update/s'), 'Candidate sau không được bắt đầu chờ mutex.');
        $this->assertLessThan(2000, $elapsedMs, 'Quarantine không được vượt budget 2s.');
        $this->assertSame('manual_review', $this->row($first['id'])['reconciliation_state']);
        $this->assertSame($before, $this->row($blocked['id']), 'Candidate bị chặn không được ghi bất kỳ cột nào.');
        $this->assertSame(1, $run['deferred']);
        $this->assertSame(0, $calls);
        $this->assertFalse($fault->inTransaction());
        $this->assertSame($originalWait, $fault->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn());
    }

    /** @dataProvider dueCandidateKinds */
    public function testRunProcessesOldestEffectiveDueTimeBeforeId(bool $quarantine): void
    {
        $newest = $this->attempt();
        $nullDue = $this->attempt();
        $oldest = $this->attempt();
        $this->pdo->prepare('UPDATE payment_transactions SET next_reconcile_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 MINUTE) WHERE id=?')->execute([$newest['id']]);
        $this->pdo->prepare('UPDATE payment_transactions SET created_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 2 HOUR),next_reconcile_at=NULL WHERE id=?')->execute([$nullDue['id']]);
        $this->pdo->prepare('UPDATE payment_transactions SET next_reconcile_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 3 HOUR) WHERE id=?')->execute([$oldest['id']]);
        if ($quarantine) {
            $notifications = new PaymentRecordQueries($this->database);
            foreach ([$newest, $nullDue, $oldest] as $fx) {
                $now = $this->at($this->dbNow());
                $id = $notifications->insertNotification([
                    'provider' => 'fake', 'eventKey' => random_bytes(32), 'merchantRef' => $fx['merchant_ref'],
                    'transactionId' => $fx['id'], 'source' => 'ipn', 'observedAmountVnd' => 75000,
                    'signatureValid' => true, 'payloadHash' => random_bytes(32), 'safePayload' => '{}', 'now' => $now,
                ]);
                $notifications->markNotificationProcessed($id, 'deferred_review', $now);
            }
        }
        $queried = [];
        $job = $this->reconciler(function (PaymentQuery $query) use (&$queried): QueryResult {
            $queried[] = $query->merchantRef;
            return new QueryResult('not_found', null, []);
        });
        foreach ([$oldest, $nullDue, $newest] as $expected) {
            $job->run(1);
            if ($quarantine) {
                $this->assertSame('manual_review', $this->row($expected['id'])['reconciliation_state'], 'Quarantine phải ưu tiên due time trước ID.');
            } else {
                $this->assertSame($expected['merchant_ref'], $queried[array_key_last($queried)], 'Query phải ưu tiên due time trước ID.');
            }
        }
        $this->assertCount($quarantine ? 0 : 3, $queried);
    }

    public static function dueCandidateKinds(): array
    {
        return ['query' => [false], 'quarantine' => [true]];
    }

    public function testRunDoesNotWaitPastBudgetForApplyMutexAfterQuery(): void
    {
        $fx = $this->attempt();
        $coordinator = $this->secondary();
        $originalWait = $this->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout=4');
        $job = $this->reconciler(function () use ($coordinator, $fx): QueryResult {
            $coordinator->beginTransaction();
            $coordinator->query('SELECT id FROM showtimes WHERE id=' . $fx['showtimeId'] . ' FOR UPDATE');
            return new QueryResult('not_found', null, []);
        });
        $caught = null;
        $run = null;
        try {
            $started = hrtime(true);
            try { $run = $job->run(1, 6); } catch (\PDOException $e) { $caught = $e; }
            $elapsedMs = (hrtime(true) - $started) / 1_000_000;
            $restoredWait = $this->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        } finally {
            if ($coordinator->inTransaction()) { $coordinator->rollBack(); }
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout=' . (int) $originalWait);
        }
        $this->assertLessThan(6000, $elapsedMs, 'Apply sau query cũng thuộc trần budget toàn run.');
        $this->assertNull($caught);
        $this->assertSame(1, $run['queried']);
        $this->assertSame(1, $run['deferred']);
        $this->assertSame('4', (string) $restoredWait);
        $this->assertFalse($this->pdo->inTransaction());
        $this->assertNull($this->row($fx['id'])['last_queried_at']);
        $this->assertSame(0, $this->countFor('payment_notifications', 'transaction_id', $fx['id']));
    }

    public function testQueryFinancialWriteDoesNotWaitPastRunBudget(): void
    {
        $incoming = $this->attempt();
        $other = $this->attempt();
        $otherBefore = $this->row($other['id']);
        $gatewayId = 'query-budget-' . bin2hex(random_bytes(8));
        $coordinator = $this->secondary();
        $coordinator->beginTransaction();
        $coordinator->query('SELECT id FROM showtimes WHERE id=' . $other['showtimeId'] . ' FOR UPDATE');
        $coordinator->query('SELECT id FROM bookings WHERE id=' . $other['booking_id'] . ' FOR UPDATE');
        $coordinator->query('SELECT id FROM payment_transactions WHERE booking_id=' . $other['booking_id'] . ' ORDER BY id FOR UPDATE');
        $coordinator->prepare('UPDATE payment_transactions SET gateway_transaction_id=? WHERE id=?')->execute([$gatewayId, $other['id']]);
        $originalWait = $this->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout=4');
        $caught = null;
        $run = null;
        try {
            $started = hrtime(true);
            try {
                $run = $this->reconciler(static fn (): QueryResult => new QueryResult('captured', 75000, [], $gatewayId))->run(1, 6);
            } catch (\PDOException $e) { $caught = $e; }
            $elapsedMs = (hrtime(true) - $started) / 1_000_000;
            $restoredWait = $this->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        } finally {
            $coordinator->rollBack();
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout=' . (int) $originalWait);
        }
        $this->assertLessThan(6000, $elapsedMs, 'DML financial/query cũng không được chờ unique lock ngoài budget.');
        $this->assertNull($caught);
        $this->assertSame(1, $run['deferred']);
        $this->assertSame('4', (string) $restoredWait);
        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame($otherBefore, $this->row($other['id']));
        $this->assertSame('pending', $this->row($incoming['id'])['status']);
        $this->assertNull($this->row($incoming['id'])['captured_amount_vnd']);
        $this->assertNull($this->row($incoming['id'])['last_queried_at']);
        $this->assertSame(0, $this->countFor('payment_notifications', 'transaction_id', $incoming['id']));
    }

    public function testClaimRollsBackWhenDeadlinePassesAfterShowtimeMutex(): void
    {
        $fx = $this->attempt();
        $before = $this->row($fx['id']);
        $fault = $this->faultConnection();
        $originalWait = $fault->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        $fault->afterExecute('/from `showtimes`.*for update/s', static function (): void { usleep(6100000); });
        $database = LaravelConnection::reusing($fault);
        $calls = 0;
        $registry = $this->registry(function () use (&$calls): QueryResult { $calls++; return new QueryResult('captured', 75000, []); });
        $run = (new PaymentReconciler($database, $registry, new PaymentService($database, $registry, $this->vault)))->run(1, 6);
        $this->assertSame($before, $this->row($fx['id']), 'Mutex trả về sau deadline không được claim hoặc ghi audit.');
        $this->assertSame(0, $run['claimed']);
        $this->assertSame(0, $calls);
        $this->assertSame(1, $fault->rollbackCallCount());
        $this->assertFalse($fault->inTransaction());
        $this->assertSame($originalWait, $fault->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn());
    }

    public function testClaimDoesNotCommitWritesAfterBudgetRunsOut(): void
    {
        $fx = $this->attempt();
        $before = $this->row($fx['id']);
        $fault = $this->faultConnection();
        $fault->afterExecute('/UPDATE payment_transactions SET reconcile_locked_by=/', static function (): void { usleep(6100000); });
        $database = LaravelConnection::reusing($fault);
        $registry = $this->registry();
        $run = (new PaymentReconciler($database, $registry, new PaymentService($database, $registry, $this->vault)))->run(1, 6);
        $this->assertSame($before, $this->row($fx['id']), 'Deadline qua trong transaction phải rollback, không commit lease muộn.');
        $this->assertSame(0, $run['claimed']);
        $this->assertSame(1, $fault->rollbackCallCount());
        $this->assertFalse($fault->inTransaction());
    }

    public function testRequeryWaitsFull30Seconds(): void
    {
        $fx = $this->attempt();
        $clock = $this->dbNow()->getTimestamp();
        try {
            $this->pdo->exec('SET timestamp=' . $clock . '.500000');
            $this->assertSame(1, $this->reconciler()->run()['queried']);
            $this->pdo->exec('SET timestamp=' . ($clock + 30) . '.499999');
            $this->assertSame(0, $this->reconciler()->run()['queried']);
            $this->pdo->exec('SET timestamp=' . ($clock + 30) . '.500000');
            $this->assertSame(1, $this->reconciler()->run()['queried']);
        } finally { $this->pdo->exec('SET timestamp=0'); }
    }

    public function testHorizonUsesFull24HoursAtMicrosecondPrecision(): void
    {
        $fx = $this->attempt();
        $clock = $this->dbNow()->getTimestamp();
        try {
            $this->pdo->exec('SET timestamp=' . $clock . '.500000');
            $this->pdo->prepare('UPDATE payment_transactions SET created_at=DATE_ADD(DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 24 HOUR),INTERVAL 1 MICROSECOND) WHERE id=?')->execute([$fx['id']]);
            $this->reconciler()->run();
            $this->assertSame('pending', $this->row($fx['id'])['reconciliation_state']);
            $this->pdo->prepare('UPDATE payment_transactions SET next_reconcile_at=NULL WHERE id=?')->execute([$fx['id']]);
            $this->pdo->exec('SET timestamp=' . $clock . '.500001');
            $this->reconciler()->run();
            $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);
            $this->assertSame(0, $this->countFor('refunds','transaction_id', $fx['id']));
        } finally { $this->pdo->exec('SET timestamp=0'); }
    }

    private function faultConnection(): FaultInjectingPdo
    {
        return new FaultInjectingPdo(sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT')),
            getenv('CINEMA_DB_USER'), getenv('CINEMA_DB_PASSWORD'));
    }

    private function secondary(): \PDO
    {
        return new \PDO(sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT')),
            getenv('CINEMA_DB_USER'), getenv('CINEMA_DB_PASSWORD'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    }

    private function countFor(string $table, string $column, int $id): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table} WHERE {$column}=" . $id)->fetchColumn();
    }

    private function registry(?\Closure $query = null): PaymentGatewayRegistry
    {
        $overrides = [];
        if ($query !== null) {
            $gateway = $this->createMock(PaymentGateway::class);
            $gateway->method('provider')->willReturn('fake');
            $gateway->method('merchantAccountCode')->willReturn('FAKE');
            $gateway->method('protocolVersion')->willReturn('fake-v1');
            $gateway->method('query')->willReturnCallback($query);
            $overrides['fake'] = $gateway;
        }
        return PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['fake'], 'fake' => ['secret' => self::SECRET]], 'test', $overrides);
    }

    private function reconciler(?\Closure $query = null): PaymentReconciler
    {
        $registry = $this->registry($query);
        return new PaymentReconciler($this->database, $registry, new PaymentService($this->database, $registry, $this->vault));
    }

    /** @return array<string,mixed> */
    private function attempt(): array
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $booking = (new BookingService(LaravelConnection::on($this->pdo)))->createFromHold($customer['sessionId'], $customer['userId'], $hold);
        $registry = $this->registry();
        $view = (new PaymentService($this->database, $registry, $this->vault))->startAttempt($booking['code'], 'fake', $customer['userId'], $customer['sessionId']);
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code=?');
        $statement->execute([$view['paymentCode']]);
        return $statement->fetch() + ['bookingCode' => $booking['code'], 'showtimeId' => $fx['showtimeId'], 'customer' => $customer, 'seats' => $fx['seats']];
    }

    private function row(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE id=?');
        $statement->execute([$id]);
        return $statement->fetch();
    }

    private function utc(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
