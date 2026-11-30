<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\RefundActionRequest;
use App\Services\Payment\RefundException;
use App\Services\Payment\RefundLedger;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;
use Throwable;

/**
 * Sổ hoàn tiền qua web. Tiền chuyển tay ngoài hệ thống (Q3): route chỉ ghi sổ. Quyền và CSRF do AdminGate
 * kiểm; máy trạng thái, hạn mức và transaction ở `RefundLedger`. Mã lỗi là `reason()` của sổ.
 */
final class RefundController
{
    use RespondsToMoneyAction;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function request(RefundActionRequest $request): Response
    {
        return $this->run('request', fn (RefundLedger $ledger): array => [
            'refund_id' => $ledger->request(
                $request->attemptId(),
                $request->reason(),
                $this->actor($request),
                $request->expectedAmountVnd()
            ),
        ]);
    }

    public function approve(RefundActionRequest $request): Response
    {
        return $this->run('approve', function (RefundLedger $ledger) use ($request): array {
            $ledger->approve($request->refundId(), $request->seenVersion(), $this->actor($request));

            return [];
        });
    }

    public function cancel(RefundActionRequest $request): Response
    {
        return $this->run('cancel', function (RefundLedger $ledger) use ($request): array {
            $ledger->cancel($request->refundId(), $request->seenVersion(), $request->reason(), $this->actor($request));

            return [];
        });
    }

    public function markProcessing(RefundActionRequest $request): Response
    {
        return $this->run('mark-processing', function (RefundLedger $ledger) use ($request): array {
            $ledger->markProcessing($request->refundId(), $request->seenVersion(), $this->actor($request));

            return [];
        });
    }

    public function recordResult(RefundActionRequest $request): Response
    {
        return $this->run('record-result', function (RefundLedger $ledger) use ($request): array {
            $ledger->recordResult(
                $request->refundId(),
                $request->seenVersion(),
                $request->outcome(),
                $request->providerRefundId(),
                $request->evidence(),
                $request->refundedAt(),
                $this->actor($request),
                $request->transferredVnd()
            );

            return [];
        });
    }

    public function recordExternal(RefundActionRequest $request): Response
    {
        return $this->run('record-external', fn (RefundLedger $ledger): array => [
            'refund_id' => $ledger->recordExternal(
                $request->attemptId(),
                $request->amountVnd(),
                (string) $request->providerRefundId(),
                (string) $request->evidence(),
                (string) $request->refundedAt(),
                $this->actor($request)
            ),
        ]);
    }

    /** @param callable(RefundLedger):array<string,mixed> $work */
    private function run(string $action, callable $work): Response
    {
        $context = "admin.refunds.{$action}";
        try {
            return $this->done($work(new RefundLedger($this->connection)));
        } catch (RefundException $e) {
            return match ($e->reason()) {
                RefundException::INVALID_INPUT, RefundException::EVIDENCE_REQUIRED => $this->refused(400, $e->reason()),
                RefundException::NOT_FOUND => $this->refused(404, $e->reason()),
                // Không rõ đã ghi chưa: người vận hành phải đọc lại trước khi chuyển tiền.
                RefundException::COMMIT_UNKNOWN => $this->unavailable($context, $e, $e->reason()),
                default => $this->refused(409, $e->reason()),
            };
        } catch (Throwable $e) {
            return $this->unavailable($context, $e);
        }
    }
}
