<?php

declare(strict_types=1);

/**
 * Cấu hình job định kỳ đăng ký ở routes/console.php.
 *
 * - command_timeout_seconds: giá trị thô của CINEMA_SCHEDULER_COMMAND_TIMEOUT (hạn mỗi job, quá hạn ⇒
 *   SIGKILL); ScheduleSettings kiểm lúc đăng ký lịch.
 * - overlap_expires_minutes: tuổi mutex chống chạy chồng; trần hạn job ở ScheduleSettings ngắn hơn tuổi này.
 * - heartbeat: file `scheduler` chạm mỗi lượt cho healthcheck (env CINEMA_SCHEDULER_HEARTBEAT, rỗng ⇒ không ghi).
 */

return [
    'command_timeout_seconds' => (string) getenv('CINEMA_SCHEDULER_COMMAND_TIMEOUT'),
    'overlap_expires_minutes' => 2,
    'heartbeat' => (string) getenv('CINEMA_SCHEDULER_HEARTBEAT'),
];
