<?php

declare(strict_types=1);

namespace App\Tests\Feature\Console;

use App\Tests\TestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use InvalidArgumentException;

/** Lịch đăng ký trong `routes/console.php`; không chạy job, không chạm DB. */
final class ScheduleRegistrationTest extends TestCase
{
    public function test_registers_four_events_every_thirty_seconds(): void
    {
        $this->app->make(Kernel::class)->bootstrap();
        $events = array_values($this->app->make(Schedule::class)->events());

        $this->assertCount(4, $events);
        $this->assertSame('scheduler-heartbeat', $events[0]->description);
        $this->assertNull($events[0]->command);
        foreach ($events as $event) {
            $this->assertSame('* * * * *', $event->expression);
            $this->assertSame(30, $event->repeatSeconds);
            $this->assertTrue($event->evenInMaintenanceMode, 'Job phải chạy cả khi `artisan down`.');
            $this->assertFalse($event->runInBackground);
        }

        $jobs = array_slice($events, 1);
        $this->assertSame(
            ['cinema:expire-holds', 'cinema:expire-bookings', 'cinema:reconcile-payments'],
            array_map(static fn (Event $event): string => substr((string) strrchr($event->command, ' '), 1), $jobs)
        );
        foreach ($jobs as $event) {
            $this->assertStringStartsWith('timeout -s KILL 60 ', $event->command);
            $this->assertTrue($event->withoutOverlapping);
            $this->assertSame(2, $event->expiresAt);
            $this->assertLessThan($event->expiresAt * 60, 60, 'Hạn của job phải ngắn hơn tuổi mutex.');
            $this->assertMatchesRegularExpression('/\Acinema-schedule:cinema:[a-z-]+\z/', $event->mutexName());
        }
        $outputs = array_map(static fn (Event $event): string => $event->output, $jobs);
        $this->assertCount(3, array_unique($outputs), 'Mỗi job một file output.');
        foreach ($outputs as $output) {
            $this->assertStringStartsWith(sys_get_temp_dir() . '/', $output);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('timeoutValues')]
    public function test_command_timeout_accepts_only_1_to_110(string $value, ?int $expected): void
    {
        $previous = getenv('CINEMA_SCHEDULER_COMMAND_TIMEOUT');
        putenv('CINEMA_SCHEDULER_COMMAND_TIMEOUT=' . $value);
        try {
            if ($expected === null) {
                $this->expectException(InvalidArgumentException::class);
            }
            $config = require base_path('config/cinema/scheduler.php');
            $this->assertSame($expected, $config['command_timeout_seconds']);
        } finally {
            putenv($previous === false ? 'CINEMA_SCHEDULER_COMMAND_TIMEOUT' : 'CINEMA_SCHEDULER_COMMAND_TIMEOUT=' . $previous);
        }
    }

    /** @return array<string,array{0:string,1:int|null}> */
    public static function timeoutValues(): array
    {
        return [
            'empty uses default' => ['', 60],
            'minimum' => ['1', 1],
            'maximum' => ['110', 110],
            'zero' => ['0', null],
            'as long as the lock' => ['120', null],
            'above range' => ['111', null],
            'not a number' => ['60s', null],
        ];
    }
}
