<?php

declare(strict_types=1);

/**
 * Cấu hình job định kỳ đăng ký ở routes/console.php.
 *
 * - command_timeout_seconds: giá trị thô của CINEMA_SCHEDULER_COMMAND_TIMEOUT (hạn mỗi job, quá hạn ⇒
 *   SIGKILL); ScheduleSettings kiểm lúc đăng ký lịch.
 * - overlap_expires_minutes: tuổi mutex chống chạy chồng; luôn dài hơn hạn của job.
 * - heartbeat: file `scheduler` chạm mỗi lượt cho healthcheck (env CINEMA_SCHEDULER_HEARTBEAT, rỗng ⇒ không ghi).
 *
 * Ba khóa interval_seconds, job_timeout_seconds, jobs chỉ còn bin/scheduler.php dùng.
 */

return [
    'command_timeout_seconds' => (string) getenv('CINEMA_SCHEDULER_COMMAND_TIMEOUT'),
    'overlap_expires_minutes' => 2,
    'heartbeat' => (string) getenv('CINEMA_SCHEDULER_HEARTBEAT'),

    'interval_seconds' => 30,
    'job_timeout_seconds' => 25,
    'jobs' => [
        'expire-holds' => ['bin/expire-holds.php'],
        'expire-bookings' => ['bin/expire-bookings.php'],
        'reconcile-payments' => ['bin/reconcile-payments.php'],
    ],
];
