<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Console\ScheduleOutput;
use PHPUnit\Framework\TestCase;

/** Chỉ dòng bộ đếm của job được ra log container. */
final class ScheduleOutputTest extends TestCase
{
    public function test_keeps_only_counter_lines(): void
    {
        $output = "token=p10SECRET leak\n"
            . "expired_holds=3 showtimes=1\r\n"
            . "[expire-holds] Suất 5 lỗi: PDOException\n"
            . "claimed=1 queried=1 resolved=0 deferred=1 failed=0\n"
            . "expired_holds=3 showtimes=1 p10SECRET\n"
            . "SQLSTATE[HY000] [2002] host=db user=p10SECRET\n";

        $this->assertSame(
            "expired_holds=3 showtimes=1\nclaimed=1 queried=1 resolved=0 deferred=1 failed=0\n",
            ScheduleOutput::counters($output)
        );
    }

    /**
     * `schedule:run` đang viết dở dòng "Running [...]", còn `schedule:work` chuyển tiếp từng đoạn output sau
     * khi cắt `\n` ở đầu đoạn (`ScheduleWorkCommand`): bộ đếm vẫn phải đứng riêng một dòng.
     */
    public function test_counters_stay_on_their_own_line_after_schedule_work_relays_them(): void
    {
        $relayed = 'Running [cinema:expire-holds] '
            . ltrim(ScheduleOutput::logChunk("expired_holds=3 showtimes=1\n"), "\n")
            . "13s DONE\n";

        $this->assertContains('expired_holds=3 showtimes=1', explode("\n", $relayed));
        $this->assertSame('', ScheduleOutput::logChunk("Killed\n"), 'Không có bộ đếm thì không ghi gì.');
    }

    /** Dòng lý do query lỗi qua được nhờ mẫu chặt: thêm bất kỳ gì cũng bị loại. */
    public function test_keeps_only_exact_query_failure_lines(): void
    {
        $line = '[reconcile-payments] query_failed provider=vnpay attempt=12 reason=api_99';
        $output = $line . "\n" . $line . " secret=p10SECRET\n" . 'p10SECRET ' . $line . "\n"
            . "[reconcile-payments] query_failed provider=vnpay attempt=12 reason=Duplicate entry\n"
            . '[reconcile-payments] query_failed provider=vnpay attempt=12 reason=' . str_repeat('a', 41) . "\n";

        $this->assertSame($line . "\n", ScheduleOutput::counters($output));
    }

    public function test_keeps_cancel_failure_lines(): void
    {
        $line = '[reconcile-payments] cancel_failed provider=payos attempt=7 reason=http_400';
        $output = $line . "\n" . $line . " secret=p10SECRET\n"
            . "[reconcile-payments] other_failed provider=payos attempt=7 reason=http_400\n";

        $this->assertSame($line . "\n", ScheduleOutput::counters($output));
    }

    public function test_returns_empty_string_without_counter_lines(): void
    {
        $this->assertSame('', ScheduleOutput::counters(''));
        $this->assertSame('', ScheduleOutput::counters("Killed\n"));
    }
}
