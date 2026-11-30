<?php

declare(strict_types=1);

namespace App\Services\Payment;

use RuntimeException;
use Throwable;

/** Phân biệt từ chối nghiệp vụ với lỗi không xác nhận được transaction (khuôn BookingException). */
final class PaymentException extends RuntimeException
{
    public const BOOKING_NOT_FOUND = 'BOOKING_NOT_FOUND';
    public const BOOKING_NOT_PENDING = 'BOOKING_NOT_PENDING';
    public const PAYMENT_WINDOW_TOO_SHORT = 'PAYMENT_WINDOW_TOO_SHORT';
    public const ATTEMPT_IN_PROGRESS = 'ATTEMPT_IN_PROGRESS';
    public const PROVIDER_NOT_ALLOWED = 'PROVIDER_NOT_ALLOWED';
    public const INCONSISTENT_STATE = 'INCONSISTENT_STATE';
    /** Không tra được `payment_transactions` theo merchant_ref (applyVerified, M2b). */
    public const NOTIFICATION_TRANSACTION_NOT_FOUND = 'NOTIFICATION_TRANSACTION_NOT_FOUND';
    /** Ca ngoài phạm vi M2b (late/duplicate/mismatch) — D1 plan M2b, chờ M2c xử lý thật. */
    public const OUTCOME_REQUIRES_REVIEW = 'OUTCOME_REQUIRES_REVIEW';
    public const CALLER_TRANSACTION = 'CALLER_TRANSACTION';
    public const REVIEW_NOT_FOUND = 'REVIEW_NOT_FOUND';
    /** Đối soát tay: không có lượt đó, thao tác không hợp trạng thái, dữ liệu người vận hành nhập sai. */
    public const ATTEMPT_NOT_FOUND = 'ATTEMPT_NOT_FOUND';
    public const ACTION_NOT_ALLOWED = 'ACTION_NOT_ALLOWED';
    public const INVALID_INPUT = 'INVALID_INPUT';
    /** Chứng từ thu đã dùng để ghi khoản thu cho một lượt khác. */
    public const DUPLICATE_REFERENCE = 'DUPLICATE_REFERENCE';
    /** Lượt có thông báo mới sau lúc người vận hành xem: phải đọc lại rồi mới kết luận. */
    public const STALE_VIEW = 'STALE_VIEW';
    /** Review đã đóng, thuộc loại có tiền, hoặc lượt đã ghi nhận thu tiền. */
    public const REVIEW_NOT_RESOLVABLE = 'REVIEW_NOT_RESOLVABLE';
    /** Lượt đang được hỏi cổng (lease còn hạn): chạy lại sau. */
    public const REVIEW_BUSY = 'REVIEW_BUSY';
    public const COMMIT_OUTCOME_UNKNOWN = 'COMMIT_OUTCOME_UNKNOWN';
    public const TRANSACTION_CLOSE_FAILED = 'TRANSACTION_CLOSE_FAILED';
    public const ROLLBACK_FAILED = 'ROLLBACK_FAILED';

    /** @param array<string,mixed> $context */
    private function __construct(
        string $message,
        private readonly array $context,
        ?Throwable $previous = null,
        ?Throwable $graftedFrom = null
    ) {
        if ($graftedFrom !== null) {
            $message .= ' [gốc: ' . $graftedFrom->getMessage() . ']';
        }
        parent::__construct($message, 0, $previous);
    }

    /** @param array<string,mixed> $context */
    public static function of(
        string $reason,
        string $message,
        array $context = [],
        ?Throwable $previous = null,
        ?Throwable $graftedFrom = null
    ): self {
        return new self($message, ['reason' => $reason] + $context, $previous, $graftedFrom);
    }

    public function reason(): string
    {
        return $this->context['reason'];
    }

    public function isClientError(): bool
    {
        return in_array($this->reason(), [
            self::BOOKING_NOT_FOUND,
            self::BOOKING_NOT_PENDING,
            self::PAYMENT_WINDOW_TOO_SHORT,
            self::ATTEMPT_IN_PROGRESS,
            self::PROVIDER_NOT_ALLOWED,
        ], true);
    }

    /** @return array<string,mixed> */
    public function context(): array
    {
        return $this->context;
    }
}
