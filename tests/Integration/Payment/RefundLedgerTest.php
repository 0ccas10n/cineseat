<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Tests\Support\LaravelConnection;
use App\Contracts\Payment\VerifiedNotification;
use App\Services\Audit\AuditActor;
use App\Services\Payment\RefundException;
use App\Services\Payment\RefundLedger;
use PHPUnit\Framework\TestCase;

/**
 * Sổ hoàn tiền bù trừ (M7 D3–D7, R02–R08) trên DB verify.
 *
 * @group integration
 */
final class RefundLedgerTest extends TestCase
{
    use RefundFixtureTrait;

    protected function setUp(): void
    {
        $this->setUpRefundFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownRefundFixture('RefundLedgerTest');
    }

    public function testRequestUsesRemainingCapture(): void
    {
        $fx = $this->lateCapture();
        $this->ledger()->cancel($fx['refund'], 1, 'sai yêu cầu', $this->actor);
        $this->external($fx['id'], 25000, 'EXT-1');

        $id = $this->ledger()->request($fx['id'], 'hoàn phần còn lại', $this->actor);

        $row = $this->refund($id);
        $this->assertSame(
            [50000, 'requested', $this->actor->userId, $fx['review'], 'hoàn phần còn lại', 'manual'],
            [(int) $row['amount_vnd'], $row['status'], (int) $row['requested_by'], (int) $row['review_id'], $row['reason'], $row['execution_mode']]
        );
        $this->assertSame(['refund.requested'], $this->auditActions('refund', $id));
    }

    /** Số người yêu cầu đã xem khác số sổ sẽ ghi: từ chối, không ghi gì. */
    public function testRequestRejectsStaleExpectedAmount(): void
    {
        $fx = $this->lateCapture();
        $ledger = new \App\Services\Payment\RefundLedger(\App\Tests\Support\LaravelConnection::on($this->pdo));
        $ledger->cancel($fx['refund'], 1, 'tạo lại', $this->actor);
        $ledger->recordExternal($fx['id'], 25000, 'EXT-SEEN', 'biên nhận', gmdate('Y-m-d H:i:s', time() - 60), $this->actor);

        try {
            $ledger->request($fx['id'], 'x', $this->actor, 75000);
            $this->fail('Phải từ chối số đã cũ.');
        } catch (\App\Services\Payment\RefundException $e) {
            $this->assertSame('stale_version', $e->reason());
        }
        $this->assertCount(2, $this->refundsOf($fx['id']));

        $this->assertSame(50000, (int) $this->refund($ledger->request($fx['id'], 'x', $this->actor, 50000))['amount_vnd']);
    }

    /** Đã hoàn đủ trong lúc người yêu cầu còn xem số cũ: vẫn là dữ liệu cũ, không phải vượt hạn mức. */
    public function testRequestAfterFullRefundReportsStaleAmount(): void
    {
        $fx = $this->lateCapture();
        $ledger = new \App\Services\Payment\RefundLedger(\App\Tests\Support\LaravelConnection::on($this->pdo));
        $ledger->recordExternal($fx['id'], 75000, 'EXT-FULL', 'biên nhận', gmdate('Y-m-d H:i:s', time() - 60), $this->actor);

        try {
            $ledger->request($fx['id'], 'x', $this->actor, 75000);
            $this->fail('Phải từ chối.');
        } catch (\App\Services\Payment\RefundException $e) {
            $this->assertSame('stale_version', $e->reason());
        }
    }

    /** Chuyển thiếu: ghi thất bại và khoản đã chuyển trong một transaction, hạn mức không hở ra giữa chừng. */
    public function testFailedWithTransferredAmountRecordsBothAtOnce(): void
    {
        [$fx, $ledger] = $this->sending();
        $at = gmdate('Y-m-d H:i:s', time() - 60);
        $record = fn () => $ledger->recordResult($fx['refund'], 3, 'failed', 'PART-1', 'chuyển thiếu', $at, $this->actor, 40000);

        $record();
        // `failed` không gắn được số đã chuyển với dòng yêu cầu: gửi lại (đúng hay khác số) đều không báo thành công.
        $this->assertRefused('invalid_state', $record);
        $this->assertRefused('invalid_state',
            fn () => $ledger->recordResult($fx['refund'], 3, 'failed', null, 'chuyển thiếu', null, $this->actor));

        $rows = $this->refundsOf($fx['id']);
        $this->assertSame(
            [['failed', 75000, null], ['succeeded', 40000, 'PART-1']],
            array_map(static fn (array $row): array => [$row['status'], (int) $row['amount_vnd'], $row['provider_refund_id']], $rows)
        );
        $this->assertSame(['refund.external_recorded'], $this->auditActions('refund', (int) $rows[1]['id']));
        $this->assertSame(35000, (int) $this->refund($ledger->request($fx['id'], 'phần còn lại', $this->actor, 35000))['amount_vnd']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badTransfers')]
    public function testBadTransferredAmountWritesNothing(string $outcome, int $transferred, ?string $id, string $reason): void
    {
        [$fx, $ledger] = $this->sending();

        try {
            $ledger->recordResult($fx['refund'], 3, $outcome, $id, 'chứng từ', gmdate('Y-m-d H:i:s', time() - 60),
                $this->actor, $transferred);
            $this->fail('Phải từ chối.');
        } catch (\App\Services\Payment\RefundException $e) {
            $this->assertSame($reason, $e->reason());
        }

        $this->assertCount(1, $this->refundsOf($fx['id']));
        $this->assertSame('processing', $this->refund($fx['refund'])['status']);
    }

    public static function badTransfers(): array
    {
        return [
            'đúng số yêu cầu thì là thành công' => ['failed', 75000, 'P', 'invalid_input'],
            'vượt tiền thu' => ['failed', 75001, 'P', 'over_limit'],
            'số âm' => ['failed', -1, 'P', 'invalid_input'],
            'kèm kết quả thành công' => ['succeeded', 1000, 'P', 'invalid_input'],
            'thiếu mã giao dịch' => ['failed', 1000, null, 'evidence_required'],
            'khai chưa chuyển nhưng có mã và giờ' => ['failed', 0, 'P', 'invalid_input'],
            'chưa rõ nhưng có mã và giờ' => ['unknown', 0, 'P', 'invalid_input'],
        ];
    }

    /** @return array{0:array<string,mixed>,1:\App\Services\Payment\RefundLedger} yêu cầu 75.000đ đang chuyển, version 3 */
    private function sending(): array
    {
        $fx = $this->lateCapture();
        $ledger = new \App\Services\Payment\RefundLedger(\App\Tests\Support\LaravelConnection::on($this->pdo));
        $ledger->approve($fx['refund'], 1, $this->actor);
        $ledger->markProcessing($fx['refund'], 2, $this->actor);

        return [$fx, $ledger];
    }

    /** Chỉ người đã bắt đầu chuyển được nói "không chuyển được": người khác nhả chỗ thì tiền có thể đi hai lần. */
    public function testOnlyExecutorMayRecordFailure(): void
    {
        [$fx, $ledger] = $this->sending();
        $other = new \App\Services\Audit\AuditActor('staff', $this->makeCustomer()['userId'], null, null);

        foreach ([[0, null, null], [40000, 'P-OTHER', gmdate('Y-m-d H:i:s', time() - 60)]] as [$moved, $id, $at]) {
            try {
                $ledger->recordResult($fx['refund'], 3, 'failed', $id, 'chứng từ', $at, $other, $moved);
                $this->fail('Phải từ chối.');
            } catch (\App\Services\Payment\RefundException $e) {
                $this->assertSame('not_executor', $e->reason());
            }
        }
        $this->assertCount(1, $this->refundsOf($fx['id']));
        // Người khác vẫn được ghi "chưa rõ": chỗ vẫn giữ; rồi cũng không được chốt thất bại.
        $ledger->recordResult($fx['refund'], 3, 'unknown', null, null, null, $other);
        try {
            $ledger->recordResult($fx['refund'], 4, 'failed', null, 'chứng từ', null, $other);
            $this->fail('Phải từ chối.');
        } catch (\App\Services\Payment\RefundException $e) {
            $this->assertSame('not_executor', $e->reason());
        }

        $ledger->recordResult($fx['refund'], 4, 'failed', null, 'chứng từ', null, $this->actor);

        $this->assertSame('failed', $this->refund($fx['refund'])['status']);
    }

    public function testSecondOpenRequestRejected(): void
    {
        $fx = $this->lateCapture();

        $this->assertRefused('active_refund_exists', fn () => $this->ledger()->request($fx['id'], 'lần hai', $this->actor));

        $this->assertCount(1, $this->refundsOf($fx['id']));
    }

    public function testWinningPaymentRejectedOnRequestApproveExternal(): void
    {
        $fx = $this->confirmed();
        $this->assertRefused('winning_payment', fn () => $this->ledger()->request($fx['id'], 'x', $this->actor));
        $this->assertRefused('winning_payment', fn () => $this->external($fx['id'], 1000, 'EXT-W'));
        $forced = $this->forceRequested($fx['id'], 75000);
        $this->assertRefused('winning_payment', fn () => $this->ledger()->approve($forced, 1, $this->actor));
        $this->assertSame('requested', $this->refund($forced)['status']);
        $this->assertCount(1, $this->refundsOf($fx['id']));
    }

    public function testUncapturedAndUnknownTargetsRejected(): void
    {
        $fx = $this->attempt();
        $this->assertRefused('not_captured', fn () => $this->ledger()->request($fx['id'], 'x', $this->actor));
        $this->assertRefused('not_captured', fn () => $this->external($fx['id'], 1000, 'EXT-N'));
        $this->assertRefused('not_found', fn () => $this->ledger()->request(999999999, 'x', $this->actor));
        $this->assertRefused('not_found', fn () => $this->ledger()->approve(999999999, 1, $this->actor));
    }

    public function testApproveSetsApproverAndMarksReviewRefundRequired(): void
    {
        $fx = $this->lateCapture();

        $this->ledger()->approve($fx['refund'], 1, $this->actor);

        $row = $this->refund($fx['refund']);
        $this->assertSame(['approved', $this->actor->userId, 2], [$row['status'], (int) $row['approved_by'], (int) $row['version']]);
        $this->assertSame('refund_required', $this->review($fx['review'])['status']);
        $this->assertSame(['refund.approved'], $this->auditActions('refund', $fx['refund']));
        $this->assertSame(['payment_review.refund_required'], $this->auditActions('payment_review', $fx['review']));
        $audit = $this->one("SELECT * FROM audit_logs WHERE entity_type = 'refund' AND entity_id = ?", $fx['refund']);
        $this->assertStringContainsString('late_capture', (string) $audit['after_safe']);
    }

    public function testEvidenceTextStaysOutOfAudit(): void
    {
        $fx = $this->lateCapture();
        $this->processing($fx['refund']);
        $this->settle($fx['refund'], 'succeeded', 'R-AUD', 'sao ke 0123456789', $this->past());

        $rows = $this->all("SELECT * FROM audit_logs WHERE entity_type = 'refund' AND entity_id = ?", $fx['refund']);
        $this->assertStringNotContainsString('0123456789', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    public function testOnlyStaffActorAccepted(): void
    {
        $fx = $this->lateCapture();
        $system = new AuditActor('system', null, null, null);
        foreach ([
            fn () => $this->ledger()->approve($fx['refund'], 1, $system),
            fn () => $this->ledger()->cancel($fx['refund'], 1, 'x', $system),
            fn () => $this->ledger()->recordExternal($fx['id'], 1, 'EXT-S', 'x', $this->past(), $system),
            fn () => $this->ledger()->approve($fx['refund'], 1, new AuditActor('user', $this->actor->userId, null, null)),
        ] as $work) {
            $this->assertRefused('invalid_input', $work);
        }
        $this->assertCount(1, $this->refundsOf($fx['id']));
    }

    /** Chuyển thiếu: không ghi `succeeded`; ghi `failed`, nhập khoản đã chuyển, rồi yêu cầu phần còn lại. */
    public function testShortTransferIsRecordedAsExternalAmount(): void
    {
        $fx = $this->lateCapture();
        $this->processing($fx['refund']);
        $this->settle($fx['refund'], 'failed', null, 'chi chuyen 30000');
        $this->external($fx['id'], 30000, 'EXT-SHORT');

        $rest = $this->ledger()->request($fx['id'], 'phần còn thiếu', $this->actor);

        $this->assertSame(45000, (int) $this->refund($rest)['amount_vnd']);
        $this->assertNotSame('resolved', $this->review($fx['review'])['status']);
    }

    /** Tín hiệu mâu thuẫn tới sau khi đã hoàn đủ: review mới thuộc loại đóng tay được, review tiền giữ nguyên. */
    public function testLateFailedMismatchAfterFullRefundDoesNotReopenMoneyReview(): void
    {
        $fx = $this->lateCapture();
        $this->processing($fx['refund']);
        $this->settle($fx['refund'], 'succeeded', 'R-LATE', 'ticket', $this->past());

        $outcome = $this->notify($fx, 'failed-after-refund', 76000, VerifiedNotification::FAILED);

        // Phản hồi cho cổng vẫn là lệch tiền (M3a D4); chỉ loại review đổi.
        $this->assertSame('amount_mismatch', $outcome->outcome);

        $reviews = $this->all('SELECT reason, status FROM payment_reviews WHERE transaction_id = ? ORDER BY id', $fx['id']);
        $this->assertSame(
            [['late_capture', 'resolved'], ['unknown_outcome', 'open']],
            array_map(static fn (array $r): array => [$r['reason'], $r['status']], $reviews)
        );
    }

    /** Tiền đã về khách: thông báo `deferred_review` cũ không được giữ lượt trong hàng đối soát tay mãi. */
    public function testFullRefundReleasesLegacyDeferredAttempt(): void
    {
        $fx = $this->lateCapture();
        $this->pdo->prepare("UPDATE payment_notifications SET result_code = 'deferred_review' WHERE transaction_id = ?")
            ->execute([$fx['id']]);
        $this->processing($fx['refund']);

        $this->settle($fx['refund'], 'succeeded', 'R-DEF', 'ticket', $this->past());

        $this->assertSame('resolved', $this->review($fx['review'])['status']);
        $this->assertSame('settled', $this->row($fx['id'])['reconciliation_state']);
        $this->assertSame([], $this->all(
            "SELECT id FROM payment_notifications WHERE transaction_id = ? AND result_code = 'deferred_review'",
            $fx['id']
        ));
    }

    public function testApproveRejectsWhenReservedSumExceedsCapture(): void
    {
        $fx = $this->lateCapture();
        $second = $this->forceRequested($fx['id'], 1);
        $this->ledger()->approve($fx['refund'], 1, $this->actor);

        $this->assertRefused('over_limit', fn () => $this->ledger()->approve($second, 1, $this->actor));

        $this->assertSame('requested', $this->refund($second)['status']);
    }

    public function testUnknownKeepsReservation(): void
    {
        $fx = $this->lateCapture();
        $this->processing($fx['refund']);
        $this->settle($fx['refund'], 'unknown');

        $this->assertSame('unknown', $this->refund($fx['refund'])['status']);
        $this->assertRefused('active_refund_exists', fn () => $this->ledger()->request($fx['id'], 'gửi lại', $this->actor));
        $this->assertRefused('over_limit', fn () => $this->external($fx['id'], 1, 'EXT-U'));
        $this->assertSame('refund_required', $this->review($fx['review'])['status']);
    }

    public function testSucceededRequiresRefundIdEvidenceAndPastTime(): void
    {
        $fx = $this->lateCapture();
        $this->ledger()->approve($fx['refund'], 1, $this->actor);
        // Chưa đánh dấu đang xử lý thì không có kết quả để ghi.
        $this->assertRefused('invalid_state', fn () => $this->settle($fx['refund'], 'succeeded', 'R-1', 'ticket 1', $this->past()));
        $this->ledger()->markProcessing($fx['refund'], 2, $this->actor);

        foreach ([
            [null, 'ticket', $this->past()],
            ['R-1', null, $this->past()],
            ['R-1', 'ticket', null],
            ['R-1', 'ticket', gmdate('Y-m-d H:i:s', time() + 3600)],
            ['R-1', 'ticket', '2026-13-40 00:00:00'],
            // Byte NUL làm PHP ném ValueError nếu tới được hàm parse.
            ['R-1', 'ticket', "2026-11-29 10:00:00\0"],
            ['R-1', 'ticket', '2026-11-29T10:00:00Z'],
            [str_repeat('a', 65), 'ticket', $this->past()],
            ['R-1', "a\nb", $this->past()],
        ] as [$ref, $evidence, $at]) {
            $this->assertRefused('evidence_required', fn () => $this->settle($fx['refund'], 'succeeded', $ref, $evidence, $at));
        }
        $this->assertRefused('evidence_required', fn () => $this->settle($fx['refund'], 'failed'));
        $this->assertRefused('invalid_input', fn () => $this->settle($fx['refund'], 'approved', 'R-1', 'ticket', $this->past()));

        $this->assertSame('processing', $this->refund($fx['refund'])['status']);
    }

    public function testRefundCannotPredateCustomerPayment(): void
    {
        $fx = $this->lateCapture();
        $paid = time() - 600;
        $this->pdo->prepare('UPDATE payment_transactions SET provider_paid_at = ? WHERE id = ?')
            ->execute([gmdate('Y-m-d H:i:s', $paid) . '.500000', $fx['id']]);
        $early = gmdate('Y-m-d H:i:s', $paid - 1);

        $this->assertRefused('evidence_required', fn () => $this->ledger()
            ->recordExternal($fx['id'], 75000, 'EXT-EARLY', 'sao kê', $early, $this->actor));
        $this->processing($fx['refund']);
        $this->assertRefused('evidence_required', fn () => $this->settle($fx['refund'], 'succeeded', 'R-EARLY', 'ticket', $early));
        $this->assertRefused('evidence_required', fn () => $this->ledger()->recordResult($fx['refund'],
            (int) $this->refund($fx['refund'])['version'], 'failed', 'P-EARLY', 'chuyển thiếu', $early, $this->actor, 40000));
        $this->assertSame('processing', $this->refund($fx['refund'])['status']);
        $this->assertCount(1, $this->refundsOf($fx['id']));

        // Form chỉ nhập tới giây: cùng giây với giờ khách trả vẫn được nhận.
        $this->settle($fx['refund'], 'succeeded', 'R-SAME', 'ticket', gmdate('Y-m-d H:i:s', $paid));
        $this->assertSame('succeeded', $this->refund($fx['refund'])['status']);
    }

    public function testReplaySameResultIsNoopAndOtherRowSameIdConflicts(): void
    {
        $fx = $this->lateCapture();
        $this->processing($fx['refund']);
        $at = $this->past();
        $this->settle($fx['refund'], 'succeeded', 'R-77', 'ticket 77', $at);
        $before = $this->refund($fx['refund']);

        $this->ledger()->recordResult($fx['refund'], 1, 'succeeded', 'R-77', 'ticket 77', $at, $this->actor);

        $this->assertSame($before, $this->refund($fx['refund']));
        $this->assertCount(3, $this->auditActions('refund', $fx['refund']));
        $this->assertRefused('invalid_state', fn () => $this->settle($fx['refund'], 'succeeded', 'R-77', 'khác', $at));

        $other = $this->lateCapture();
        $this->processing($other['refund']);
        $this->assertRefused('duplicate_refund_id', fn () => $this->settle($other['refund'], 'succeeded', 'R-77', 'ticket', $at));
        $this->assertSame('processing', $this->refund($other['refund'])['status']);
    }

    public function testExternalReplayReturnsSameRowAndForeignIdConflicts(): void
    {
        $fx = $this->lateCapture();
        $at = $this->past();
        $first = $this->ledger()->recordExternal($fx['id'], 75000, 'EXT-9', 'sao kê 9', $at, $this->actor);

        $this->assertSame($first, $this->ledger()->recordExternal($fx['id'], 75000, 'EXT-9', 'sao kê 9', $at, $this->actor));
        $this->assertCount(2, $this->refundsOf($fx['id']));
        $this->assertRefused('duplicate_refund_id', fn () => $this->ledger()->recordExternal($fx['id'], 1, 'EXT-9', 'sao kê 9', $at, $this->actor));

        $other = $this->lateCapture();
        $this->assertRefused('duplicate_refund_id', fn () => $this->external($other['id'], 75000, 'EXT-9'));
    }

    public function testFailedAllowsNewRequestWithNewRef(): void
    {
        $fx = $this->lateCapture();
        $this->processing($fx['refund']);
        $this->settle($fx['refund'], 'unknown');
        $this->settle($fx['refund'], 'failed', null, 'ngân hàng từ chối');
        $failed = $this->refund($fx['refund']);
        $this->assertSame(['failed', null, 'ngân hàng từ chối'], [$failed['status'], $failed['provider_refund_id'], $failed['evidence_reference']]);

        $next = $this->refund($this->ledger()->request($fx['id'], 'gửi lại', $this->actor));

        $this->assertSame(75000, (int) $next['amount_vnd']);
        $this->assertNotSame($failed['refund_ref'], $next['refund_ref']);
        $this->assertNotSame('resolved', $this->review($fx['review'])['status']);
    }

    public function testFullRefundResolvesCaptureReviews(): void
    {
        $fx = $this->lateCapture();
        $extra = $this->forceRequested($fx['id'], 75000);
        $this->processing($fx['refund']);
        $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);

        $this->settle($fx['refund'], 'succeeded', 'R-FULL', 'ticket full', $this->past());

        $done = $this->refund($fx['refund']);
        $this->assertSame(
            ['succeeded', 'R-FULL', $this->actor->userId],
            [$done['status'], $done['provider_refund_id'], (int) $done['executed_by']]
        );
        $this->assertNotNull($done['provider_refunded_at']);
        $this->assertNotNull($done['confirmed_at']);
        $review = $this->review($fx['review']);
        $this->assertSame(
            ['resolved', 'refunded', 'R-FULL', $this->actor->userId],
            [$review['status'], $review['resolution_code'], $review['action_reference'], (int) $review['resolved_by']]
        );
        $this->assertSame('cancelled', $this->refund($extra)['status']);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['succeeded', 75000, 'settled'],
            [$row['status'], (int) $row['captured_amount_vnd'], $row['reconciliation_state']]
        );
        $this->assertSame('cancelled', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame(
            ['payment_review.refund_required', 'payment_review.resolved'],
            $this->auditActions('payment_review', $fx['review'])
        );
        // Đã thành công thì không đổi được nữa.
        $this->assertRefused('invalid_state', fn () => $this->ledger()->cancel($fx['refund'], (int) $done['version'], 'x', $this->actor));
        $this->assertRefused('invalid_state', fn () => $this->settle($fx['refund'], 'failed', null, 'x'));
    }

    public function testPartialExternalThenRequestRemainder(): void
    {
        $fx = $this->lateCapture();
        $external = $this->refund($this->external($fx['id'], 30000, 'EXT-P'));
        $this->assertSame(
            ['succeeded', 30000, $this->actor->userId, $this->actor->userId, $this->actor->userId],
            [$external['status'], (int) $external['amount_vnd'], (int) $external['requested_by'],
                (int) $external['approved_by'], (int) $external['executed_by']]
        );
        $this->assertNotSame('resolved', $this->review($fx['review'])['status']);
        $this->assertRefused('over_limit', fn () => $this->external($fx['id'], 45001, 'EXT-Q'));
        $this->assertRefused('over_limit', fn () => $this->ledger()->approve($fx['refund'], 1, $this->actor));
        $this->ledger()->cancel($fx['refund'], 1, 'đã hoàn một phần bên ngoài', $this->actor);

        $rest = $this->ledger()->request($fx['id'], 'phần còn lại', $this->actor);
        $this->assertSame(45000, (int) $this->refund($rest)['amount_vnd']);
        $this->processing($rest);
        $this->settle($rest, 'succeeded', 'R-REST', 'ticket rest', $this->past());

        $this->assertSame('resolved', $this->review($fx['review'])['status']);
    }

    public function testStaleVersionAndWrongStateRejected(): void
    {
        $fx = $this->lateCapture();
        $this->assertRefused('stale_version', fn () => $this->ledger()->approve($fx['refund'], 2, $this->actor));
        $this->assertRefused('invalid_state', fn () => $this->ledger()->markProcessing($fx['refund'], 1, $this->actor));
        $this->ledger()->approve($fx['refund'], 1, $this->actor);
        $this->assertRefused('invalid_state', fn () => $this->ledger()->approve($fx['refund'], 2, $this->actor));
        $this->assertRefused('stale_version', fn () => $this->ledger()->cancel($fx['refund'], 1, 'x', $this->actor));
        $this->assertRefused('invalid_input', fn () => $this->ledger()->cancel($fx['refund'], 2, '  ', $this->actor));
        $this->assertSame('approved', $this->refund($fx['refund'])['status']);
    }

    public function testAuditFailureRollsBack(): void
    {
        $fx = $this->lateCapture();
        // Actor không tồn tại: hủy không ghi cột user nào, chỉ audit vấp khóa ngoại.
        $ghost = new AuditActor('staff', 999999999, null, null);
        try {
            $this->ledger()->cancel($fx['refund'], 1, 'x', $ghost);
            $this->fail('Audit lỗi phải ném.');
        } catch (\PDOException) {
        }

        $this->assertSame(['requested', 1], [$this->refund($fx['refund'])['status'], (int) $this->refund($fx['refund'])['version']]);
        $this->assertFalse($this->pdo->inTransaction());
    }

    private function ledger(): RefundLedger
    {
        return new RefundLedger(LaravelConnection::on($this->pdo));
    }

    private function processing(int $refundId): void
    {
        $this->ledger()->approve($refundId, (int) $this->refund($refundId)['version'], $this->actor);
        $this->ledger()->markProcessing($refundId, (int) $this->refund($refundId)['version'], $this->actor);
    }

    private function settle(int $refundId, string $outcome, ?string $ref = null, ?string $evidence = null, ?string $at = null): void
    {
        $this->ledger()->recordResult($refundId, (int) $this->refund($refundId)['version'], $outcome, $ref, $evidence, $at, $this->actor);
    }

    private function external(int $transactionId, int $amount, string $ref): int
    {
        return $this->ledger()->recordExternal($transactionId, $amount, $ref, 'sao kê ' . $ref, $this->past(), $this->actor);
    }

    private function past(): string
    {
        return gmdate('Y-m-d H:i:s', time() - 60);
    }

    private function assertRefused(string $reason, callable $work): void
    {
        try {
            $work();
        } catch (RefundException $e) {
            $this->assertSame($reason, $e->reason());
            $this->assertFalse($this->pdo->inTransaction());

            return;
        }
        $this->fail('Phải bị từ chối: ' . $reason);
    }
}
