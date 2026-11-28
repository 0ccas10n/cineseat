<?php

declare(strict_types=1);

namespace App\Console;

use InvalidArgumentException;

/** Kiểm cấu hình lịch lúc đăng ký (chỉ tiến trình console), để giá trị sai không làm hỏng web request. */
final class ScheduleSettings
{
    /**
     * Mutex sống 120 s tính từ trước câu INSERT, mà câu đó có thể chờ khóa tới 50 s
     * (`innodb_lock_wait_timeout`): hạn quá 60 s thì job có thể sống lâu hơn mutex của nó.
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
