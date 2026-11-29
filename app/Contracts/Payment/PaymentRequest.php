<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

/**
 * Dữ liệu tạo giao dịch gửi adapter; số tiền lấy từ booking dưới khóa, không từ client.
 * Bốn field cuối chỉ cổng thật cần (giờ UTC dạng `Y-m-d H:i:s.u`).
 */
final readonly class PaymentRequest
{
    public function __construct(
        public int $bookingId,
        public string $merchantRef,
        public int $amountVnd,
        public string $description,
        public ?string $bookingCode = null,
        public ?string $createdAtUtc = null,
        public ?string $expiresAtUtc = null,
        public ?string $clientIp = null
    ) {
    }
}
