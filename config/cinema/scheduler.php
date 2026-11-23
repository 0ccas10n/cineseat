<?php

declare(strict_types=1);

/**
 * Cấu hình bin/scheduler.php (F1d D6) — nơi duy nhất đăng ký job định kỳ.
 *
 * - interval_seconds: chu kỳ tick (1..3600).
 * - job_timeout_seconds: hạn mỗi job (1..interval_seconds); quá hạn ⇒ SIGKILL.
 * - jobs: tên (^[a-z0-9-]{1,40}$) ⇒ [đường dẫn script tương đối repo, ...tham số].
 *   M2d đăng ký thêm job ở đây (reconcile-payments).
 */

return [
    'interval_seconds' => 30,
    'job_timeout_seconds' => 25,
    'jobs' => [
        'expire-holds' => ['bin/expire-holds.php'],
        'expire-bookings' => ['bin/expire-bookings.php'],
        'reconcile-payments' => ['bin/reconcile-payments.php'],
    ],
];
