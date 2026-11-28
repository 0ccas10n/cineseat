<?php

declare(strict_types=1);

/**
 * Cấu hình job định kỳ đăng ký ở routes/console.php.
 *
 * - command_timeout_seconds: hạn mỗi job (1..110, env CINEMA_SCHEDULER_COMMAND_TIMEOUT), quá hạn ⇒ SIGKILL.
 * - overlap_expires_minutes: tuổi mutex chống chạy chồng; luôn dài hơn hạn của job.
 * - heartbeat: file `scheduler` chạm mỗi lượt cho healthcheck (env CINEMA_SCHEDULER_HEARTBEAT, rỗng ⇒ không ghi).
 *
 * Ba khóa interval_seconds, job_timeout_seconds, jobs chỉ còn bin/scheduler.php dùng.
 */

return [
    'command_timeout_seconds' => (static function (): int {
        $value = (string) getenv('CINEMA_SCHEDULER_COMMAND_TIMEOUT');
        if ($value === '') {
            return 60;
        }
        if (preg_match('/\A[1-9][0-9]{0,2}\z/', $value) !== 1 || (int) $value > 110) {
            throw new InvalidArgumentException('CINEMA_SCHEDULER_COMMAND_TIMEOUT phải là số nguyên 1..110.');
        }

        return (int) $value;
    })(),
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
