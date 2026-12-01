<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\PaymentActionRequest;
use App\Services\Payment\ManualReconciliation;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;
use Throwable;

/**
 * Thao tác đối soát tay của trang "Thanh toán". Quyền và CSRF do AdminGate kiểm; luật và transaction ở
 * `ManualReconciliation`; web không gọi cổng.
 */
final class PaymentActionController
{
    use RespondsToMoneyAction;

    /** Mã lỗi công khai của từng lý do từ chối; lý do khác là 503. */
    private const REFUSALS = [
        PaymentException::INVALID_INPUT => [400, 'invalid_input'],
        PaymentException::ATTEMPT_NOT_FOUND => [404, 'attempt_not_found'],
        PaymentException::REVIEW_NOT_FOUND => [404, 'review_not_found'],
        PaymentException::ACTION_NOT_ALLOWED => [409, 'action_not_allowed'],
        PaymentException::STALE_VIEW => [409, 'stale_view'],
        PaymentException::DUPLICATE_REFERENCE => [409, 'duplicate_reference'],
        PaymentException::REVIEW_BUSY => [409, 'busy'],
        PaymentException::REVIEW_NOT_RESOLVABLE => [409, 'review_not_resolvable'],
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function requeue(PaymentActionRequest $request): Response
    {
        return $this->run('requeue', function (ManualReconciliation $service) use ($request): array {
            $service->requeue($request->attemptId(), $this->actor($request));

            return [];
        });
    }

    public function dismiss(PaymentActionRequest $request): Response
    {
        return $this->run('dismiss', function (ManualReconciliation $service) use ($request): array {
            $service->dismiss($request->attemptId(), $request->reference(), $this->actor($request));

            return [];
        });
    }

    public function recordCapture(PaymentActionRequest $request): Response
    {
        return $this->run('record-capture', fn (ManualReconciliation $service): array => [
            'refund_id' => $service->recordCapture(
                $request->attemptId(),
                $request->amountVnd(),
                $request->reference(),
                $request->paidAt(),
                $this->actor($request)
            ),
        ]);
    }

    public function investigate(PaymentActionRequest $request): Response
    {
        return $this->run('investigate', function (ManualReconciliation $service) use ($request): array {
            $service->startInvestigation($request->reviewId(), $this->actor($request));

            return [];
        });
    }

    public function resolve(PaymentActionRequest $request): Response
    {
        return $this->run('resolve', function (ManualReconciliation $service) use ($request): array {
            $service->resolveReview(
                $request->reviewId(),
                $request->resolutionCode(),
                $request->reference(),
                $request->latestNotificationId(),
                $this->actor($request)
            );

            return [];
        });
    }

    /** @param callable(ManualReconciliation):array<string,mixed> $work */
    private function run(string $action, callable $work): Response
    {
        $context = "admin.payments.{$action}";
        try {
            // Dựng registry trong `try`: cấu hình cổng sai ra 503 của route.
            return $this->done($work(new ManualReconciliation($this->connection, app(PaymentGatewayRegistry::class))));
        } catch (PaymentException $e) {
            if (isset(self::REFUSALS[$e->reason()])) {
                return $this->refused(...self::REFUSALS[$e->reason()]);
            }

            // Không rõ đã ghi chưa: người vận hành phải đọc lại trước khi làm tiếp.
            return $e->reason() === PaymentException::COMMIT_OUTCOME_UNKNOWN
                ? $this->unavailable($context, $e, 'commit_unknown') : $this->unavailable($context, $e);
        } catch (Throwable $e) {
            return $this->unavailable($context, $e);
        }
    }
}
