<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\BoundedOptions;
use App\Services\HoldService;
use App\Services\SeatAllocationQueries;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Thu hồi hold giữ ghế đã tới hạn (dọn định kỳ). Tính đúng không phụ thuộc lệnh này: mọi thao tác giữ ghế
 * tự thu hồi hold tới hạn dưới khóa suất. Mỗi suất một transaction; lỗi một suất không chặn suất khác.
 * Exit: 0 ổn, 1 có lỗi DB, 2 giá trị tham số sai.
 */
final class ExpireHolds extends Command
{
    use BoundedOptions;

    protected $signature = 'cinema:expire-holds {--limit=100 : Số suất tối đa mỗi lần (1..1000)}';

    protected $description = 'Thu hồi hold giữ ghế đã tới hạn';

    public function handle(): int
    {
        $limit = $this->boundedOption('limit', 1000);
        if ($limit === null) {
            $this->errorLine('[expire-holds] Tham số không hợp lệ. Dùng --limit=1..1000.');

            return self::INVALID;
        }

        try {
            $connection = DB::connection();
            $service = new HoldService($connection);
            $showtimeIds = (new SeatAllocationQueries($connection))->showtimesWithDueHolds($service->serverNow(), $limit);
        } catch (Throwable $e) {
            $this->errorLine('[expire-holds] Không đọc được danh sách suất: ' . get_class($e));

            return self::FAILURE;
        }

        $expired = 0;
        $failed = 0;
        foreach ($showtimeIds as $showtimeId) {
            try {
                $expired += $service->expireDueHolds($showtimeId);
            } catch (Throwable $e) {
                $failed++;
                $this->errorLine("[expire-holds] Suất {$showtimeId} lỗi: " . get_class($e));
            }
        }

        $this->line('expired_holds=' . $expired . ' showtimes=' . count($showtimeIds) . ($failed > 0 ? " failed={$failed}" : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
