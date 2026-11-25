<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Legacy\Models\SeatHold;
use App\Legacy\Models\ShowtimeSeat;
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
    private readonly SeatHold $holds;
    private readonly ShowtimeSeat $seats;

    public function __construct(private readonly Database $database)
    {
        $this->holds = new SeatHold($database);
        $this->seats = new ShowtimeSeat($database);
    }

    /** Trả số hold đã chuyển sang `expired`. `$now` là DB now đọc sau khi khóa suất. */
    public function expireDue(int $showtimeId, string $now): int
    {
        if (!$this->database->pdo()->inTransaction()) {
            throw new LogicException('HoldExpiry::expireDue phải chạy trong transaction đã khóa suất.');
        }

        $expired = 0;
        foreach ($this->holds->lockDueActive($showtimeId, $now) as $hold) {
            $holdId = (int) $hold['id'];
            $seatIds = $this->seats->lockByHold($showtimeId, $holdId);
            if ($seatIds !== [] && $this->seats->releaseHeld($showtimeId, $seatIds, $holdId, $now) !== count($seatIds)) {
                throw HoldException::of(
                    HoldException::INCONSISTENT_STATE,
                    "Không thả đủ ghế của hold {$holdId} khi hết hạn.",
                    ['hold_id' => $holdId, 'seat_ids' => $seatIds]
                );
            }
            if ($this->holds->markStatus($holdId, 'active', 'expired', $now) !== 1) {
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
