<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Console\ScheduleSettings;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Hạn của job định kỳ; giá trị sai chỉ được ném khi đăng ký lịch, không khi nạp config. */
final class ScheduleSettingsTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\DataProvider('timeoutValues')]
    public function test_command_timeout_accepts_only_1_to_60(string $value, ?int $expected): void
    {
        if ($expected === null) {
            $this->expectException(InvalidArgumentException::class);
        }

        $this->assertSame($expected, ScheduleSettings::commandTimeout($value));
    }

    /** @return array<string,array{0:string,1:int|null}> */
    public static function timeoutValues(): array
    {
        return [
            'empty uses default' => ['', 60],
            'minimum' => ['1', 1],
            'maximum' => ['60', 60],
            'zero' => ['0', null],
            'above range' => ['61', null],
            'as long as the lock' => ['120', null],
            'leading zero' => ['05', null],
            'not a number' => ['60s', null],
            'trailing newline' => ["60\n", null],
        ];
    }

    public function test_loading_config_does_not_validate_the_timeout(): void
    {
        $previous = getenv('CINEMA_SCHEDULER_COMMAND_TIMEOUT');
        putenv('CINEMA_SCHEDULER_COMMAND_TIMEOUT=999');
        try {
            $config = require dirname(__DIR__, 3) . '/config/cinema/scheduler.php';

            $this->assertSame('999', $config['command_timeout_seconds']);
        } finally {
            putenv($previous === false ? 'CINEMA_SCHEDULER_COMMAND_TIMEOUT' : 'CINEMA_SCHEDULER_COMMAND_TIMEOUT=' . $previous);
        }
    }
}
