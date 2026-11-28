<?php

declare(strict_types=1);

use App\Console\ScheduleOutput;
use App\Console\ScheduleSettings;
use Illuminate\Console\Application as Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Stringable;

/*
 * Lịch chạy bởi `artisan schedule:work` (service `scheduler`). Mọi job chạy lúc `artisan down` vì ghế và đơn
 * quá hạn vẫn phải được trả.
 */

// Đứng đầu để mỗi lượt `schedule:run` báo còn sống trước khi chờ job; healthcheck chỉ đọc tuổi file.
Schedule::call(static function (): void {
    $path = (string) config('cinema.scheduler.heartbeat');
    if ($path === '') {
        return;
    }
    // `touch` một thư mục vẫn thành công nhưng healthcheck cần file thường.
    if ((file_exists($path) && !is_file($path)) || !@touch($path)) {
        throw new RuntimeException('Không ghi được heartbeat của scheduler.');
    }
})->name('scheduler-heartbeat')->everyThirtySeconds()->evenInMaintenanceMode();

/*
 * Image không có pcntl: framework không giới hạn được thời gian chạy và không nhả mutex khi bị giết. Vì vậy
 * `timeout` giết job quá hạn, và mutex hết hạn sau 2 phút (dài hơn hạn job, xem ScheduleSettings) thay cho
 * 24 giờ mặc định.
 */
$timeout = ScheduleSettings::commandTimeout((string) config('cinema.scheduler.command_timeout_seconds'));

foreach (['cinema:expire-holds', 'cinema:expire-bookings', 'cinema:reconcile-payments'] as $command) {
    Schedule::exec(sprintf(
        'timeout -s KILL %d %s',
        $timeout,
        Artisan::formatCommandString($command)
    ))
        ->everyThirtySeconds()
        // Tên mutex không phụ thuộc chuỗi lệnh, để đổi hạn không tách thành hai khóa.
        ->createMutexNameUsing('cinema-schedule:' . $command)
        ->withoutOverlapping((int) config('cinema.scheduler.overlap_expires_minutes'))
        ->evenInMaintenanceMode()
        ->sendOutputTo(sys_get_temp_dir() . '/' . str_replace(':', '-', $command) . '.schedule.log')
        // Chỉ dòng bộ đếm ra log của container; thông báo khác của job có thể chứa dữ liệu.
        ->thenWithOutput(static function (Stringable $output): void {
            $counters = ScheduleOutput::counters((string) $output);
            if ($counters !== '') {
                // `schedule:run` đang viết dở dòng "Running [...]": xuống dòng để bộ đếm đứng riêng.
                fwrite(STDOUT, "\n" . $counters);
            }
        });
}
