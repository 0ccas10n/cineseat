<?php

declare(strict_types=1);

namespace App\Console;

/** Lọc output của job định kỳ trước khi đưa ra log của container. */
final class ScheduleOutput
{
    private const COUNTER_LINE = '/\A[a-z_]+=\d+( [a-z_]+=\d+)*\z/';

    /**
     * Đoạn ghi ra stdout của `schedule:run`, nơi dòng "Running [...]" còn đang viết dở. Bắt đầu bằng dấu cách
     * rồi mới xuống dòng vì `schedule:work` cắt `\n` ở đầu mỗi đoạn output nó chuyển tiếp.
     */
    public static function logChunk(string $output): string
    {
        $counters = self::counters($output);

        return $counters === '' ? '' : " \n" . $counters;
    }

    /** Chỉ giữ các dòng bộ đếm dạng `a=1 b=2`, mỗi dòng kết thúc bằng `\n`. */
    public static function counters(string $output): string
    {
        $lines = preg_grep(self::COUNTER_LINE, preg_split('/\r?\n/', $output) ?: []) ?: [];

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }
}
