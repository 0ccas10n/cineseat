<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\BoundedOptions;
use App\Services\BookingQueries;
use App\Services\BookingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Thu hồi đơn pending_payment đã tới hạn (dọn định kỳ); service đóng attempt đang mở và lên lịch đối soát
 * trước khi thả ghế. Tính đúng không phụ thuộc lệnh này. Mỗi suất một transaction; lỗi một suất không chặn
 * suất khác. Exit: 0 ổn, 1 có lỗi DB, 2 giá trị tham số sai.
 */
final class ExpireBookings extends Command
{
    use BoundedOptions;

    protected $signature = 'cinema:expire-bookings {--limit=100 : Số suất tối đa mỗi lần (1..1000)}';

    protected $description = 'Thu hồi đơn chờ thanh toán đã tới hạn';

    public function handle(): int
    {
        $limit = $this->boundedOption('limit', 1000);
        if ($limit === null) {
            $this->errorLine('[expire-bookings] Tham số không hợp lệ. Dùng --limit=1..1000.');

            return self::INVALID;
        }

        try {
            $connection = DB::connection();
            $service = new BookingService($connection);
            $showtimeIds = (new BookingQueries($connection))->showtimesWithDuePending($service->serverNow(), $limit);
        } catch (Throwable $e) {
            $this->errorLine('[expire-bookings] Không đọc được danh sách suất: ' . get_class($e));

            return self::FAILURE;
        }

        $expired = 0;
        $failed = 0;
        foreach ($showtimeIds as $showtimeId) {
            try {
                $expired += $service->expireDueBookings($showtimeId);
            } catch (Throwable $e) {
                $failed++;
                $this->errorLine("[expire-bookings] Suất {$showtimeId} lỗi: " . get_class($e));
            }
        }

        $this->line('expired_bookings=' . $expired . ' showtimes=' . count($showtimeIds) . ($failed > 0 ? " failed={$failed}" : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
