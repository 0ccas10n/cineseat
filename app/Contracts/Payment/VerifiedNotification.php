<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

/**
 * Thông báo đã qua kiểm chữ ký. `eventKey` 32 byte dùng dedupe `payment_notifications`
 * theo (provider, event_key) — tính từ field nghiệp vụ + trạng thái, không chỉ merchant_ref.
 */
final readonly class VerifiedNotification
{
    public const CAPTURED = 'captured';
    public const FAILED = 'failed';
    /** Provider báo có thể đã trừ tiền nhưng chưa chắc thành công: chỉ ghi review, không đổi đơn. */
    public const SUSPECT = 'suspect';
    /** Provider báo chưa thanh toán: chỉ lưu thông báo, không đổi đơn, lượt hay lịch đối soát. */
    public const IGNORED = 'ignored';

    /** @param array<string,mixed> $rawSafe */
    public function __construct(
        public string $merchantRef,
        public ?string $gatewayTransactionId,
        public int $amountVnd,
        public string $outcome,
        public string $eventKey,
        public ?string $providerPaidAt,
        public array $rawSafe
    ) {
    }
}
