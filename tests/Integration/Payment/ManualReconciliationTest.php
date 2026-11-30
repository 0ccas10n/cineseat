<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Contracts\Payment\VerifiedNotification;
use App\Services\Audit\AuditActor;
use App\Services\Payment\ManualReconciliation;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReconciler;
use App\Services\Payment\RefundLedger;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\TestCase;

/**
 * Đối soát tay (M7 D7–D9): hỏi lại cổng, kết luận không thu, ghi nhận khoản thu, đóng review.
 *
 * @group integration
 */
final class ManualReconciliationTest extends TestCase
{
    use RefundFixtureTrait;

    private const REFERENCE = 'cong thanh toan 30/11 ho so 7';

    protected function setUp(): void
    {
        $this->setUpRefundFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownRefundFixture('ManualReconciliationTest');
    }

    public function testRequeueSchedulesNowAndReconcilerQueries(): void
    {
        $fx = $this->suspect();

        $this->manual()->requeue($fx['id'], $this->actor);

        $row = $this->row($fx['id']);
        $this->assertSame('pending', $row['reconciliation_state']);
        $this->assertNotNull($row['next_reconcile_at']);
        $this->assertSame(['payment_transaction.requeued'], $this->auditActions('payment_transaction', $fx['id']));
        $run = $this->reconcile();
        $this->assertSame([1, 1], [$run['claimed'], $run['queried']]);
        $this->assertNotNull($this->row($fx['id'])['last_queried_at']);
    }

    public function testRequeuedInconclusiveOldAttemptReturnsToManualReview(): void
    {
        $fx = $this->suspect();
        $this->pdo->prepare('UPDATE payment_transactions SET created_at = DATE_SUB(created_at, INTERVAL 25 HOUR) WHERE id = ?')
            ->execute([$fx['id']]);
        $this->manual()->requeue($fx['id'], $this->actor);

        $this->reconcile();

        $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);
    }

    public function testRequeueRejectsDisabledGatewayCapturedLeasedOrDeferredReview(): void
    {
        $disabled = $this->suspect();
        $this->assertRefused(PaymentException::ACTION_NOT_ALLOWED, fn () => $this->manual($this->noGateway())
            ->requeue($disabled['id'], $this->actor));

        $captured = $this->lateCapture();
        $this->assertRefused(PaymentException::ACTION_NOT_ALLOWED, fn () => $this->manual()->requeue($captured['id'], $this->actor));

        $this->lease($disabled['id']);
        $this->assertRefused(PaymentException::REVIEW_BUSY, fn () => $this->manual()->requeue($disabled['id'], $this->actor));

        $deferred = $this->suspect();
        $this->defer($deferred['id']);
        $this->assertRefused(PaymentException::ACTION_NOT_ALLOWED, fn () => $this->manual()->requeue($deferred['id'], $this->actor));
        // Đang chờ hỏi cổng thì không có gì để hỏi lại.
        $waiting = $this->attempt();
        $this->assertRefused(PaymentException::ACTION_NOT_ALLOWED, fn () => $this->manual()->requeue($waiting['id'], $this->actor));
        $this->assertRefused(PaymentException::ATTEMPT_NOT_FOUND, fn () => $this->manual()->requeue(999999999, $this->actor));
    }

    public function testDismissNeedsClosedBookingAndNoOpenReview(): void
    {
        $open = $this->attempt();
        $this->assertRefused(PaymentException::ACTION_NOT_ALLOWED, fn () => $this->manual($this->noGateway())
            ->dismiss($open['id'], self::REFERENCE, $this->actor));
        $this->cancel($open);
        // Cổng còn đang được hỏi thì để đối soát tự chốt.
        $this->assertRefused(PaymentException::ACTION_NOT_ALLOWED, fn () => $this->manual()
            ->dismiss($open['id'], self::REFERENCE, $this->actor));
        $reviewed = $this->suspect();
        $this->cancel($reviewed);
        $this->assertRefused(PaymentException::ACTION_NOT_ALLOWED, fn () => $this->manual()
            ->dismiss($reviewed['id'], self::REFERENCE, $this->actor));

        $this->manual($this->noGateway())->dismiss($open['id'], self::REFERENCE, $this->actor);

        $row = $this->row($open['id']);
        $this->assertSame(
            ['settled', null, null],
            [$row['reconciliation_state'], $row['next_reconcile_at'], $row['captured_amount_vnd']]
        );
        $this->assertContains($row['status'], ['failed', 'expired']);
        $this->assertSame(['payment_transaction.dismissed'], $this->auditActions('payment_transaction', $open['id']));
        $this->assertRefused(PaymentException::ACTION_NOT_ALLOWED, fn () => $this->manual($this->noGateway())
            ->dismiss($open['id'], self::REFERENCE, $this->actor));
    }

    public function testDismissClosesLegacyDeferredAttemptForGood(): void
    {
        $fx = $this->attempt();
        $this->cancel($fx);
        $this->notify($fx, 'old', 75000, VerifiedNotification::IGNORED);
        $this->defer($fx['id']);
        $this->pdo->prepare("UPDATE payment_transactions SET reconciliation_state = 'manual_review' WHERE id = ?")
            ->execute([$fx['id']]);

        $this->manual()->dismiss($fx['id'], self::REFERENCE, $this->actor);
        $this->reconcile();

        $this->assertSame('settled', $this->row($fx['id'])['reconciliation_state']);
    }

    public function testRecordCaptureRefusedWhilePendingPayment(): void
    {
        $fx = $this->suspect();

        $this->assertRefused(PaymentException::ACTION_NOT_ALLOWED, fn () => $this->capture($fx['id'], 75000));

        $this->assertNull($this->row($fx['id'])['captured_amount_vnd']);
    }

    public function testRecordCaptureReasonByBookingAndAmount(): void
    {
        $late = $this->suspect();
        $this->cancel($late);
        $refundId = $this->capture($late['id'], 75000);
        $this->assertCaptureRecorded($late['id'], $refundId, 75000, 'late_capture');
        // Review nghi ngờ cũ đã được kết luận.
        $old = $this->review($late['review']);
        $this->assertSame(['resolved', 'capture_recorded'], [$old['status'], $old['resolution_code']]);

        $short = $this->attempt();
        $this->cancel($short);
        $this->notify($short, 'mismatch', 70000, VerifiedNotification::FAILED);
        $refundId = $this->capture($short['id'], 70000);
        $this->assertCaptureRecorded($short['id'], $refundId, 70000, 'amount_mismatch');

        $first = $this->attempt();
        $this->notify($first, 'declined', 0, VerifiedNotification::FAILED);
        $this->pay($first);
        $second = $this->one('SELECT merchant_ref FROM payment_transactions WHERE booking_id = ? ORDER BY id DESC LIMIT 1', $first['booking_id']);
        $this->notify(['ref' => $second['merchant_ref']] + $first, 'won', 75000, VerifiedNotification::CAPTURED);
        $this->assertSame('confirmed', $this->bookingByCode($first['bookingCode'])['status']);
        $refundId = $this->capture($first['id'], 75000);
        $this->assertCaptureRecorded($first['id'], $refundId, 75000, 'duplicate_capture');
    }

    /** Một chứng từ thu chỉ được ghi một lần: ghi cho lượt thứ hai sẽ thành hai yêu cầu hoàn cho một khoản tiền. */
    public function testCaptureReferenceCannotBeUsedTwice(): void
    {
        $first = $this->attempt();
        $this->cancel($first);
        $second = $this->attempt();
        $this->cancel($second);
        $record = fn (array $fx, string $reference): int => $this->manual()
            ->recordCapture($fx['id'], 75000, $reference, $this->past(), $this->actor);
        $record($first, 'SAO KE 0001');
        // Hoàn xong ghi đè mã trên review: vẫn không được dùng lại.
        $refund = $this->refundsOf($first['id'])[0];
        $ledger = new \App\Services\Payment\RefundLedger(LaravelConnection::on($this->pdo));
        $ledger->approve((int) $refund['id'], 1, $this->actor);
        $ledger->markProcessing((int) $refund['id'], 2, $this->actor);
        $ledger->recordResult((int) $refund['id'], 3, 'succeeded', 'HOAN-1', 'bien nhan', $this->past(), $this->actor);

        foreach (['SAO KE 0001', 'sao ke 0001', ' SAO KE 0001 '] as $reference) {
            $this->assertRefused(PaymentException::DUPLICATE_REFERENCE, fn () => $record($second, $reference));
        }
        $this->assertSame([], $this->refundsOf($second['id']));
        $this->assertNull($this->row($second['id'])['captured_amount_vnd']);

        $record($second, 'SAO KE 0002');
        $this->assertCount(1, $this->refundsOf($second['id']));
    }

    /** Mã giao dịch cổng đã ghi cho lượt khác (kể cả lượt đã phát vé) cũng không làm chứng từ thu lần nữa. */
    public function testCaptureReferenceCannotBeAnotherAttemptsGatewayId(): void
    {
        $paid = $this->attempt();
        $this->paymentService()->applyVerified('fake', new VerifiedNotification($paid['ref'], 'BANK-9-' . $paid['id'], 75000,
            VerifiedNotification::CAPTURED, hash('sha256', $paid['ref'] . 'paid', true), null, []), 'paid', 'ipn');
        $other = $this->attempt();
        $this->cancel($other);

        $this->assertRefused(PaymentException::DUPLICATE_REFERENCE, fn () => $this->manual()
            ->recordCapture($other['id'], 75000, 'bank-9-' . $paid['id'], $this->past(), $this->actor));

        $this->assertSame([], $this->refundsOf($other['id']));
    }

    /** Chiều ngược: mã đã làm chứng từ thu tay cho lượt này, sau đó cổng báo đúng mã đó cho lượt khác. */
    public function testGatewayIdUsedAsManualEvidenceElsewhereIsHeld(): void
    {
        $recorded = $this->attempt();
        $this->cancel($recorded);
        $reference = 'BANK-REV-' . $recorded['id'];
        $this->manual()->recordCapture($recorded['id'], 75000, $reference, $this->past(), $this->actor);
        $closed = $this->attempt();
        $this->cancel($closed);
        $pending = $this->attempt();
        $byHand = $this->attempt();
        $this->cancel($byHand);
        $this->capture($byHand['id'], 75000);

        foreach ([$closed, $pending, $byHand] as $other) {
            $before = [$this->row($other['id'])['captured_amount_vnd'], $this->refundsOf($other['id'])];

            // Khác hoa thường vẫn là một mã.
            $this->assertSame('unknown_outcome', $this->transfer($other, strtolower($reference)));

            $row = $this->row($other['id']);
            $this->assertSame($before, [$row['captured_amount_vnd'], $this->refundsOf($other['id'])]);
            $this->assertNull($row['gateway_transaction_id']);
            $this->assertSame('manual_review', $row['reconciliation_state']);
            $this->assertCount(1, $this->all("SELECT id FROM payment_reviews WHERE transaction_id = ?
                AND reason = 'unknown_outcome' AND status = 'open'", $other['id']));
            $this->assertSame('replayed', $this->transfer($other, strtolower($reference)));
        }
        $this->assertSame('pending_payment', $this->bookingByCode($pending['bookingCode'])['status']);
        // Chính lượt đã ghi tay nhận mã đó là thông báo của cùng khoản tiền.
        $this->assertSame('replayed', $this->transfer($recorded, $reference));
    }

    /** Mã giao dịch chỉ duy nhất trong một tài khoản cổng: chứng từ ghi cho tài khoản khác không chặn khách. */
    public function testManualEvidenceOfAnotherMerchantAccountDoesNotBlockCapture(): void
    {
        $recorded = $this->attempt();
        $this->cancel($recorded);
        $this->pdo->prepare("UPDATE payment_transactions SET merchant_account_code = 'other-account' WHERE id = ?")
            ->execute([$recorded['id']]);
        $reference = 'BANK-ACC-' . $recorded['id'];
        $this->manual()->recordCapture($recorded['id'], 75000, $reference, $this->past(), $this->actor);
        $paid = $this->attempt();

        $this->assertSame('confirmed', $this->transfer($paid, $reference));
        $this->assertSame('confirmed', $this->bookingByCode($paid['bookingCode'])['status']);
    }

    public function testRecordCaptureIssuesNoTicketAndKeepsSeats(): void
    {
        $fx = $this->attempt();
        $this->cancel($fx);
        $seats = $this->all('SELECT * FROM showtime_seats WHERE showtime_id = ? ORDER BY seat_id', $fx['showtimeId']);

        $this->capture($fx['id'], 75000);

        $this->assertSame($seats, $this->all('SELECT * FROM showtime_seats WHERE showtime_id = ? ORDER BY seat_id', $fx['showtimeId']));
        $this->assertSame([], $this->all('SELECT * FROM tickets WHERE booking_id = ?', $fx['booking_id']));
        $this->assertSame('cancelled', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame(['payment_transaction.capture_recorded'], $this->auditActions('payment_transaction', $fx['id']));
        $this->assertRefused(PaymentException::ACTION_NOT_ALLOWED, fn () => $this->capture($fx['id'], 75000));
        $this->assertCount(1, $this->refundsOf($fx['id']));
    }

    public function testWebhookAfterManualCaptureIsReplayed(): void
    {
        $fx = $this->attempt();
        $this->cancel($fx);
        $this->capture($fx['id'], 75000);
        $notification = new VerifiedNotification($fx['ref'], 'BANK-1', 75000, VerifiedNotification::CAPTURED,
            hash('sha256', $fx['ref'] . 'webhook', true), null, []);

        $outcome = $this->paymentService()->applyVerified('fake', $notification, 'webhook', 'ipn');

        $this->assertSame('replayed', $outcome->outcome);
        $this->assertCount(1, $this->refundsOf($fx['id']));
        $this->assertCount(1, $this->all('SELECT id FROM payment_reviews WHERE transaction_id = ?', $fx['id']));
    }

    public function testStartInvestigationOnlyFromOpen(): void
    {
        $fx = $this->suspect();

        $this->manual()->startInvestigation($fx['review'], $this->actor);

        $this->assertSame('investigating', $this->review($fx['review'])['status']);
        $this->assertSame(['payment_review.investigating'], $this->auditActions('payment_review', $fx['review']));
        $this->assertRefused(PaymentException::REVIEW_NOT_RESOLVABLE, fn () => $this->manual()
            ->startInvestigation($fx['review'], $this->actor));
        $this->assertRefused(PaymentException::REVIEW_NOT_FOUND, fn () => $this->manual()
            ->startInvestigation(999999999, $this->actor));
    }

    public function testManualResolveCodesPerCase(): void
    {
        $uncaptured = $this->suspect();
        $this->assertNotResolvable($uncaptured['review'], 'no_extra_funds');
        $this->resolveAs($uncaptured['review'], 'confirmed_not_captured');
        $review = $this->review($uncaptured['review']);
        $this->assertSame(
            ['resolved', 'confirmed_not_captured', self::REFERENCE, $this->actor->userId],
            [$review['status'], $review['resolution_code'], $review['action_reference'], (int) $review['resolved_by']]
        );
        $this->assertNotResolvable($uncaptured['review'], 'confirmed_not_captured');

        $money = $this->lateCapture();
        foreach (['confirmed_not_captured', 'no_extra_funds', 'extra_funds_returned_externally', 'refunded'] as $code) {
            $this->assertNotResolvable($money['review'], $code);
        }
        $this->notify($money, 'second-signal', 74000, VerifiedNotification::CAPTURED);
        $conflict = (int) $this->one(
            "SELECT id FROM payment_reviews WHERE transaction_id = ? AND reason = 'unknown_outcome'",
            $money['id']
        )['id'];
        $this->assertNotResolvable($conflict, 'confirmed_not_captured');

        $this->resolveAs($conflict, 'extra_funds_returned_externally');

        $this->assertSame('resolved', $this->review($conflict)['status']);
        $this->assertSame('open', $this->review($money['review'])['status']);
        $this->assertSame('manual_review', $this->row($money['id'])['reconciliation_state']);
        $this->assertRefused(PaymentException::REVIEW_NOT_FOUND, fn () => $this->resolveAs(999999999, 'no_extra_funds'));
    }

    public function testWinningAttemptReviewClosableWithNoExtraFunds(): void
    {
        $fx = $this->attempt();
        $this->notify($fx, 'odd', 76000, VerifiedNotification::FAILED);
        $this->notify($fx, 'paid', 75000, VerifiedNotification::CAPTURED);
        $review = (int) $this->one('SELECT id FROM payment_reviews WHERE transaction_id = ?', $fx['id'])['id'];
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
        $tickets = $this->all('SELECT * FROM tickets WHERE booking_id = ?', $fx['booking_id']);
        $this->assertNotResolvable($review, 'extra_funds_returned_externally');

        $this->resolveAs($review, 'no_extra_funds');

        $this->assertSame(['resolved', 'no_extra_funds'], [$this->review($review)['status'], $this->review($review)['resolution_code']]);
        $this->assertSame('settled', $this->row($fx['id'])['reconciliation_state']);
        $this->assertSame('confirmed', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame($tickets, $this->all('SELECT * FROM tickets WHERE booking_id = ?', $fx['booking_id']));
        $this->assertSame(['payment_review.resolved'], $this->auditActions('payment_review', $review));
    }

    public function testConflictReviewOfUntrackedCaptureNeedsRefundFirst(): void
    {
        $fx = $this->unbackedCapture();
        foreach (['no_extra_funds', 'extra_funds_returned_externally'] as $code) {
            $this->assertNotResolvable($fx['review'], $code);
        }
        $ledger = new RefundLedger(LaravelConnection::on($this->pdo));
        $refund = $ledger->request($fx['id'], 'thu mà không phát vé', $this->actor);
        $ledger->approve($refund, 1, $this->actor);
        $ledger->markProcessing($refund, 2, $this->actor);
        $this->assertNotResolvable($fx['review'], 'no_extra_funds');
        $ledger->recordResult($refund, 3, 'succeeded', 'R-UNBACKED', 'ticket', $this->past(), $this->actor);

        $this->resolveAs($fx['review'], 'no_extra_funds');

        $this->assertSame('resolved', $this->review($fx['review'])['status']);
        $this->assertSame('settled', $this->row($fx['id'])['reconciliation_state']);
    }

    public function testSecondTransferAfterManualCaptureOpensReview(): void
    {
        $fx = $this->attempt();
        $this->cancel($fx);
        $this->capture($fx['id'], 75000);

        $this->assertSame('replayed', $this->transfer($fx, 'BANK-1'));
        $this->assertSame('BANK-1', $this->row($fx['id'])['gateway_transaction_id']);
        $this->assertSame('replayed', $this->transfer($fx, 'BANK-1'));
        $this->assertSame('unknown_outcome', $this->transfer($fx, 'BANK-2'));
        $this->assertCount(1, $this->refundsOf($fx['id']));
    }

    public function testStaleViewCannotResolveReview(): void
    {
        $money = $this->lateCapture();
        $this->transfer($money, 'BANK-X', 74000);
        $conflict = (int) $this->one(
            "SELECT id FROM payment_reviews WHERE transaction_id = ? AND reason = 'unknown_outcome'",
            $money['id']
        )['id'];
        $seen = $this->latestNotification($money['id']);
        $this->transfer($money, 'BANK-Y', 73000);
        $this->assertRefused(PaymentException::STALE_VIEW, fn () => $this->resolveAs($conflict, 'no_extra_funds', $seen));
        $this->assertSame('open', $this->review($conflict)['status']);
        $this->resolveAs($conflict, 'no_extra_funds');

        $uncaptured = $this->suspect();
        $seen = $this->latestNotification($uncaptured['id']);
        $this->notify($uncaptured, 'suspect-new', 75000, VerifiedNotification::SUSPECT);
        $this->assertRefused(PaymentException::STALE_VIEW, fn () => $this->resolveAs(
            $uncaptured['review'], 'confirmed_not_captured', $seen
        ));
        $this->assertSame('open', $this->review($uncaptured['review'])['status']);
    }

    public function testClosingLastReviewReleasesLegacyDeferredAttempt(): void
    {
        $fx = $this->attempt();
        $this->notify($fx, 'odd', 76000, VerifiedNotification::FAILED);
        $this->defer($fx['id']);
        $this->notify($fx, 'paid', 75000, VerifiedNotification::CAPTURED);
        $review = (int) $this->one('SELECT id FROM payment_reviews WHERE transaction_id = ?', $fx['id'])['id'];

        $this->resolveAs($review, 'no_extra_funds');
        $this->reconcile();

        $this->assertSame('settled', $this->row($fx['id'])['reconciliation_state']);
    }

    public function testClosingUncapturedReviewReleasesLegacyDeferredAttempt(): void
    {
        $fx = $this->suspect();
        $this->defer($fx['id']);

        $this->resolveAs($fx['review'], 'confirmed_not_captured');
        $this->reconcile();

        $this->assertSame('settled', $this->row($fx['id'])['reconciliation_state']);
    }

    public function testNewEvidenceReopensManuallyResolvedReview(): void
    {
        $fx = $this->suspect();
        $this->resolveAs($fx['review'], 'confirmed_not_captured');

        $this->notify($fx, 'suspect-again', 75000, VerifiedNotification::SUSPECT);

        $this->assertSame('open', $this->review($fx['review'])['status']);
    }

    public function testLeasedAttemptIsBusyAndInputIsValidated(): void
    {
        $fx = $this->attempt();
        $this->cancel($fx);
        foreach ([
            fn () => $this->manual()->recordCapture($fx['id'], 0, self::REFERENCE, $this->past(), $this->actor),
            fn () => $this->manual()->recordCapture($fx['id'], 75000, '  ', $this->past(), $this->actor),
            fn () => $this->manual()->recordCapture($fx['id'], 75000, str_repeat('a', 129), $this->past(), $this->actor),
            fn () => $this->manual()->recordCapture($fx['id'], 75000, self::REFERENCE, gmdate('Y-m-d H:i:s', time() + 3600), $this->actor),
            fn () => $this->manual()->recordCapture($fx['id'], 75000, self::REFERENCE, "2026-11-29 10:00:00\0", $this->actor),
            fn () => $this->manual($this->noGateway())->dismiss($fx['id'], "a\nb", $this->actor),
            fn () => $this->manual()->requeue($fx['id'], new AuditActor('system', null, null, null)),
        ] as $work) {
            $this->assertRefused(PaymentException::INVALID_INPUT, $work);
        }
        $this->lease($fx['id']);
        $this->assertRefused(PaymentException::REVIEW_BUSY, fn () => $this->capture($fx['id'], 75000));
        $this->assertRefused(PaymentException::REVIEW_BUSY, fn () => $this->manual($this->noGateway())
            ->dismiss($fx['id'], self::REFERENCE, $this->actor));
        $this->assertSame([], $this->refundsOf($fx['id']));
    }

    /** @return array<string,mixed> lượt chờ người đối soát vì cổng báo nghi ngờ, đơn còn chờ */
    private function suspect(): array
    {
        $fx = $this->attempt();
        $this->notify($fx, 'suspect', 75000, VerifiedNotification::SUSPECT);

        return $fx + ['review' => (int) $this->one('SELECT id FROM payment_reviews WHERE transaction_id = ?', $fx['id'])['id']];
    }

    private function manual(?PaymentGatewayRegistry $registry = null): ManualReconciliation
    {
        return new ManualReconciliation(LaravelConnection::on($this->pdo), $registry ?? $this->fakeRegistry());
    }

    private function noGateway(): PaymentGatewayRegistry
    {
        return PaymentGatewayRegistry::fromConfig(['enabled_providers' => []], 'test');
    }

    private function capture(int $attemptId, int $amount): int
    {
        return $this->manual()
            ->recordCapture($attemptId, $amount, self::REFERENCE . ' #' . $attemptId, $this->past(), $this->actor);
    }

    private function resolveAs(int $reviewId, string $code, ?int $seen = null): void
    {
        $seen ??= (int) ($this->all('SELECT MAX(n.id) AS id FROM payment_notifications n
            JOIN payment_reviews r ON r.transaction_id = n.transaction_id WHERE r.id = ?', $reviewId)[0]['id'] ?? 0);
        $this->manual()->resolveReview($reviewId, $code, self::REFERENCE, $seen, $this->actor);
    }

    private function latestNotification(int $attemptId): int
    {
        return (int) $this->one('SELECT MAX(id) AS id FROM payment_notifications WHERE transaction_id = ?', $attemptId)['id'];
    }

    private function transfer(array $fx, string $bankReference, int $amount = 75000): string
    {
        $notification = new VerifiedNotification($fx['ref'], $bankReference, $amount, VerifiedNotification::CAPTURED,
            hash('sha256', $fx['ref'] . $bankReference, true), null, []);

        return $this->paymentService()->applyVerified('fake', $notification, $bankReference, 'ipn')->outcome;
    }

    /** Đã thu, đơn không có vé, chỉ có review `unknown_outcome` (như khi pipeline thấy ghế lệch lúc xác nhận). */
    private function unbackedCapture(): array
    {
        $fx = $this->lateCapture();
        $this->pdo->prepare('DELETE FROM refunds WHERE transaction_id = ?')->execute([$fx['id']]);
        $this->pdo->prepare("UPDATE payment_reviews SET reason = 'unknown_outcome' WHERE id = ?")->execute([$fx['review']]);

        return $fx;
    }

    private function past(): string
    {
        return gmdate('Y-m-d H:i:s', time() - 60);
    }

    /** @return array<string,int> */
    private function reconcile(): array
    {
        $connection = LaravelConnection::on($this->pdo);

        return (new PaymentReconciler($connection, $this->fakeRegistry(), $this->paymentService()))->run();
    }

    private function lease(int $attemptId): void
    {
        $this->pdo->prepare("UPDATE payment_transactions SET reconcile_locked_by = 'worker',
            reconcile_locked_until = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 60 SECOND) WHERE id = ?")->execute([$attemptId]);
    }

    private function defer(int $attemptId): void
    {
        $this->pdo->prepare("UPDATE payment_notifications SET result_code = 'deferred_review' WHERE transaction_id = ?")
            ->execute([$attemptId]);
    }

    private function assertCaptureRecorded(int $attemptId, int $refundId, int $amount, string $reason): void
    {
        $row = $this->row($attemptId);
        $this->assertSame(
            ['succeeded', $amount, null, 'manual_review'],
            [$row['status'], (int) $row['captured_amount_vnd'], $row['gateway_transaction_id'], $row['reconciliation_state']]
        );
        $this->assertNotNull($row['provider_paid_at']);
        $refund = $this->refund($refundId);
        $this->assertSame(
            ['requested', $amount, $this->actor->userId, $attemptId],
            [$refund['status'], (int) $refund['amount_vnd'], (int) $refund['requested_by'], (int) $refund['transaction_id']]
        );
        $review = $this->review((int) $refund['review_id']);
        $this->assertSame(
            [$reason, 'open', self::REFERENCE . ' #' . $attemptId],
            [$review['reason'], $review['status'], $review['action_reference']]
        );
        $this->assertCount(1, $this->all(
            "SELECT id FROM payment_reviews WHERE transaction_id = ? AND status <> 'resolved'",
            $attemptId
        ));
    }

    private function assertNotResolvable(int $reviewId, string $code): void
    {
        $before = $this->review($reviewId);
        $this->assertRefused(PaymentException::REVIEW_NOT_RESOLVABLE, fn () => $this->resolveAs($reviewId, $code));
        $this->assertSame($before, $this->review($reviewId));
    }

    private function assertRefused(string $reason, callable $work): void
    {
        try {
            $work();
        } catch (PaymentException $e) {
            $this->assertSame($reason, $e->reason());
            $this->assertFalse($this->pdo->inTransaction());

            return;
        }
        $this->fail('Phải bị từ chối: ' . $reason);
    }
}
