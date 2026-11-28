<?php

declare(strict_types=1);

/**
 * Một lượt qua lịch thật của app rồi thoát (không lặp trong phút như `schedule:run`) — KHÔNG phải code
 * production.
 *
 * Cách chạy: php tests/Support/schedule_tick.php [--only=<tên lệnh artisan>]
 * In `ran <tên> exit=<n>` hoặc `skipped <tên>`; thoát 1 khi có job mã khác 0.
 */

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';

if (getenv('CINEMA_VERIFY_STACK') !== '1' || getenv('CINEMA_DB_NAME') !== 'cinema_booking_test') {
    fwrite(STDERR, "sai môi trường\n");
    exit(2);
}

$only = null;
foreach (array_slice($argv, 1) as $argument) {
    if (!str_starts_with($argument, '--only=')) {
        fwrite(STDERR, "tham số không hợp lệ\n");
        exit(2);
    }
    $only = substr($argument, strlen('--only='));
}

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$failed = false;
$matched = 0;
foreach ($app->make(Schedule::class)->events() as $event) {
    // Event lệnh nhận tên là từ cuối của chuỗi lệnh; event closure dùng mô tả.
    $name = $event->command === null ? (string) $event->description : (string) strrchr(' ' . $event->command, ' ');
    $name = trim($name);
    if ($only !== null && $name !== $only) {
        continue;
    }
    $matched++;
    if (!$event->isDue($app) || !$event->filtersPass($app)) {
        echo "skipped {$name}\n";
        continue;
    }
    $event->run($app);
    if ($event->skippedBecauseOverlapping) {
        echo "skipped {$name}\n";
        continue;
    }
    echo "ran {$name} exit={$event->exitCode}\n";
    $failed = $failed || $event->exitCode !== 0;
}

if ($matched === 0) {
    fwrite(STDERR, "không có event khớp\n");
    exit(2);
}
exit($failed ? 1 : 0);
