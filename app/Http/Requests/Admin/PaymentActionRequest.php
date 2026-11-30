<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use InvalidArgumentException;

/** Form của thao tác đối soát tay; trường theo method của route. Nội dung chữ do service kiểm. */
final class PaymentActionRequest extends AdminFormRequest
{
    protected function parse(): array
    {
        return match ($this->route()->getActionMethod()) {
            'requeue' => ['attempt_id' => $this->postPositiveInt('attempt_id')],
            'dismiss' => ['attempt_id' => $this->postPositiveInt('attempt_id')] + $this->postStrings(['reference']),
            'investigate' => ['review_id' => $this->postPositiveInt('review_id')],
            'resolve' => [
                'review_id' => $this->postPositiveInt('review_id'),
                'latest_notification_id' => $this->seenNotification(),
            ] + $this->postStrings(['resolution_code', 'reference']),
            'recordCapture' => [
                'attempt_id' => $this->postPositiveInt('attempt_id'),
                'amount_vnd' => $this->postPositiveInt('amount_vnd'),
                'paid_at' => $this->postUtcTimestamp('paid_at'),
            ] + $this->postStrings(['reference']),
        };
    }

    public function attemptId(): int
    {
        return $this->parsed('attempt_id');
    }

    public function reviewId(): int
    {
        return $this->parsed('review_id');
    }

    public function amountVnd(): int
    {
        return $this->parsed('amount_vnd');
    }

    public function reference(): string
    {
        return $this->parsed('reference');
    }

    public function resolutionCode(): string
    {
        return $this->parsed('resolution_code');
    }

    public function latestNotificationId(): int
    {
        return $this->parsed('latest_notification_id');
    }

    public function paidAt(): string
    {
        return $this->parsed('paid_at');
    }

    /** `0` = lượt chưa có thông báo nào lúc người vận hành xem. */
    private function seenNotification(): int
    {
        if (($this->body()['latest_notification_id'] ?? null) === '0') {
            return 0;
        }

        return $this->postPositiveInt('latest_notification_id');
    }
}
