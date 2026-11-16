<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

/** Dữ liệu tạo giao dịch gửi adapter; số tiền lấy từ booking dưới khóa, không từ client. */
final readonly class PaymentRequest
{
    public function __construct(
        public int $bookingId,
        public string $merchantRef,
        public int $amountVnd,
        public string $description
    ) {
    }
}
