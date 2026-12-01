<?php

declare(strict_types=1);

namespace App\Console;

/** Lọc output của job định kỳ trước khi đưa ra log của container. */
final class ScheduleOutput
{
    /** Dòng bộ đếm, hoặc dòng lý do query hay hủy link lỗi của đối soát (mọi phần đều từ tập ký tự cố định). */
    private const ALLOWED_LINE = '/\A(?:[a-z_]+=\d+(?: [a-z_]+=\d+)*'
        . '|\[reconcile-payments\] (?:query|cancel)_failed provider=[a-z]+ attempt=\d+ reason=[a-z0-9_]{1,40})\z/';

    /**
     * Đoạn ghi ra stdout của `schedule:run`, nơi dòng "Running [...]" còn đang viết dở. Bắt đầu bằng dấu cách
     * rồi mới xuống dòng vì `schedule:work` cắt `\n` ở đầu mỗi đoạn output nó chuyển tiếp.
     */
    public static function logChunk(string $output): string
    {
        $counters = self::counters($output);

        return $counters === '' ? '' : " \n" . $counters;
    }

    /** Chỉ giữ dòng khớp đúng mẫu cho phép, mỗi dòng kết thúc bằng `\n`. */
    public static function counters(string $output): string
    {
        $lines = preg_grep(self::ALLOWED_LINE, preg_split('/\r?\n/', $output) ?: []) ?: [];

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }
}
