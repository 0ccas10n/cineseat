<?php

declare(strict_types=1);

namespace App\Console;

/** Lọc output của job định kỳ trước khi đưa ra log của container. */
final class ScheduleOutput
{
    private const COUNTER_LINE = '/\A[a-z_]+=\d+( [a-z_]+=\d+)*\z/';

    /** Chỉ giữ các dòng bộ đếm dạng `a=1 b=2`, mỗi dòng kết thúc bằng `\n`. */
    public static function counters(string $output): string
    {
        $lines = preg_grep(self::COUNTER_LINE, preg_split('/\r?\n/', $output) ?: []) ?: [];

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }
}
