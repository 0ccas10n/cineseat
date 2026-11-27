<?php

declare(strict_types=1);

/**
 * bin/expire-holds.php — thu hồi hold giữ ghế đã tới hạn (dọn định kỳ).
 *
 * Lệnh:
 *   php bin/expire-holds.php [--limit=N]   (N = 1..1000 suất mỗi lần, mặc định 100)
 *
 * Tính đúng KHÔNG phụ thuộc lệnh này: mọi thao tác giữ ghế tự thu hồi hold tới hạn
 * dưới khóa suất (HoldService). CLI chỉ trả ghế về sớm cho suất không có request nào.
 * DB là nguồn sự thật nên chạy lại bất kỳ lúc nào (kể cả sau restart) đều an toàn.
 * Chạy định kỳ: job `expire-holds` đăng ký trong config/cinema/scheduler.php, chạy bởi bin/scheduler.php (F1d).
 *
 * Mỗi suất một transaction riêng; lỗi ở một suất không chặn suất khác.
 * In `expired_holds=<n> showtimes=<m>`. Exit: 0 ổn, 1 có lỗi DB, 2 sai tham số.
 * Không in thông tin kết nối/mật khẩu.
 */

use App\Database\PdoConnection;
use App\Services\HoldService;
use App\Services\SeatAllocationQueries;

require __DIR__ . '/../vendor/autoload.php';

$limit = 100;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/\A--limit=([1-9][0-9]{0,3})\z/', $arg, $m) === 1 && (int) $m[1] <= 1000) {
        $limit = (int) $m[1];
        continue;
    }
    fwrite(STDERR, "[expire-holds] Tham số không hợp lệ: {$arg}. Dùng --limit=1..1000.\n");
    exit(2);
}

try {
    $connection = PdoConnection::reconnecting(require __DIR__ . '/../config/cinema/database.php');
    $service = new HoldService($connection);
    $showtimeIds = (new SeatAllocationQueries($connection))->showtimesWithDueHolds($service->serverNow(), $limit);
} catch (Throwable $e) {
    fwrite(STDERR, '[expire-holds] Không đọc được danh sách suất: ' . get_class($e) . "\n");
    exit(1);
}

$expired = 0;
$failed = 0;
foreach ($showtimeIds as $showtimeId) {
    try {
        $expired += $service->expireDueHolds($showtimeId);
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "[expire-holds] Suất {$showtimeId} lỗi: " . get_class($e) . "\n");
    }
}

echo 'expired_holds=' . $expired . ' showtimes=' . count($showtimeIds) . ($failed > 0 ? " failed={$failed}" : '') . "\n";
exit($failed > 0 ? 1 : 0);
