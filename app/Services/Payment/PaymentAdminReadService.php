<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Database\OwnedTransaction;
use App\Services\BookingQueries;
use App\Services\SeatAllocationQueries;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Đọc cho trang "Thanh toán" của quản trị (M7 D9): danh sách "Cần xử lý" và chi tiết một lượt kèm thao tác đang
 * được phép. Chỉ đọc, không khóa; thao tác được phép hỏi chính luật của `ManualReconciliation` và `RefundLedger`,
 * và hai service đó kiểm lại dưới khóa khi ghi.
 *
 * Cổng "đang phục vụ" tính theo cấu hình của tiến trình web; khác scheduler thì số `skipped` lệch log.
 *
 * Không trả URL thanh toán, khóa, mã sự kiện hay payload của cổng.
 */
final class PaymentAdminReadService
{
    public const GROUPS = ['review', 'manual', 'skipped'];

    public function __construct(
        private readonly Connection $connection,
        private readonly PaymentGatewayRegistry $registry
    ) {
    }

    /**
     * @return array{items:list<array<string,mixed>>,has_more:bool,counts:array<string,int>} hàng DB thô, mới trước
     */
    public function attention(string $group, int $page, int $perPage): array
    {
        return $this->snapshot(function () use ($group, $page, $perPage): array {
            $payments = new PaymentQueries($this->connection);
            $now = (new SeatAllocationQueries($this->connection))->dbNow();
            $targets = $this->registry->queryTargets();
            $counts = [];
            foreach (self::GROUPS as $name) {
                $counts[$name] = $payments->countAttention($name, $now, 60, $targets);
            }
            $rows = $payments->attention($group, $now, 60, $targets, $perPage + 1, ($page - 1) * $perPage);
            $hasMore = count($rows) > $perPage;
            $rows = array_slice($rows, 0, $perPage);
            $reasons = $this->connection->table('payment_reviews')
                ->whereIn('transaction_id', array_column($rows, 'id'))
                ->where('status', '<>', 'resolved')
                ->orderBy('id')->get(['transaction_id', 'reason'])->groupBy('transaction_id');
            foreach ($rows as &$row) {
                $row['review_reasons'] = ($reasons[$row['id']] ?? new Collection())->pluck('reason')->all();
            }

            return ['items' => $rows, 'has_more' => $hasMore, 'counts' => $counts];
        });
    }

    /** @return array<string,mixed>|null null khi không có lượt đó; giá trị thời gian là chuỗi DB UTC */
    public function detail(int $attemptId): ?array
    {
        return $this->snapshot(function () use ($attemptId): ?array {
            $attempt = (new PaymentQueries($this->connection))->find($attemptId);
            if ($attempt === null) {
                return null;
            }
            $booking = (new BookingQueries($this->connection))->find((int) $attempt['booking_id']);
            $now = (new SeatAllocationQueries($this->connection))->dbNow();
            $records = new PaymentRecordQueries($this->connection);
            $reviews = $this->rows('payment_reviews', $attemptId, ['id', 'reason', 'status', 'resolution_code',
                'action_reference', 'notes', 'resolved_at', 'created_at']);
            $refunds = $this->rows('refunds', $attemptId, ['id', 'public_code', 'review_id', 'amount_vnd', 'status',
                'version', 'reason', 'provider_refund_id', 'evidence_reference', 'provider_refunded_at', 'created_at']);
            $notifications = $this->rows('payment_notifications', $attemptId, ['id', 'source', 'result_code',
                'observed_amount_vnd', 'signature_valid', 'received_at']);
            // Lượt đang được hỏi cổng thì thao tác tay bị từ chối cho tới khi lease nhả.
            $busy = $attempt['reconcile_locked_until'] !== null && (string) $attempt['reconcile_locked_until'] > $now;
            $unresolved = array_filter($reviews, static fn (array $review): bool => $review['status'] !== 'resolved') !== [];
            $manual = $busy ? [] : ManualReconciliation::attemptActions(
                $attempt,
                $booking,
                $this->registry->serves($attempt),
                $unresolved,
                $records->hasDeferredReview($attemptId)
            );
            foreach ($reviews as &$review) {
                $review['actions'] = $review['status'] === 'open' ? ['investigate'] : [];
                $review['resolution_codes'] = $busy ? []
                    : ManualReconciliation::resolutionCodes($attempt, $booking, $review, $reviews, $refunds);
            }
            unset($review);
            foreach ($refunds as &$refund) {
                $refund['actions'] = RefundLedger::refundActions($refund, $attempt, $booking, $refunds);
            }
            unset($refund);

            return [
                'attempt' => $attempt,
                'booking' => $booking,
                'reviews' => $reviews,
                'refunds' => $refunds,
                'notifications' => $notifications,
                'audit' => $this->audit($attemptId, array_column($reviews, 'id'), array_column($refunds, 'id')),
                'latest_notification_id' => $notifications === [] ? 0 : (int) end($notifications)['id'],
                'busy' => $busy,
                'refund_remaining_vnd' => RefundLedger::remaining($attempt, $refunds),
                'actions' => array_merge($manual, RefundLedger::attemptActions($attempt, $booking, $refunds)),
            ];
        });
    }

    /**
     * Mọi câu đọc của một trang dùng chung một ảnh chụp, để trạng thái, thông báo mới nhất và thao tác được
     * phép khớp nhau khi webhook ghi xen giữa. Không khóa hàng nào.
     *
     * @template T
     * @param callable():T $query
     * @return T
     */
    private function snapshot(callable $query): mixed
    {
        $pdo = OwnedTransaction::begin($this->connection, true);
        try {
            $result = $query();
        } catch (Throwable $e) {
            $e = OwnedTransaction::driverError($e);
            OwnedTransaction::rollBack($this->connection, $pdo);
            throw $e;
        }
        // COMMIT lỗi thì `commit()` bỏ kết nối rồi ném: không để câu ghi sau rơi vào transaction đọc.
        OwnedTransaction::commit($this->connection, $pdo);

        return $result;
    }

    /**
     * @param list<string> $columns
     * @return list<array<string,mixed>>
     */
    private function rows(string $table, int $attemptId, array $columns): array
    {
        return $this->connection->table($table)->where('transaction_id', $attemptId)->orderBy('id')->get($columns)
            ->map(static fn (object $row): array => (array) $row)->all();
    }

    /**
     * @param list<int|string> $reviewIds
     * @param list<int|string> $refundIds
     * @return list<array<string,mixed>>
     */
    private function audit(int $attemptId, array $reviewIds, array $refundIds): array
    {
        $entities = ['payment_transaction' => [$attemptId], 'payment_review' => $reviewIds, 'refund' => $refundIds];

        return $this->connection->table('audit_logs')
            ->where(function ($query) use ($entities): void {
                foreach ($entities as $type => $ids) {
                    $query->orWhere(fn ($one) => $one->where('entity_type', $type)->whereIn('entity_id', $ids));
                }
            })
            ->orderBy('id')
            ->get(['action', 'entity_type', 'entity_id', 'actor_kind', 'actor_user_id', 'after_safe', 'created_at'])
            ->map(static fn (object $row): array => (array) $row)->all();
    }
}
