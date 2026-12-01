<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use LogicException;

/**
 * Thu hồi hold đã tới hạn của MỘT suất: hold `active` → `expired`, ghế `held`
 * đúng hold đó → `available`.
 *
 * Chỉ chạy bên trong transaction đã khóa hàng `showtimes` (HoldService, CLI dọn).
 * Nhờ mutex suất, tính đúng không phụ thuộc cron: request kế tiếp trên suất tự thu
 * hồi trước khi cấp ghế (`docs/database-design.md` mục B.3, F). UPDATE có điều kiện
 * `hold_id` nên không bao giờ thả ghế đã thuộc hold khác.
 */
final class HoldExpiry
{
    private readonly SeatAllocationQueries $queries;

    public function __construct(private readonly Connection $connection)
    {
        $this->queries = new SeatAllocationQueries($connection);
    }

    /** Trả số hold đã chuyển sang `expired`. `$now` là DB now đọc sau khi khóa suất. */
    public function expireDue(int $showtimeId, string $now): int
    {
        if (!$this->connection->getPdo()->inTransaction()) {
            throw new LogicException('HoldExpiry::expireDue phải chạy trong transaction đã khóa suất.');
        }

        $expired = 0;
        foreach ($this->queries->lockDueHoldIds($showtimeId, $now) as $holdId) {
            $seatIds = $this->queries->lockSeatIdsOfHold($showtimeId, $holdId);
            if ($seatIds !== [] && $this->queries->releaseHeld($showtimeId, $seatIds, $holdId, $now) !== count($seatIds)) {
                throw HoldException::of(
                    HoldException::INCONSISTENT_STATE,
                    "Không thả đủ ghế của hold {$holdId} khi hết hạn.",
                    ['hold_id' => $holdId, 'seat_ids' => $seatIds]
                );
            }
            if ($this->queries->markHold($holdId, 'active', 'expired', $now) !== 1) {
                throw HoldException::of(
                    HoldException::INCONSISTENT_STATE,
                    "Hold {$holdId} không chuyển được từ active sang expired.",
                    ['hold_id' => $holdId]
                );
            }
            $expired++;
        }

        return $expired;
    }
}
