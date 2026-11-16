<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

/** Kết quả xử lý thông báo (đã commit hay chưa) để adapter dựng ack đúng contract provider. */
final readonly class NotificationOutcome
{
    public function __construct(
        public bool $accepted,
        public ?string $reason
    ) {
    }
}
