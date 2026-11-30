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
use PDOException;
use Throwable;

/**
 * Sổ hoàn tiền bù trừ (M7 D3–D7): tiền hoàn chuyển tay ngoài hệ thống, ở đây chỉ ghi yêu cầu, duyệt, kết quả
 * và chứng từ. Không gọi cổng. Mọi thao tác khóa suất → đơn → attempt → review → refund, ghi audit trong cùng
 * transaction.
 *
 * Hạn mức: tổng `approved`, `processing`, `unknown`, `succeeded` của một khoản thu không vượt số đã thu;
 * `requested` chưa giữ chỗ. Khoản thu đã phát vé không hoàn qua sổ này.
 *
 * Mỗi hàm chỉ nhận `AuditActor` loại `staff` (cột người duyệt, người làm). Từ chối bằng `RefundException`.
 *
 * Tiền chuyển khác số của yêu cầu thì không ghi `succeeded`: ghi `failed`, nhập khoản đã chuyển bằng
 * `recordExternal()`, rồi yêu cầu phần còn lại.
 */
final class RefundLedger
{
    private const AUDIT_FIELDS = [
        // Không có `evidence_reference`: nội dung chứng từ chỉ nằm ở bảng refunds, không chép vào audit.
        'refund' => ['status', 'transaction_id', 'amount_vnd', 'reason', 'provider_refund_id'],
    ] + PaymentReviewResolver::AUDIT_FIELDS;
    private const RESERVING = ['approved', 'processing', 'unknown', 'succeeded'];
    private const OPEN = ['requested', 'approved', 'processing', 'unknown'];
    private const RESULTS = ['succeeded', 'unknown', 'failed'];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Thao tác trên khoản thu mà sổ cho phép lúc này. Cùng luật với lệnh ghi, dùng cho trang đọc.
     *
     * @param array<string,mixed>       $attempt
     * @param array<string,mixed>       $booking
     * @param list<array<string,mixed>> $refunds
     * @return list<string>
     */
    public static function attemptActions(array $attempt, array $booking, array $refunds): array
    {
        if (!self::refundable($attempt, $booking) || self::remainingOf($attempt, $refunds) <= 0) {
            return [];
        }

        return self::filtered($refunds, self::OPEN) === [] ? ['request_refund', 'record_external'] : ['record_external'];
    }

    /**
     * @param array<string,mixed>       $refund
     * @param array<string,mixed>       $attempt
     * @param array<string,mixed>       $booking
     * @param list<array<string,mixed>> $refunds mọi refund của khoản thu
     * @return list<string>
     */
    public static function refundActions(array $refund, array $attempt, array $booking, array $refunds): array
    {
        $status = $refund['status'];
        $refundable = self::refundable($attempt, $booking);

        return array_keys(array_filter([
            'approve' => $status === 'requested' && $refundable
                && (int) $refund['amount_vnd'] <= self::remainingOf($attempt, $refunds),
            'cancel' => in_array($status, ['requested', 'approved'], true),
            'mark_processing' => $status === 'approved' && $refundable,
            'record_result' => in_array($status, ['processing', 'unknown'], true),
        ]));
    }

    /**
     * Yêu cầu hoàn toàn bộ phần chưa hoàn của khoản thu; trả id refund. `$expectedVnd` là số người yêu cầu đã xem:
     * sổ vẫn tự tính, lệch thì từ chối `stale_version`.
     */
    public function request(int $transactionId, string $reason, AuditActor $actor, ?int $expectedVnd = null): int
    {
        $reason = $this->text($reason, 255, RefundException::INVALID_INPUT);

        return $this->withCapture($transactionId, $actor, function (array $scope) use ($reason, $actor, $expectedVnd): int {
            $this->assertRefundable($scope);
            if (self::filtered($scope['refunds'], self::OPEN) !== []) {
                throw RefundException::of(RefundException::ACTIVE_REFUND_EXISTS);
            }
            $remaining = self::remainingOf($scope['attempt'], $scope['refunds']);
            if ($expectedVnd !== null && $expectedVnd !== $remaining) {
                throw RefundException::of(RefundException::STALE_VERSION);
            }
            if ($remaining <= 0) {
                throw RefundException::of(RefundException::OVER_LIMIT);
            }

            return $this->insert($scope, $actor, 'refund.requested', [
                'amount_vnd' => $remaining, 'reason' => $reason, 'status' => 'requested',
            ]);
        });
    }

    public function approve(int $refundId, int $version, AuditActor $actor): void
    {
        $this->withRefund($refundId, $actor, function (array $scope, array $refund) use ($version, $actor): void {
            $this->assertStep($refund, ['requested'], $version);
            $this->assertRefundable($scope);
            if ((int) $refund['amount_vnd'] > self::remainingOf($scope['attempt'], $scope['refunds'])) {
                throw RefundException::of(RefundException::OVER_LIMIT);
            }
            $this->change($scope, $refund, $actor, 'refund.approved', ['status' => 'approved', 'approved_by' => $actor->userId]);
            $queries = new RefundQueries($this->connection);
            foreach ($scope['reviews'] as $review) {
                if (in_array($review['status'], ['open', 'investigating'], true)) {
                    $queries->markRefundRequired((int) $review['id'], $scope['now']);
                    $this->audit($scope['pdo'], $actor, 'payment_review.refund_required', 'payment_review', (int) $review['id'],
                        ['status' => $review['status']], ['status' => 'refund_required']);
                }
            }
        });
    }

    /** Đánh dấu TRƯỚC khi chuyển tiền ngoài hệ thống: crash giữa chừng thì không ai chuyển lại một cách mù. */
    public function markProcessing(int $refundId, int $version, AuditActor $actor): void
    {
        $this->withRefund($refundId, $actor, function (array $scope, array $refund) use ($version, $actor): void {
            $this->assertStep($refund, ['approved'], $version);
            $this->assertRefundable($scope);
            $this->change($scope, $refund, $actor, 'refund.processing', ['status' => 'processing', 'executed_by' => $actor->userId]);
        });
    }

    /**
     * Ghi kết quả: `succeeded` cần mã giao dịch hoàn, chứng từ và giờ hoàn (UTC `Y-m-d H:i:s[.u]`, không ở tương
     * lai); `failed` cần chứng từ; `unknown` vẫn giữ chỗ hạn mức. Gửi lại đúng kết quả đã ghi thì không đổi gì.
     *
     * `failed` kèm `$transferredVnd` > 0 (chuyển thiếu hoặc khác số): cùng transaction ghi thêm một khoản đã hoàn
     * ngoài, để hạn mức không hở ra cho người khác giữa hai bước. Khi đó cần cả mã giao dịch và giờ hoàn.
     *
     * `failed` nhả hạn mức nên chỉ người đã `markProcessing` được ghi: người khác không biết tiền đã đi hay chưa.
     * shortcut: người đó không còn thì dòng kẹt ở `processing`/`unknown`, gỡ bằng thao tác DB có chứng từ.
     */
    public function recordResult(
        int $refundId,
        int $version,
        string $outcome,
        ?string $providerRefundId,
        ?string $evidence,
        ?string $refundedAtUtc,
        AuditActor $actor,
        int $transferredVnd = 0
    ): void {
        if (!in_array($outcome, self::RESULTS, true) || $transferredVnd < 0
            || ($transferredVnd > 0 && $outcome !== 'failed')) {
            throw RefundException::of(RefundException::INVALID_INPUT);
        }
        $succeeded = $outcome === 'succeeded';
        $moved = $succeeded || $transferredVnd > 0;
        $evidence = $evidence === null && $outcome === 'unknown'
            ? null : $this->text($evidence, 255, RefundException::EVIDENCE_REQUIRED);
        $providerRefundId = $moved ? $this->text($providerRefundId, 64, RefundException::EVIDENCE_REQUIRED) : null;
        $refundedAt = $moved ? $this->timestamp($refundedAtUtc) : null;

        $this->withRefund($refundId, $actor, function (array $scope, array $refund) use (
            $version, $outcome, $providerRefundId, $evidence, $refundedAt, $actor, $succeeded, $transferredVnd
        ): void {
            $partial = $transferredVnd > 0;
            if ($refund['status'] === $outcome && $refund['evidence_reference'] === $evidence
                && $refund['provider_refund_id'] === ($succeeded ? $providerRefundId : null)
                && $refund['provider_refunded_at'] === ($succeeded ? $refundedAt : null)
                && (!$partial || self::recorded($scope['refunds'], (string) $providerRefundId, $transferredVnd,
                    (string) $evidence, (string) $refundedAt))) {
                return;
            }
            $this->assertStep($refund, $outcome === 'unknown' ? ['processing'] : ['processing', 'unknown'], $version);
            if ($outcome === 'failed' && (int) $refund['executed_by'] !== $actor->userId) {
                throw RefundException::of(RefundException::NOT_EXECUTOR);
            }
            if ($refundedAt !== null) {
                $this->assertPast($refundedAt, $scope['now']);
            }
            if ($partial) {
                $this->assertTransferable($scope, $refund, $transferredVnd, (string) $providerRefundId);
            }
            $this->change($scope, $refund, $actor, 'refund.result', ['status' => $outcome, 'evidence_reference' => $evidence]
                + ($succeeded ? [
                    'provider_refund_id' => $providerRefundId, 'provider_refunded_at' => $refundedAt,
                    'confirmed_at' => $scope['now'],
                ] : []));
            if ($partial) {
                $this->insertExternal($scope, $actor, $transferredVnd, (string) $providerRefundId, (string) $evidence,
                    (string) $refundedAt);
            }
            if ($succeeded || $partial) {
                $this->closeWhenFullyRefunded((int) $scope['attempt']['id'], (string) $providerRefundId, $scope, $actor);
            }
        });
    }

    /** Chỉ hủy được khi chưa bắt đầu chuyển tiền. */
    public function cancel(int $refundId, int $version, string $reason, AuditActor $actor): void
    {
        $reason = $this->text($reason, 255, RefundException::INVALID_INPUT);
        $this->withRefund($refundId, $actor, function (array $scope, array $refund) use ($version, $reason, $actor): void {
            $this->assertStep($refund, ['requested', 'approved'], $version);
            $this->change($scope, $refund, $actor, 'refund.cancelled', ['status' => 'cancelled', 'evidence_reference' => $reason]);
        });
    }

    /** Khoản đã hoàn bên ngoài (R08): vào sổ ở trạng thái `succeeded`; gửi lại y hệt thì trả dòng đã ghi. */
    public function recordExternal(
        int $transactionId,
        int $amountVnd,
        string $providerRefundId,
        string $evidence,
        string $refundedAtUtc,
        AuditActor $actor
    ): int {
        $providerRefundId = $this->text($providerRefundId, 64, RefundException::EVIDENCE_REQUIRED);
        $evidence = $this->text($evidence, 255, RefundException::EVIDENCE_REQUIRED);
        $refundedAt = $this->timestamp($refundedAtUtc);
        if ($amountVnd <= 0) {
            throw RefundException::of(RefundException::INVALID_INPUT);
        }

        return $this->withCapture($transactionId, $actor, function (array $scope) use (
            $amountVnd, $providerRefundId, $evidence, $refundedAt, $actor
        ): int {
            $this->assertRefundable($scope);
            foreach ($scope['refunds'] as $row) {
                if ($row['provider_refund_id'] === $providerRefundId) {
                    if ((int) $row['amount_vnd'] === $amountVnd && $row['evidence_reference'] === $evidence
                        && $row['provider_refunded_at'] === $refundedAt) {
                        return (int) $row['id'];
                    }
                    throw RefundException::of(RefundException::DUPLICATE_REFUND_ID);
                }
            }
            $this->assertPast($refundedAt, $scope['now']);
            if ($amountVnd > self::remainingOf($scope['attempt'], $scope['refunds'])) {
                throw RefundException::of(RefundException::OVER_LIMIT);
            }
            $id = $this->insertExternal($scope, $actor, $amountVnd, $providerRefundId, $evidence, $refundedAt);
            $this->closeWhenFullyRefunded((int) $scope['attempt']['id'], $providerRefundId, $scope, $actor);

            return $id;
        });
    }

    /**
     * Số đã chuyển thay cho yêu cầu đang ghi thất bại: khác số yêu cầu, trong hạn mức khi yêu cầu này đã nhả chỗ,
     * mã giao dịch chưa dùng.
     *
     * @param array<string,mixed> $scope
     * @param array<string,mixed> $refund
     */
    private function assertTransferable(array $scope, array $refund, int $amountVnd, string $providerRefundId): void
    {
        $this->assertRefundable($scope);
        if ($amountVnd === (int) $refund['amount_vnd']) {
            throw RefundException::of(RefundException::INVALID_INPUT);
        }
        $others = array_values(array_filter(
            $scope['refunds'],
            static fn (array $row): bool => (int) $row['id'] !== (int) $refund['id']
        ));
        if ($amountVnd > self::remainingOf($scope['attempt'], $others)) {
            throw RefundException::of(RefundException::OVER_LIMIT);
        }
        if (in_array($providerRefundId, array_column($others, 'provider_refund_id'), true)) {
            throw RefundException::of(RefundException::DUPLICATE_REFUND_ID);
        }
    }

    /** @param list<array<string,mixed>> $refunds đã có đúng khoản hoàn này trong sổ */
    private static function recorded(
        array $refunds,
        string $providerRefundId,
        int $amountVnd,
        string $evidence,
        string $refundedAt
    ): bool {
        foreach ($refunds as $row) {
            if ($row['provider_refund_id'] === $providerRefundId && (int) $row['amount_vnd'] === $amountVnd
                && $row['evidence_reference'] === $evidence && $row['provider_refunded_at'] === $refundedAt) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $scope */
    private function insertExternal(
        array $scope,
        AuditActor $actor,
        int $amountVnd,
        string $providerRefundId,
        string $evidence,
        string $refundedAt
    ): int {
        return $this->insert($scope, $actor, 'refund.external_recorded', [
            'amount_vnd' => $amountVnd, 'reason' => 'external refund', 'status' => 'succeeded',
            'provider_refund_id' => $providerRefundId, 'evidence_reference' => $evidence,
            'provider_refunded_at' => $refundedAt, 'confirmed_at' => $scope['now'],
            'approved_by' => $actor->userId, 'executed_by' => $actor->userId,
        ]);
    }

    /**
     * Đã hoàn đủ: hủy yêu cầu thừa, đóng review có tiền, và nếu không còn review nào thì lượt rời hàng đối soát tay.
     *
     * @param array<string,mixed> $scope
     */
    private function closeWhenFullyRefunded(int $transactionId, string $reference, array $scope, AuditActor $actor): void
    {
        $queries = new RefundQueries($this->connection);
        $refunds = $queries->lockByTransaction($transactionId);
        $done = array_sum(array_map(
            static fn (array $row): int => $row['status'] === 'succeeded' ? (int) $row['amount_vnd'] : 0,
            $refunds
        ));
        if ($done < (int) $scope['attempt']['captured_amount_vnd']) {
            return;
        }
        foreach ($refunds as $row) {
            if ($row['status'] === 'requested') {
                $this->change($scope, $row, $actor, 'refund.cancelled', [
                    'status' => 'cancelled', 'evidence_reference' => 'capture fully refunded',
                ]);
            }
        }
        $records = new PaymentRecordQueries($this->connection);
        foreach ($scope['reviews'] as $review) {
            if ($review['status'] === 'resolved') {
                continue;
            }
            if ($records->resolveReview((int) $review['id'], 'refunded', $reference, $scope['now'], $actor->userId) !== 1) {
                throw new LogicException('Review đang khóa không đóng được.');
            }
            $this->audit($scope['pdo'], $actor, 'payment_review.resolved', 'payment_review', (int) $review['id'],
                ['status' => $review['status']],
                ['status' => 'resolved', 'resolution_code' => 'refunded', 'action_reference' => $reference]);
        }
        // `manual_review` không có lease; lượt còn `pending` đối soát thì để đường query tự chốt. Tiền đã về khách
        // nên thông báo `deferred_review` cũ cũng được kết luận, nếu không đối soát kéo lượt về hàng chờ người.
        if ($scope['attempt']['reconciliation_state'] === 'manual_review' && !$records->hasUnresolvedReview($transactionId)) {
            $records->closeDeferredNotifications($transactionId, ApplyOutcome::IGNORED, $scope['now']);
            (new PaymentQueries($this->connection))->setReconciliation($transactionId, 'settled', null, $scope['now']);
        }
    }

    /** @param callable(array<string,mixed>,array<string,mixed>):void $work */
    private function withRefund(int $refundId, AuditActor $actor, callable $work): void
    {
        $transactionId = OwnedTransaction::read(fn (): ?int => (new RefundQueries($this->connection))->transactionIdOf($refundId));
        if ($transactionId === null) {
            throw RefundException::of(RefundException::NOT_FOUND);
        }
        $this->withCapture($transactionId, $actor, function (array $scope) use ($refundId, $work): void {
            $refund = array_column($scope['refunds'], null, 'id')[$refundId] ?? null;
            if ($refund === null) {
                throw RefundException::of(RefundException::NOT_FOUND);
            }
            $work($scope, $refund);
        });
    }

    /**
     * Mở transaction, khóa theo thứ tự chuẩn rồi giao `$work` ảnh chụp đã khóa: `pdo`, `now`, `booking`,
     * `attempt`, `reviews` (review có tiền), `refunds`.
     *
     * @template T
     * @param callable(array<string,mixed>):T $work
     * @return T
     */
    private function withCapture(int $transactionId, AuditActor $actor, callable $work): mixed
    {
        if ($actor->kind !== 'staff') {
            throw RefundException::of(RefundException::INVALID_INPUT);
        }
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw new LogicException('RefundLedger phải sở hữu transaction.');
        }
        $payments = new PaymentQueries($this->connection);
        $bookings = new BookingQueries($this->connection);
        $seats = new SeatAllocationQueries($this->connection);
        $booking = OwnedTransaction::read(function () use ($payments, $bookings, $transactionId): ?array {
            $attempt = $payments->find($transactionId);

            return $attempt === null ? null : $bookings->find((int) $attempt['booking_id']);
        });
        if ($booking === null) {
            throw RefundException::of(RefundException::NOT_FOUND);
        }

        $pdo = OwnedTransaction::begin($this->connection);
        try {
            $seats->lockShowtime((int) $booking['showtime_id']);
            $now = $seats->dbNow();
            $locked = $bookings->lockById((int) $booking['id']);
            $attempt = array_column($payments->lockByBooking((int) $booking['id']), null, 'id')[$transactionId] ?? null;
            if ($locked === null || $attempt === null) {
                throw new LogicException('Khoản thu mất liên kết dưới khóa.');
            }
            $queries = new RefundQueries($this->connection);
            $result = $work([
                'pdo' => $pdo, 'now' => $now, 'booking' => $locked, 'attempt' => $attempt,
                'reviews' => $queries->lockCaptureReviews($transactionId),
                'refunds' => $queries->lockByTransaction($transactionId),
            ]);
        } catch (Throwable $e) {
            $e = OwnedTransaction::driverError($e);
            OwnedTransaction::rollBack($this->connection, $pdo);
            if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062
                && str_contains($e->getMessage(), 'uq_refunds_provider_merchant_refund')) {
                throw RefundException::of(RefundException::DUPLICATE_REFUND_ID, $e);
            }
            throw $e;
        }
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable $e) {
            throw RefundException::of(RefundException::COMMIT_UNKNOWN, $e);
        }

        return $result;
    }

    /** @param array<string,mixed> $scope */
    private function assertRefundable(array $scope): void
    {
        if (!self::captured($scope['attempt'])) {
            throw RefundException::of(RefundException::NOT_CAPTURED);
        }
        if (!self::refundable($scope['attempt'], $scope['booking'])) {
            throw RefundException::of(RefundException::WINNING_PAYMENT);
        }
    }

    /** @param array<string,mixed> $attempt */
    private static function captured(array $attempt): bool
    {
        return $attempt['status'] === 'succeeded' && $attempt['captured_amount_vnd'] !== null;
    }

    /**
     * @param array<string,mixed> $attempt
     * @param array<string,mixed> $booking
     */
    private static function refundable(array $attempt, array $booking): bool
    {
        return self::captured($attempt) && (int) $booking['confirmed_payment_id'] !== (int) $attempt['id'];
    }

    /**
     * Phần đã thu chưa bị giữ chỗ, không âm: số mà yêu cầu hoàn mới sẽ lấy. Dùng cho trang đọc.
     *
     * @param array<string,mixed>       $attempt
     * @param list<array<string,mixed>> $refunds
     */
    public static function remaining(array $attempt, array $refunds): int
    {
        return self::captured($attempt) ? max(0, self::remainingOf($attempt, $refunds)) : 0;
    }

    /**
     * @param array<string,mixed>       $attempt
     * @param list<array<string,mixed>> $refunds
     */
    private static function remainingOf(array $attempt, array $refunds): int
    {
        return (int) $attempt['captured_amount_vnd']
            - array_sum(array_map('intval', array_column(self::filtered($refunds, self::RESERVING), 'amount_vnd')));
    }

    /**
     * @param list<array<string,mixed>> $refunds
     * @param list<string> $statuses
     * @return list<array<string,mixed>>
     */
    private static function filtered(array $refunds, array $statuses): array
    {
        return array_values(array_filter(
            $refunds,
            static fn (array $row): bool => in_array($row['status'], $statuses, true)
        ));
    }

    /**
     * @param array<string,mixed> $refund
     * @param list<string> $from
     */
    private function assertStep(array $refund, array $from, int $version): void
    {
        if (!in_array($refund['status'], $from, true)) {
            throw RefundException::of(RefundException::INVALID_STATE);
        }
        if ((int) $refund['version'] !== $version) {
            throw RefundException::of(RefundException::STALE_VERSION);
        }
    }

    /**
     * @param array<string,mixed> $scope
     * @param array<string,mixed> $values
     */
    private function insert(array $scope, AuditActor $actor, string $action, array $values): int
    {
        // Gắn với review có tiền còn mở mới nhất, nếu có.
        $open = array_filter($scope['reviews'], static fn (array $review): bool => $review['status'] !== 'resolved');
        $values += [
            'transaction_id' => (int) $scope['attempt']['id'],
            'review_id' => $open === [] ? null : (int) end($open)['id'],
            'provider' => $scope['attempt']['provider'],
            'merchant_account_code' => $scope['attempt']['merchant_account_code'],
            'requested_by' => $actor->userId,
        ];
        $id = (new RefundQueries($this->connection))->insert($values, $scope['now']);
        $this->audit($scope['pdo'], $actor, $action, 'refund', $id, null, $values);

        return $id;
    }

    /**
     * @param array<string,mixed> $scope
     * @param array<string,mixed> $refund
     * @param array<string,mixed> $values
     */
    private function change(array $scope, array $refund, AuditActor $actor, string $action, array $values): void
    {
        $id = (int) $refund['id'];
        if ((new RefundQueries($this->connection))->update($id, $values, $scope['now']) !== 1) {
            throw new LogicException('Refund đang khóa không cập nhật được.');
        }
        $this->audit($scope['pdo'], $actor, $action, 'refund', $id, $refund, $values + $refund);
    }

    /**
     * @param array<string,mixed>|null $before
     * @param array<string,mixed> $after
     */
    private function audit(PDO $pdo, AuditActor $actor, string $action, string $entity, int $id, ?array $before, array $after): void
    {
        $fields = array_flip(self::AUDIT_FIELDS[$entity]);
        (new AuditLogger(self::AUDIT_FIELDS))->record(
            $pdo,
            $actor,
            $action,
            $entity,
            $id,
            $before === null ? null : array_intersect_key($before, $fields),
            array_intersect_key($after, $fields)
        );
    }

    private function text(?string $value, int $max, string $reason): string
    {
        return OperatorInput::text($value, $max) ?? throw RefundException::of($reason);
    }

    private function timestamp(?string $value): string
    {
        return OperatorInput::utc($value) ?? throw RefundException::of(RefundException::EVIDENCE_REQUIRED);
    }

    private function assertPast(string $timestamp, string $now): void
    {
        if ($timestamp > $now) {
            throw RefundException::of(RefundException::EVIDENCE_REQUIRED);
        }
    }
}
