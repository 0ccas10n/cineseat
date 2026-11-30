<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** `?attempt_id=N` của chi tiết một lượt thanh toán. */
final class PaymentDetailRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        return ['attempt_id' => $this->queryPositiveInt('attempt_id')];
    }

    public function attemptId(): int
    {
        return $this->parsed('attempt_id');
    }
}
