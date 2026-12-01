<?php

declare(strict_types=1);

namespace App\Tests\Feature\Console;

use App\Tests\TestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;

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
}
