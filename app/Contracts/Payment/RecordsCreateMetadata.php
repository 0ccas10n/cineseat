<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

/**
 * Cổng cần lưu mốc thời gian đã gửi lúc tạo giao dịch (VNPay QueryDR đòi đúng `vnp_CreateDate` gốc).
 * `PaymentService` ghi các giá trị này ngay khi tạo attempt, trước khi gọi `createPayment()`, nên
 * `createPayment()` phải dùng đúng cùng đầu vào. Giờ UTC dạng `Y-m-d H:i:s.u`.
 */
interface RecordsCreateMetadata
{
    /** @return array{providerCreatedAt:string,providerCreatedAtRaw:string,gatewayExpiresAt:string} */
    public function createMetadata(string $createdAtUtc, string $expiresAtUtc): array;
}
