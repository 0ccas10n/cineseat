<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\PaymentDetailRequest;
use App\Http\Requests\Admin\PaymentListRequest;
use App\Http\Responses\AdminResponses;
use App\Services\Payment\PaymentAdminReadService;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Support\ExceptionSummary;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;
use Throwable;

/**
 * JSON đọc của trang "Thanh toán": lượt cần xử lý và chi tiết. Quyền do AdminGate kiểm; mọi response `no-store`
 * vì chứa thông tin khách và chứng từ.
 */
final class PaymentController
{
    use FormatsAdminValues;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function index(PaymentListRequest $request): Response
    {
        try {
            $result = $this->service()->attention($request->group(), $request->page(), $request->perPage());
            $items = array_map(fn (array $row): array => [
                'attempt_id' => (int) $row['id'],
                'booking_code' => (string) $row['booking_code'],
                'provider' => (string) $row['provider'],
                'amount_vnd' => (int) $row['amount_vnd'],
                'captured_amount_vnd' => $this->nullableInt($row['captured_amount_vnd']),
                'status' => (string) $row['status'],
                'reconciliation_state' => (string) $row['reconciliation_state'],
                'review_reasons' => $row['review_reasons'],
                'created_at' => $this->utcDateTime($row['created_at']),
            ], $result['items']);
        } catch (Throwable $e) {
            return $this->failure('index', $e);
        }

        return $this->respond(200, [
            'ok' => true,
            'items' => $items,
            'pagination' => [
                'page' => $request->page(), 'per_page' => $request->perPage(), 'has_more' => $result['has_more'],
            ],
            'counts' => $result['counts'],
        ]);
    }

    public function detail(PaymentDetailRequest $request): Response
    {
        try {
            $detail = $this->service()->detail($request->attemptId());
            if ($detail === null) {
                return $this->respond(404, ['ok' => false, 'error' => 'attempt_not_found']);
            }
            $payload = $this->detailPayload($detail);
        } catch (Throwable $e) {
            return $this->failure('detail', $e);
        }

        return $this->respond(200, ['ok' => true] + $payload);
    }

    /**
     * @param array<string,mixed> $detail
     * @return array<string,mixed>
     */
    private function detailPayload(array $detail): array
    {
        $attempt = $detail['attempt'];
        $booking = $detail['booking'];

        return [
            'attempt' => [
                'id' => (int) $attempt['id'],
                'payment_code' => (string) $attempt['public_code'],
                'provider' => (string) $attempt['provider'],
                'merchant_ref' => (string) $attempt['merchant_ref'],
                'gateway_transaction_id' => $this->nullableString($attempt['gateway_transaction_id']),
                'amount_vnd' => (int) $attempt['amount_vnd'],
                'captured_amount_vnd' => $this->nullableInt($attempt['captured_amount_vnd']),
                'status' => (string) $attempt['status'],
                'reconciliation_state' => (string) $attempt['reconciliation_state'],
            ] + $this->times($attempt, [
                'provider_paid_at', 'captured_observed_at', 'last_queried_at', 'next_reconcile_at', 'created_at',
            ]),
            'booking' => [
                'code' => (string) $booking['public_code'],
                'status' => (string) $booking['status'],
                'total_vnd' => (int) $booking['total_vnd'],
                'customer_name' => (string) $booking['customer_name'],
                'customer_email' => (string) $booking['customer_email'],
                'customer_phone' => $this->nullableString($booking['customer_phone']),
                'winning' => (int) $booking['confirmed_payment_id'] === (int) $attempt['id'],
            ] + $this->times($booking, ['expires_at']),
            'reviews' => array_map(fn (array $review): array => [
                'id' => (int) $review['id'],
                'reason' => (string) $review['reason'],
                'status' => (string) $review['status'],
                'resolution_code' => $this->nullableString($review['resolution_code']),
                'action_reference' => $this->nullableString($review['action_reference']),
                'notes' => $this->nullableString($review['notes']),
                'actions' => $review['actions'],
                'resolution_codes' => $review['resolution_codes'],
            ] + $this->times($review, ['resolved_at', 'created_at']), $detail['reviews']),
            'refunds' => array_map(fn (array $refund): array => [
                'id' => (int) $refund['id'],
                'code' => (string) $refund['public_code'],
                'review_id' => $this->nullableInt($refund['review_id']),
                'amount_vnd' => (int) $refund['amount_vnd'],
                'status' => (string) $refund['status'],
                'version' => (int) $refund['version'],
                'reason' => (string) $refund['reason'],
                'provider_refund_id' => $this->nullableString($refund['provider_refund_id']),
                'evidence_reference' => $this->nullableString($refund['evidence_reference']),
                'actions' => $refund['actions'],
            ] + $this->times($refund, ['provider_refunded_at', 'created_at']), $detail['refunds']),
            'notifications' => array_map(fn (array $row): array => [
                'id' => (int) $row['id'],
                'source' => (string) $row['source'],
                'result_code' => $this->nullableString($row['result_code']),
                'observed_amount_vnd' => $this->nullableInt($row['observed_amount_vnd']),
                'signature_valid' => (bool) $row['signature_valid'],
            ] + $this->times($row, ['received_at']), $detail['notifications']),
            'audit' => array_map(fn (array $row): array => [
                'action' => (string) $row['action'],
                'entity_type' => (string) $row['entity_type'],
                'entity_id' => (int) $row['entity_id'],
                'actor_kind' => (string) $row['actor_kind'],
                'actor_user_id' => $this->nullableInt($row['actor_user_id']),
                'after' => $row['after_safe'] === null ? null : json_decode((string) $row['after_safe'], true),
            ] + $this->times($row, ['created_at']), $detail['audit']),
            'latest_notification_id' => $detail['latest_notification_id'],
            'busy' => $detail['busy'],
            'refund_remaining_vnd' => $detail['refund_remaining_vnd'],
            'actions' => $detail['actions'],
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $columns
     * @return array<string,string|null>
     */
    private function times(array $row, array $columns): array
    {
        $times = [];
        foreach ($columns as $column) {
            $times[$column] = $this->nullableUtcDateTime($row[$column]);
        }

        return $times;
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    /** @param array<string,mixed> $payload */
    private function respond(int $status, array $payload): Response
    {
        return AdminResponses::json($status, $payload)->header('Cache-Control', 'no-store');
    }

    private function failure(string $action, Throwable $e): Response
    {
        error_log("[admin.payments.{$action}] failure: " . ExceptionSummary::of($e));

        return $this->respond(503, ['ok' => false, 'error' => 'service_unavailable']);
    }

    private function service(): PaymentAdminReadService
    {
        // Dựng registry trong `try` của action: cấu hình cổng sai ra 503 của route.
        return new PaymentAdminReadService($this->connection, app(PaymentGatewayRegistry::class));
    }
}
