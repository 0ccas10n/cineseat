<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Database\OwnedTransaction;
use App\Services\Audit\AuditActor;
use App\Services\Audit\AuditLogger;
use App\Services\BookingQueries;
use App\Services\SeatAllocationQueries;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Đóng review với MỘT kết luận: người vận hành xác nhận cổng không thu tiền (M3b D9). Review có tiền thật
 * thuộc luồng hoàn tiền (M7b). Đơn hàng không đổi; đơn còn hạn thì khách mở được lượt mới. Bằng chứng mới
 * của cổng về sau sẽ mở lại review.
 */
final class PaymentReviewResolver
{
    public const AUDIT_FIELDS = ['payment_review' => ['status', 'resolution_code', 'action_reference']];

    private const REASONS = [ApplyOutcome::UNKNOWN_OUTCOME, ApplyOutcome::AMOUNT_MISMATCH];
    private const RESOLUTION = 'confirmed_not_captured';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param string          $reference bằng chứng đối chiếu bên cổng, ghi vào review và audit
     * @param AuditActor|null $actor     null là lệnh CLI (`system`)
     * @param int|null        $seenNotificationId thông báo mới nhất người vận hành đã xem; null thì không kiểm (CLI)
     */
    public function resolveNotCaptured(
        int $reviewId,
        string $reference,
        ?AuditActor $actor = null,
        ?int $seenNotificationId = null
    ): string {
        $actor ??= new AuditActor('system', null, null, null);
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw PaymentException::of(PaymentException::CALLER_TRANSACTION, 'Resolver phải sở hữu transaction.');
        }
        $records = new PaymentRecordQueries($this->connection);
        $payments = new PaymentQueries($this->connection);
        $bookings = new BookingQueries($this->connection);
        $seats = new SeatAllocationQueries($this->connection);
        $booking = OwnedTransaction::read(function () use ($records, $payments, $bookings, $reviewId): ?array {
            $review = $records->findReview($reviewId);
            $attempt = $review === null ? null : $payments->find((int) $review['transaction_id']);

            return $attempt === null ? null : $bookings->find((int) $attempt['booking_id']);
        });
        if ($booking === null) {
            throw PaymentException::of(PaymentException::REVIEW_NOT_FOUND, 'Không tìm thấy review.');
        }

        $pdo = OwnedTransaction::begin($this->connection);
        try {
            // Cùng thứ tự khóa với confirm và đối soát: suất → đơn → attempt → review.
            $seats->lockShowtime((int) $booking['showtime_id']);
            $now = $seats->dbNow();
            $bookings->lockById((int) $booking['id']);
            $attempts = array_column($payments->lockByBooking((int) $booking['id']), null, 'id');
            $review = $records->lockReviewById($reviewId);
            $attempt = $review === null ? null : ($attempts[$review['transaction_id']] ?? null);
            if ($attempt === null) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Review mất liên kết dưới khóa.');
            }
            if ($review['status'] === 'resolved' || !in_array($review['reason'], self::REASONS, true)
                || $attempt['status'] === 'succeeded' || $attempt['captured_amount_vnd'] !== null) {
                throw PaymentException::of(PaymentException::REVIEW_NOT_RESOLVABLE, 'Review không đóng được bằng lệnh này.');
            }
            if ($attempt['reconcile_locked_until'] !== null && (string) $attempt['reconcile_locked_until'] > $now) {
                throw PaymentException::of(PaymentException::REVIEW_BUSY, 'Lượt đang được hỏi cổng, chạy lại sau một phút.');
            }
            if ($seenNotificationId !== null && $records->latestNotificationId((int) $attempt['id']) !== $seenNotificationId) {
                throw PaymentException::of(PaymentException::STALE_VIEW, 'Lượt có thông báo mới, xem lại rồi mới đóng.');
            }
            if ($records->resolveReview($reviewId, self::RESOLUTION, $reference, $now, $actor->userId) !== 1) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không đóng được review.');
            }
            $attemptId = (int) $attempt['id'];
            if (!$records->hasUnresolvedReview($attemptId)) {
                if (in_array($attempt['status'], ['creating', 'pending', 'unknown'], true)
                    && $payments->markFailedByNotification($attemptId, $now) !== 1) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không đóng được attempt.');
                }
                // Người đã kết luận: thông báo `deferred_review` cũ không được kéo lượt về hàng chờ người.
                $records->closeDeferredNotifications($attemptId, ApplyOutcome::IGNORED, $now);
                if ($payments->setReconciliation($attemptId, 'settled', null, $now) !== 1) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không chốt được đối soát.');
                }
            }
            (new AuditLogger(self::AUDIT_FIELDS))->record(
                $pdo,
                $actor,
                'payment_review.resolved',
                'payment_review',
                $reviewId,
                ['status' => $review['status']],
                ['status' => 'resolved', 'resolution_code' => self::RESOLUTION, 'action_reference' => $reference]
            );
        } catch (Throwable $e) {
            $e = OwnedTransaction::driverError($e);
            OwnedTransaction::rollBack($this->connection, $pdo);
            throw $e;
        }
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable $e) {
            throw PaymentException::of(PaymentException::COMMIT_OUTCOME_UNKNOWN, 'Commit đóng review không xác nhận.', [], $e);
        }

        return 'resolved';
    }
}
