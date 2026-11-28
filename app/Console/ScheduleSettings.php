<?php

declare(strict_types=1);

namespace App\Console;

use InvalidArgumentException;

/** Kiểm cấu hình lịch lúc đăng ký (chỉ tiến trình console), để giá trị sai không làm hỏng web request. */
final class ScheduleSettings
{
    /**
     * Mutex sống 120 s tính từ trước câu ghi mutex, mà câu đó có thể chờ khóa tới 50 s
     * (`innodb_lock_wait_timeout`): trần 60 s chừa đủ một lần chờ. Nghẽn khóa kéo dài hơn chỉ có thể làm
     * job chạy trùng, vốn an toàn nhờ khóa hàng và claim.
     */
    public const MAX_COMMAND_TIMEOUT_SECONDS = 60;

    /** @param string $value giá trị env thô, rỗng ⇒ hạn tối đa */
    public static function commandTimeout(string $value): int
    {
        if ($value === '') {
            return self::MAX_COMMAND_TIMEOUT_SECONDS;
        }
        if (preg_match('/\A[1-9][0-9]?\z/', $value) !== 1 || (int) $value > self::MAX_COMMAND_TIMEOUT_SECONDS) {
            throw new InvalidArgumentException('CINEMA_SCHEDULER_COMMAND_TIMEOUT phải là số nguyên 1..60.');
        }

        return (int) $value;
    }
}
