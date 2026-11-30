<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** Form của sổ hoàn tiền; trường theo method của route. Nội dung chữ và trạng thái do `RefundLedger` kiểm. */
final class RefundActionRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        return match ($this->route()->getActionMethod()) {
            'request' => [
                'attempt_id' => $this->postPositiveInt('attempt_id'),
                'expected_amount_vnd' => $this->postPositiveInt('expected_amount_vnd'),
            ] + $this->postStrings(['reason']),
            'approve', 'markProcessing' => $this->step(),
            'cancel' => $this->step() + $this->postStrings(['reason']),
            // Ba trường chứng cứ tùy kết quả: vắng hoặc rỗng là không có.
            'recordResult' => $this->step() + $this->postStrings(['outcome']) + [
                'transferred_vnd' => $this->transferred(),
                'provider_refund_id' => $this->postOptionalString('provider_refund_id'),
                'evidence_reference' => $this->postOptionalString('evidence_reference'),
                'refunded_at' => $this->postOptionalString('refunded_at') === null
                    ? null : $this->postUtcTimestamp('refunded_at'),
            ],
            'recordExternal' => [
                'attempt_id' => $this->postPositiveInt('attempt_id'),
                'amount_vnd' => $this->postPositiveInt('amount_vnd'),
                'refunded_at' => $this->postUtcTimestamp('refunded_at'),
            ] + $this->postStrings(['provider_refund_id', 'evidence_reference']),
        };
    }

    public function attemptId(): int
    {
        return $this->parsed('attempt_id');
    }

    public function refundId(): int
    {
        return $this->parsed('refund_id');
    }

    /** Version người dùng đã xem; lệch thì sổ từ chối. */
    public function seenVersion(): int
    {
        return $this->parsed('version');
    }

    public function amountVnd(): int
    {
        return $this->parsed('amount_vnd');
    }

    /** Số tiền người vận hành đã xác nhận khi tạo yêu cầu. */
    public function expectedAmountVnd(): int
    {
        return $this->parsed('expected_amount_vnd');
    }

    public function transferredVnd(): int
    {
        return $this->parsed('transferred_vnd');
    }

    public function reason(): string
    {
        return $this->parsed('reason');
    }

    public function outcome(): string
    {
        return $this->parsed('outcome');
    }

    public function providerRefundId(): ?string
    {
        return $this->parsed('provider_refund_id');
    }

    public function evidence(): ?string
    {
        return $this->parsed('evidence_reference');
    }

    public function refundedAt(): ?string
    {
        return $this->parsed('refunded_at');
    }

    /**
     * Ghi `failed` bắt buộc nêu số đã chuyển được (`0` là không chuyển đồng nào). Kết quả khác được bỏ trống; số
     * khác 0 vẫn chuyển cho sổ để bị từ chối, không lặng lẽ bỏ đi.
     */
    private function transferred(): int
    {
        $value = $this->body()['transferred_vnd'] ?? '';
        if ($value === '0' || ($value === '' && ($this->body()['outcome'] ?? null) !== 'failed')) {
            return 0;
        }

        return $this->postPositiveInt('transferred_vnd');
    }

    /** @return array{refund_id:int,version:int} */
    private function step(): array
    {
        return ['refund_id' => $this->postPositiveInt('refund_id'), 'version' => $this->postPositiveInt('version')];
    }
}
