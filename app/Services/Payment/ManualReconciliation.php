<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Database\OwnedTransaction;
use App\Services\Audit\AuditActor;
use App\Services\Audit\AuditLogger;
use App\Services\BookingQueries;
use App\Services\SeatAllocationQueries;
use Illuminate\Database\Connection;
use LogicException;
use PDO;
use Throwable;

/**
 * Đối soát tay của người vận hành (M7 D7–D9). Không gọi cổng, không đổi đơn, ghế hay vé: tiền nhập tay chỉ dẫn
 * tới review và yêu cầu hoàn, không bao giờ xác nhận đơn.
 *
 * Khóa suất → đơn → attempt → review → refund, ghi audit trong cùng transaction. Lượt đang được hỏi cổng
 * (lease còn hạn) thì từ chối `REVIEW_BUSY` để không bỏ mất câu trả lời đang về. Chỉ nhận actor `staff`.
 * Từ chối bằng `PaymentException`.
 */
final class ManualReconciliation
{
    private const AUDIT_FIELDS = [
        'payment_transaction' => ['status', 'reconciliation_state', 'captured_amount_vnd', 'action_reference'],
        'refund' => ['status', 'transaction_id', 'amount_vnd', 'reason'],
    ] + PaymentReviewResolver::AUDIT_FIELDS;
    private const OPEN = ['creating', 'pending', 'unknown'];
    private const REFERENCE_MAX = 128;
    private const REQUEUE = 'requeue';
    private const DISMISS = 'dismiss';
    private const RECORD_CAPTURE = 'record_capture';
    private const NOT_CAPTURED = 'confirmed_not_captured';
    private const NO_EXTRA = 'no_extra_funds';
    private const RETURNED = 'extra_funds_returned_externally';
    /** Mã người vận hành được chọn khi đóng tay; mã nào hợp lượt nào do `resolutionCodes` quyết định. */
    public const MANUAL_CODES = [self::NOT_CAPTURED, self::NO_EXTRA, self::RETURNED];

    public function __construct(
        private readonly Connection $connection,
        private readonly PaymentGatewayRegistry $registry
    ) {
    }

    /**
     * Thao tác trên lượt mà trạng thái cho phép (chưa xét lease). Một nguồn luật cho lệnh ghi và trang đọc.
     *
     * @param array<string,mixed> $attempt
     * @param array<string,mixed> $booking
     * @return list<string>
     */
    public static function attemptActions(
        array $attempt,
        array $booking,
        bool $served,
        bool $hasUnresolvedReview,
        bool $hasDeferredReview
    ): array {
        if (self::captured($attempt)) {
            return [];
        }
        $state = $attempt['reconciliation_state'];
        $closed = $booking['status'] !== 'pending_payment';
        $waitingForPeople = $state === 'manual_review' || ($state === 'pending' && !$served);

        return array_keys(array_filter([
            // Lượt `deferred_review` cũ bị cách ly vĩnh viễn: đối soát không bao giờ hỏi nó.
            self::REQUEUE => $state === 'manual_review' && $served && !$hasDeferredReview,
            self::DISMISS => $waitingForPeople && $closed && !$hasUnresolvedReview,
            self::RECORD_CAPTURE => $closed,
        ]));
    }

    /**
     * Mã kết luận được phép khi đóng tay một review (D7); rỗng là không đóng tay được.
     *
     * @param array<string,mixed>       $attempt
     * @param array<string,mixed>       $booking
     * @param array<string,mixed>       $review
     * @param list<array<string,mixed>> $reviews mọi review (hoặc mọi review tiền) của lượt
     * @param list<array<string,mixed>> $refunds
     * @return list<string>
     */
    public static function resolutionCodes(array $attempt, array $booking, array $review, array $reviews, array $refunds): array
    {
        if ($review['status'] === 'resolved') {
            return [];
        }
        $reason = $review['reason'];
        if (!self::captured($attempt)) {
            return in_array($reason, [ApplyOutcome::UNKNOWN_OUTCOME, ApplyOutcome::AMOUNT_MISMATCH], true)
                ? [self::NOT_CAPTURED] : [];
        }
        $winning = (int) $booking['confirmed_payment_id'] === (int) $attempt['id'];
        if ($reason !== ApplyOutcome::UNKNOWN_OUTCOME) {
            return $winning ? [self::NO_EXTRA] : [];
        }

        return $winning || self::captureAccountedFor($attempt, (int) $review['id'], $reviews, $refunds)
            ? [self::NO_EXTRA, self::RETURNED] : [];
    }

    /** Đưa lượt chưa thu đang chờ người trở lại hàng đối soát; scheduler hỏi cổng ở lượt chạy kế. */
    public function requeue(int $attemptId, AuditActor $actor): void
    {
        $this->withAttempt($attemptId, $actor, function (array $scope) use ($actor): void {
            $attempt = $scope['attempt'];
            $this->assertAllowed(self::REQUEUE, $scope);
            $this->setState($scope, 'pending', $scope['now']);
            $this->auditAttempt($scope, $actor, 'payment_transaction.requeued', ['reconciliation_state' => 'pending']);
        });
    }

    /** Kết luận cổng không thu tiền cho lượt không có review mở của một đơn đã đóng; thôi hỏi cổng. */
    public function dismiss(int $attemptId, string $reference, AuditActor $actor): void
    {
        $reference = $this->reference($reference);
        $this->withAttempt($attemptId, $actor, function (array $scope) use ($reference, $actor): void {
            $attempt = $scope['attempt'];
            $id = (int) $attempt['id'];
            $this->assertAllowed(self::DISMISS, $scope);
            $status = $attempt['status'];
            if (in_array($status, self::OPEN, true)) {
                if ((new PaymentQueries($this->connection))->markFailedByNotification($id, $scope['now']) !== 1) {
                    throw $this->inconsistent();
                }
                $status = 'failed';
            }
            $this->closeDeferred($id, $scope['now']);
            $this->setState($scope, 'settled', null);
            $this->auditAttempt($scope, $actor, 'payment_transaction.dismissed', [
                'status' => $status, 'reconciliation_state' => 'settled', 'action_reference' => $reference,
            ]);
        });
    }

    /**
     * Cổng có tiền mà hệ thống không biết: ghi khoản thu đã đối chiếu, mở review và yêu cầu hoàn. Chỉ khi đơn
     * không còn chờ trả. Không lưu mã giao dịch cổng, nên thông báo thật cùng số tiền về sau là replay.
     *
     * @return int id refund `requested`
     */
    public function recordCapture(int $attemptId, int $amountVnd, string $reference, string $paidAtUtc, AuditActor $actor): int
    {
        $reference = $this->reference($reference);
        $paidAt = OperatorInput::utc($paidAtUtc);
        if ($amountVnd <= 0 || $paidAt === null) {
            throw $this->invalid();
        }

        return $this->withAttempt($attemptId, $actor, function (array $scope) use ($amountVnd, $reference, $paidAt, $actor): int {
            $attempt = $scope['attempt'];
            $booking = $scope['booking'];
            $id = (int) $attempt['id'];
            $now = $scope['now'];
            if ($paidAt > $now) {
                throw $this->invalid();
            }
            $this->assertAllowed(self::RECORD_CAPTURE, $scope);
            // shortcut: kiểm dưới khóa suất, không có unique index; hai người ghi cùng chứng từ cho hai suất đúng
            // cùng lúc vẫn lọt. Cần chặn tuyệt đối thì thêm cột có unique index.
            if ((new PaymentRecordQueries($this->connection))->captureReferenceUsed($reference, $id)) {
                throw PaymentException::of(PaymentException::DUPLICATE_REFERENCE, 'Chứng từ thu đã dùng cho lượt khác.');
            }
            $reason = match (true) {
                $booking['status'] === 'confirmed' => ApplyOutcome::DUPLICATE_CAPTURE,
                $amountVnd === (int) $attempt['amount_vnd'] => ApplyOutcome::LATE_CAPTURE,
                default => ApplyOutcome::AMOUNT_MISMATCH,
            };
            $payments = new PaymentQueries($this->connection);
            $changed = in_array($attempt['status'], self::OPEN, true)
                ? $payments->markSucceeded($id, $amountVnd, null, $paidAt, $now)
                : $payments->markSucceededFromTerminal($id, $amountVnd, null, $paidAt, $now);
            if ($changed !== 1) {
                throw $this->inconsistent();
            }
            $records = new PaymentRecordQueries($this->connection);
            $reviewId = $this->captureReview($records, $id, $reason, $reference, $now);
            foreach ($records->lockReviews($id) as $review) {
                if ((int) $review['id'] !== $reviewId && $review['status'] !== 'resolved') {
                    $this->close($scope, $review, 'capture_recorded', $reference, $actor);
                }
            }
            $refundId = (new RefundService($this->connection))->requestCompensation(
                $id, $reviewId, $amountVnd, (string) $attempt['provider'], (string) $attempt['merchant_account_code'],
                $reason . ': recorded capture', $now, $actor->userId
            );
            $this->closeDeferred($id, $now);
            $this->setState($scope, 'manual_review', null);
            $this->auditAttempt($scope, $actor, 'payment_transaction.capture_recorded', [
                'status' => 'succeeded', 'reconciliation_state' => 'manual_review',
                'captured_amount_vnd' => $amountVnd, 'action_reference' => $reference,
            ]);
            $this->audit($scope['pdo'], $actor, 'refund.requested', 'refund', $refundId, null, [
                'status' => 'requested', 'transaction_id' => $id, 'amount_vnd' => $amountVnd, 'reason' => $reason,
            ]);

            return $refundId;
        });
    }

    /** `open` → `investigating`; vẫn chặn thu tiếp như mọi review chưa `resolved`. */
    public function startInvestigation(int $reviewId, AuditActor $actor): void
    {
        $attemptId = (int) $this->reviewRow($reviewId)['transaction_id'];
        $this->withAttempt($attemptId, $actor, function (array $scope) use ($reviewId, $actor): void {
            $records = new PaymentRecordQueries($this->connection);
            $review = $records->lockReviewById($reviewId);
            if ($review === null || $records->markInvestigating($reviewId, $scope['now']) !== 1) {
                throw $this->notResolvable();
            }
            $this->audit($scope['pdo'], $actor, 'payment_review.investigating', 'payment_review', $reviewId,
                ['status' => $review['status']], ['status' => 'investigating']);
        }, false);
    }

    /**
     * Đóng tay một review. Lượt chưa thu: chỉ `confirmed_not_captured`. Lượt thắng (đã phát vé): review nào
     * cũng đóng được bằng `no_extra_funds`. Review `unknown_outcome` trên lượt đã thu: `no_extra_funds` hoặc
     * `extra_funds_returned_externally`, nhưng lượt không thắng thì tiền thu phải đã hoàn đủ hoặc còn một review
     * tiền đang mở theo dõi nó. Review có tiền của lượt không thắng chỉ đóng khi sổ hoàn đủ.
     *
     * @param int $seenNotificationId thông báo mới nhất của lượt mà người vận hành đã xem (0 nếu chưa có)
     */
    public function resolveReview(
        int $reviewId,
        string $resolutionCode,
        string $reference,
        int $seenNotificationId,
        AuditActor $actor
    ): void {
        $reference = $this->reference($reference);
        $this->assertStaff($actor);
        $attemptId = (int) $this->reviewRow($reviewId)['transaction_id'];
        $attempt = OwnedTransaction::read(fn (): ?array => (new PaymentQueries($this->connection))->find($attemptId));
        if ($attempt === null) {
            throw $this->inconsistent();
        }
        if (!self::captured($attempt)) {
            if ($resolutionCode !== self::NOT_CAPTURED) {
                throw $this->notResolvable();
            }
            // Resolver khóa lại và tự từ chối nếu lượt vừa thu tiền.
            (new PaymentReviewResolver($this->connection))
                ->resolveNotCaptured($reviewId, $reference, $actor, $seenNotificationId);

            return;
        }
        $this->withAttempt($attemptId, $actor, function (array $scope) use (
            $reviewId, $resolutionCode, $reference, $seenNotificationId, $actor
        ): void {
            $records = new PaymentRecordQueries($this->connection);
            $id = (int) $scope['attempt']['id'];
            if ($records->latestNotificationId($id) !== $seenNotificationId) {
                throw PaymentException::of(PaymentException::STALE_VIEW, 'Lượt có thông báo mới, xem lại rồi mới đóng.');
            }
            $review = $records->lockReviewById($reviewId);
            $queries = new RefundQueries($this->connection);
            $allowed = $review === null ? [] : self::resolutionCodes(
                $scope['attempt'],
                $scope['booking'],
                $review,
                $queries->lockCaptureReviews($id),
                $queries->lockByTransaction($id)
            );
            if ($review === null || !in_array($resolutionCode, $allowed, true)) {
                throw $this->notResolvable();
            }
            $this->close($scope, $review, $resolutionCode, $reference, $actor);
            if ($scope['attempt']['reconciliation_state'] === 'manual_review' && !$records->hasUnresolvedReview($id)) {
                $this->closeDeferred($id, $scope['now']);
                $this->setState($scope, 'settled', null);
            }
        });
    }

    /**
     * Tiền đã thu của lượt không thắng còn được theo dõi: một review tiền khác chưa đóng, hoặc sổ đã hoàn đủ.
     *
     * @param array<string,mixed>       $attempt
     * @param list<array<string,mixed>> $reviews
     * @param list<array<string,mixed>> $refunds
     */
    private static function captureAccountedFor(array $attempt, int $reviewId, array $reviews, array $refunds): bool
    {
        $money = [ApplyOutcome::LATE_CAPTURE, ApplyOutcome::DUPLICATE_CAPTURE, ApplyOutcome::AMOUNT_MISMATCH];
        foreach ($reviews as $review) {
            if ((int) $review['id'] !== $reviewId && $review['status'] !== 'resolved'
                && in_array($review['reason'], $money, true)) {
                return true;
            }
        }
        $refunded = 0;
        foreach ($refunds as $refund) {
            $refunded += $refund['status'] === 'succeeded' ? (int) $refund['amount_vnd'] : 0;
        }

        return $refunded >= (int) $attempt['captured_amount_vnd'];
    }

    /** @return array<string,mixed> đọc không khóa để biết lượt cần khóa */
    private function reviewRow(int $reviewId): array
    {
        $review = OwnedTransaction::read(fn (): ?array => (new PaymentRecordQueries($this->connection))->findReview($reviewId));
        if ($review === null) {
            throw PaymentException::of(PaymentException::REVIEW_NOT_FOUND, 'Không tìm thấy review.');
        }

        return $review;
    }

    /** Dùng lại review cùng lý do nếu đã có (UQ lượt + lý do), mở lại nếu đã đóng, gắn mã tham chiếu. */
    private function captureReview(PaymentRecordQueries $records, int $attemptId, string $reason, string $reference, string $now): int
    {
        $existing = $records->lockReview($attemptId, $reason);
        if ($existing === null) {
            $reviewId = $records->insertReview([
                'transactionId' => $attemptId, 'reason' => $reason,
                'notes' => PaymentRecordQueries::MANUAL_CAPTURE_NOTE, 'now' => $now,
            ]);
        } else {
            $reviewId = (int) $existing['id'];
            if ($existing['status'] === 'resolved' && $records->reopenReview($reviewId, $now) !== 1) {
                throw $this->inconsistent();
            }
        }
        $records->annotateReview($reviewId, $reference, $now);

        return $reviewId;
    }

    /**
     * @param array<string,mixed> $scope
     * @param array<string,mixed> $review
     */
    private function close(array $scope, array $review, string $code, string $reference, AuditActor $actor): void
    {
        $reviewId = (int) $review['id'];
        if ((new PaymentRecordQueries($this->connection))
            ->resolveReview($reviewId, $code, $reference, $scope['now'], $actor->userId) !== 1) {
            throw $this->inconsistent();
        }
        $this->audit($scope['pdo'], $actor, 'payment_review.resolved', 'payment_review', $reviewId,
            ['status' => $review['status']],
            ['status' => 'resolved', 'resolution_code' => $code, 'action_reference' => $reference]);
    }

    /** Người đã kết luận thì thông báo `deferred_review` cũ thôi cách ly lượt. */
    private function closeDeferred(int $attemptId, string $now): void
    {
        (new PaymentRecordQueries($this->connection))->closeDeferredNotifications($attemptId, ApplyOutcome::IGNORED, $now);
    }

    /** @param array<string,mixed> $scope */
    private function setState(array $scope, string $state, ?string $nextAt): void
    {
        if ((new PaymentQueries($this->connection))
            ->setReconciliation((int) $scope['attempt']['id'], $state, $nextAt, $scope['now']) !== 1) {
            throw $this->inconsistent();
        }
    }

    /**
     * Mở transaction, khóa suất → đơn → mọi attempt rồi giao `$work` ảnh chụp: `pdo`, `now`, `booking`, `attempt`.
     *
     * @template T
     * @param callable(array<string,mixed>):T $work
     * @return T
     */
    private function withAttempt(int $attemptId, AuditActor $actor, callable $work, bool $needsIdle = true): mixed
    {
        $this->assertStaff($actor);
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw PaymentException::of(PaymentException::CALLER_TRANSACTION, 'Đối soát tay phải sở hữu transaction.');
        }
        $payments = new PaymentQueries($this->connection);
        $bookings = new BookingQueries($this->connection);
        $seats = new SeatAllocationQueries($this->connection);
        $booking = OwnedTransaction::read(function () use ($payments, $bookings, $attemptId): ?array {
            $attempt = $payments->find($attemptId);

            return $attempt === null ? null : $bookings->find((int) $attempt['booking_id']);
        });
        if ($booking === null) {
            throw PaymentException::of(PaymentException::ATTEMPT_NOT_FOUND, 'Không tìm thấy lượt thanh toán.');
        }

        $pdo = OwnedTransaction::begin($this->connection);
        try {
            $seats->lockShowtime((int) $booking['showtime_id']);
            $now = $seats->dbNow();
            $locked = $bookings->lockById((int) $booking['id']);
            $attempt = array_column($payments->lockByBooking((int) $booking['id']), null, 'id')[$attemptId] ?? null;
            if ($locked === null || $attempt === null) {
                throw $this->inconsistent();
            }
            if ($needsIdle && $attempt['reconcile_locked_until'] !== null && (string) $attempt['reconcile_locked_until'] > $now) {
                throw PaymentException::of(PaymentException::REVIEW_BUSY, 'Lượt đang được hỏi cổng, chạy lại sau một phút.');
            }
            $result = $work(['pdo' => $pdo, 'now' => $now, 'booking' => $locked, 'attempt' => $attempt]);
        } catch (Throwable $e) {
            $e = OwnedTransaction::driverError($e);
            OwnedTransaction::rollBack($this->connection, $pdo);
            throw $e;
        }
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable $e) {
            throw PaymentException::of(PaymentException::COMMIT_OUTCOME_UNKNOWN, 'Commit đối soát tay không xác nhận.', [], $e);
        }

        return $result;
    }

    /** @param array<string,mixed> $attempt */
    private static function captured(array $attempt): bool
    {
        return $attempt['status'] === 'succeeded' || $attempt['captured_amount_vnd'] !== null;
    }

    /** @param array<string,mixed> $scope */
    private function assertAllowed(string $action, array $scope): void
    {
        $attempt = $scope['attempt'];
        $records = new PaymentRecordQueries($this->connection);
        $allowed = self::attemptActions(
            $attempt,
            $scope['booking'],
            $this->registry->serves($attempt),
            $records->hasUnresolvedReview((int) $attempt['id']),
            $records->hasDeferredReview((int) $attempt['id'])
        );
        if (!in_array($action, $allowed, true)) {
            throw $this->notAllowed();
        }
    }

    private function assertStaff(AuditActor $actor): void
    {
        if ($actor->kind !== 'staff') {
            throw $this->invalid();
        }
    }

    private function reference(string $reference): string
    {
        return OperatorInput::text($reference, self::REFERENCE_MAX) ?? throw $this->invalid();
    }

    /**
     * @param array<string,mixed> $scope
     * @param array<string,mixed> $after
     */
    private function auditAttempt(array $scope, AuditActor $actor, string $action, array $after): void
    {
        $before = array_intersect_key($scope['attempt'], array_flip(self::AUDIT_FIELDS['payment_transaction']));
        $this->audit($scope['pdo'], $actor, $action, 'payment_transaction', (int) $scope['attempt']['id'], $before, $after);
    }

    /**
     * @param array<string,mixed>|null $before
     * @param array<string,mixed> $after
     */
    private function audit(PDO $pdo, AuditActor $actor, string $action, string $entity, int $id, ?array $before, array $after): void
    {
        if ($id <= 0) {
            throw new LogicException('Audit cần id thực thể.');
        }
        (new AuditLogger(self::AUDIT_FIELDS))->record($pdo, $actor, $action, $entity, $id, $before, $after);
    }

    private function invalid(): PaymentException
    {
        return PaymentException::of(PaymentException::INVALID_INPUT, 'Dữ liệu nhập không hợp lệ.');
    }

    private function notAllowed(): PaymentException
    {
        return PaymentException::of(PaymentException::ACTION_NOT_ALLOWED, 'Lượt không ở trạng thái cho thao tác này.');
    }

    private function notResolvable(): PaymentException
    {
        return PaymentException::of(PaymentException::REVIEW_NOT_RESOLVABLE, 'Review không đổi được bằng thao tác này.');
    }

    private function inconsistent(): PaymentException
    {
        return PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Dữ liệu thanh toán đổi ngoài dự kiến dưới khóa.');
    }
}
