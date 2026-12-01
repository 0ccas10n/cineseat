<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/**
 * CreateShowtimeException — creator từ chối tạo draft suất, kèm `reason` xác định.
 *
 * Vì sao KHÔNG dùng `PublishException`: đây là hai quyết định nghiệp vụ khác
 * nhau trên hai đối tượng khác nhau (tạo `showtimes` vs ghi `showtime_seats`).
 * Nghiệp vụ tạo có các lý do từ chối mà nghiệp vụ publish không có — suất chưa
 * có id để mở khoá, phòng chưa có suất nào, input sai trước khi có dòng để
 * đọc lại — và gộp chúng vào một exception sẽ khiến caller phải đoán lý do đó
 * thuộc bước nào. Đúng convention `PublishException`/`IndeterminatePriceException`
 * của repo: `reason()` + `context()`.
 *
 * CHỈ báo lỗi nghiệp vụ của chính creator. Lỗi storage (`PDOException`) nổi lên
 * nguyên vẹn, không bọc thành một mã chung.
 */
final class CreateShowtimeException extends RuntimeException
{
    // --- Người gọi sai cách dùng ------------------------------------------
    public const CALLER_TRANSACTION = 'CALLER_TRANSACTION';

    // --- Input sai, chặn trước khi có bất kỳ SQL nào ----------------------
    public const INVALID_INPUT = 'INVALID_INPUT';

    // --- Nguồn không dùng được --------------------------------------------
    public const ROOM_NOT_FOUND = 'ROOM_NOT_FOUND';
    public const ROOM_INACTIVE = 'ROOM_INACTIVE';
    public const CINEMA_INACTIVE = 'CINEMA_INACTIVE';
    public const MOVIE_NOT_FOUND = 'MOVIE_NOT_FOUND';
    public const MOVIE_NOT_PUBLISHED = 'MOVIE_NOT_PUBLISHED';
    public const INVALID_DURATION = 'INVALID_DURATION';

    // --- Lịch --------------------------------------------------------------
    public const STARTS_IN_PAST = 'STARTS_IN_PAST';
    public const INVALID_TIME_WINDOW = 'INVALID_TIME_WINDOW';
    public const ROOM_BUSY = 'ROOM_BUSY';

    // --- Đường ghi bị hỏng trong lúc commit -------------------------------
    public const COMMIT_OUTCOME_UNKNOWN = 'COMMIT_OUTCOME_UNKNOWN';

    /** @param array<string,mixed> $context */
    private function __construct(
        string $reason,
        string $message,
        private readonly array $context,
        ?Throwable $previous = null,
        ?Throwable $graftedFrom = null
    ) {
        // Lỗi gốc ("rollback hỏng") không phải `previous` theo nghĩa PHP —
        // previous là chuỗi nhân quả, còn đây là lỗi đã bị nuốt. Ghép cả hai
        // vào message để không mất dấu vết của lỗi thật.
        if ($graftedFrom !== null) {
            $message .= ' [gốc: ' . $graftedFrom->getMessage() . ']';
        }

        parent::__construct($message, 0, $previous);
    }

    /**
     * @param array<string,mixed> $context
     * @param Throwable|null       $previous Lỗi gốc, khi lỗi mới chỉ là hệ quả.
     */
    public static function of(
        string $reason,
        string $message,
        array $context = [],
        ?Throwable $previous = null,
        ?Throwable $graftedFrom = null
    ): self {
        return new self(
            $reason,
            $message,
            ['reason' => $reason] + $context,
            $previous,
            $graftedFrom
        );
    }

    public function reason(): string
    {
        return $this->context['reason'];
    }

    /** @return array<string,mixed> */
    public function context(): array
    {
        return $this->context;
    }
}