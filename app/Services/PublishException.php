<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/**
 * PublishException — publisher từ chối công bố một suất, kèm `reason` xác định.
 *
 * Vì sao cần exception riêng thay vì `RuntimeException` trần: mỗi lý do bị
 * từ chối là một quyết định nghiệp vụ KHÁC NHAU — người gọi phải phân biệt
 * được "suất không tồn tại", "dữ liệu bất nhất", "phòng đang bận" với "nguồn
 * đã đổi", và đó là lý do đã chốt trong hợp đồng. Bọc tất cả vào một mã
 * đơn lẻ sẽ xoá đúng thông tin đó. Convention đúng nhất trong repo là
 * `IndeterminatePriceException` (reason + `context()`), nên lớp này bám theo
 * đúng hình dạng đó.
 *
 * KHÔNG dùng để báo lỗi hệ thống: `PDOException` từ storage vẫn nổi lên
 * nguyên vẹn cùng `IndeterminatePriceException`, để không biến mọi lỗi thành
 * một mã. Trạng thái HTTP chưa chốt (chưa có controller nào ánh xạ) ⇒
 * `statusCode()` = 409 cho xung đột state/nguồn và 404 cho `NOT_FOUND`,
 * đúng như `statusCode()` của `IndeterminatePriceException` chỉ mang giá trị
 * đặt sẵn.
 */
final class PublishException extends RuntimeException
{
    // --- Không tồn tại / không tìm thấy -------------------------------------
    public const NOT_FOUND = 'NOT_FOUND';

    // --- Dữ liệu bất nhất (tồn tại từ trước, publisher không tự sửa) --------
    public const INCONSISTENT_STATE = 'INCONSISTENT_STATE';
    public const ROOM_CHANGED = 'ROOM_CHANGED';

    // --- Người gọi sai cách dùng ------------------------------------------
    public const CALLER_TRANSACTION = 'CALLER_TRANSACTION';

    // --- Lịch --------------------------------------------------------------
    public const ROOM_BUSY = 'ROOM_BUSY';

    // --- Nguồn để tạo inventory --------------------------------------------
    public const MOVIE_NOT_PUBLISHED = 'MOVIE_NOT_PUBLISHED';
    public const CINEMA_INACTIVE = 'CINEMA_INACTIVE';
    public const ROOM_INACTIVE = 'ROOM_INACTIVE';
    public const STARTS_IN_PAST = 'STARTS_IN_PAST';
    public const INVALID_TIME_WINDOW = 'INVALID_TIME_WINDOW';
    public const NO_SEATS = 'NO_SEATS';
    public const NO_ACTIVE_SEAT = 'NO_ACTIVE_SEAT';
    public const INVALID_ROW_MAPPING = 'INVALID_ROW_MAPPING';
    public const SEAT_TYPE_INACTIVE = 'SEAT_TYPE_INACTIVE';

    // --- Đường ghi bị hỏng trong lúc insert --------------------------------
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

    public function statusCode(): int
    {
        return $this->reason === self::NOT_FOUND ? 404 : 409;
    }
}