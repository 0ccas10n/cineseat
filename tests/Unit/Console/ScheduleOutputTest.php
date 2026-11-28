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

    public function test_returns_empty_string_without_counter_lines(): void
    {
        $this->assertSame('', ScheduleOutput::counters(''));
        $this->assertSame('', ScheduleOutput::counters("Killed\n"));
    }
}
