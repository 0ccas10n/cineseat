<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/**
 * ShowtimeSeat — đọc inventory của MỘT suất chiếu (bảng `showtime_seats`).
 *
 * Quy tắc:
 * - CHỈ đọc snapshot trên dòng inventory (`*_snapshot`, `price_vnd`, `status`).
 *   KHÔNG JOIN bảng `seats` hiện tại để lấy `row_index`: layout/giá có thể đã
 *   đổi sau lúc publish, mà sơ đồ bán phải theo đúng snapshot đó.
 *   Cùng lý do: `row_index_snapshot` đã chụp sẵn lúc tạo inventory, nên
 *   consumer không cần — và không được — tra lại layout hiện tại.
 * - KHÔNG trả `hold_id` / `booking_id` (ownership) cho phía client; các method
 *   khóa/ghi cho HoldService ở cuối file chỉ dùng nội bộ service.
 * - `ORDER BY` ở đây chỉ đảm bảo **tất định** (tie-break bằng `seat_id`), KHÔNG
 *   phải thứ tự hiển thị. So sánh chuỗi của SQL xếp `10` trước `11` trước `2`,
 *   nên consumer (`ShowtimeController`) sắp lại bằng thứ tự tự nhiên.
 * - Danh sách cột tường minh, KHÔNG `SELECT *`.
 */
final class ShowtimeSeat extends Model
{
    /**
     * Toàn bộ ghế của suất, tất định theo (hàng, cột, `seat_id`).
     *
     * @return list<array<string,mixed>>
     */
    public function findByShowtime(int $showtimeId): array
    {
        return $this->fetchAll(
            'SELECT seat_id, seat_code_snapshot, row_label_snapshot,
                    col_index_snapshot, seat_type_snapshot, price_vnd, status,
                    row_index_snapshot, expires_at
             FROM showtime_seats
             WHERE showtime_id = ?
             ORDER BY row_label_snapshot ASC, col_index_snapshot ASC, seat_id ASC',
            [$showtimeId]
        );
    }

    /**
     * Ghi snapshot inventory cho cả phòng — MỘT INSERT nhiều VALUES.
     *
     * Một câu thay vì N câu: inventory đúng bằng số ghế trong phòng và có thể
     * vài trăm ghế; N câu còn làm test "rollback sau insert thành công" khó diễn
     * giải vì lỗi có thể rơi vào câu đầu tiên. Ưu tiên sự chắc chắn hơn số lượng
     * câu.
     *
     * Thứ tự `seat_id` tăng dần là thứ tự chuẩn của repo cho dòng ghế
     * (`docs/database-design.md` mục 6) và cũng là thứ tự `Room`/`Seat`
     * trả về ⇒ thứ tự insert là tất định, test fault trigger biết chính xác
     * dòng nào là dòng thứ N.
     *
     * Giá trị `status`/`price_vnd`/`hold_id`/`booking_id`/`expires_at` do
     * caller đưa vào: `available` và `blocked` đều bắt buộc ba cột null theo
     * CHECK `ck_showtime_seats_{available,blocked}_nulls`.
     *
     * @param list<array{showtime_id:int,seat_id:int,room_id:int,seat_type_id:int,
     *                   seat_code:string,row_label:string,col_index:int,row_index:int,
     *                   seat_type:string,price_vnd:int,status:string}> $rows
     */
    public function insertSnapshot(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $columns = [
            'showtime_id', 'seat_id', 'room_id', 'seat_type_id',
            'seat_code_snapshot', 'row_label_snapshot', 'col_index_snapshot',
            'row_index_snapshot', 'seat_type_snapshot', 'price_vnd', 'status',
        ];

        // available/blocked: CHECK bắt buộc `hold_id`/`booking_id`/`expires_at`
        // NULL. Ghi thẳng bằng literal TRONG mỗi tuple ⇒ KHÔNG bind cho chúng,
        // tránh lệch số placeholder với số tham số.
        $tuple = '(' . implode(', ', array_fill(0, count($columns), '?'))
            . ', 1, NULL, NULL, NULL, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))';

        $params = [];

        foreach ($rows as $row) {
            // Đọc theo TÊN cột, không theo thứ tự key của caller ⇒ sai thứ tự
            // key trong mảng không tạo ra inventory lệch cột âm thầm.
            foreach ($columns as $column) {
                if (!array_key_exists($column, $row)) {
                    throw new \InvalidArgumentException(
                        "insertSnapshot thiếu cột '{$column}'."
                    );
                }
                $params[] = $row[$column];
            }
        }

        $sql = 'INSERT INTO showtime_seats
                    (' . implode(', ', $columns) . ', version, hold_id, booking_id, expires_at,
                     created_at, updated_at)
                VALUES ' . implode(', ', array_fill(0, count($rows), $tuple));

        return $this->execute($sql, $params);
    }

    /*
     * Các method dưới đây phục vụ HoldService: chỉ gọi trong transaction đã khóa
     * hàng `showtimes`, khóa ghế theo `seat_id` tăng dần (thứ tự khóa chuẩn).
     * UPDATE luôn kèm điều kiện trạng thái cũ để không ghi đè allocation của người khác.
     */

    /**
     * Khóa các ghế yêu cầu của suất. Ghế không thuộc suất không có trong kết quả.
     *
     * @param list<int> $seatIds đã sắp tăng dần, không trùng
     * @return list<array{seat_id:int,status:string,hold_id:?int}>
     */
    public function lockSeats(int $showtimeId, array $seatIds): array
    {
        $rows = $this->fetchAll(
            'SELECT seat_id, status, hold_id
             FROM showtime_seats
             WHERE showtime_id = ? AND seat_id IN (' . $this->placeholders($seatIds) . ')
             ORDER BY seat_id ASC
             FOR UPDATE',
            [$showtimeId, ...$seatIds]
        );

        return array_map(static fn (array $row): array => [
            'seat_id' => (int) $row['seat_id'],
            'status' => (string) $row['status'],
            'hold_id' => $row['hold_id'] === null ? null : (int) $row['hold_id'],
        ], $rows);
    }

    /**
     * Khóa và trả `seat_id` các ghế đang `held` bởi hold, tăng dần.
     *
     * @return list<int>
     */
    public function lockByHold(int $showtimeId, int $holdId): array
    {
        $rows = $this->fetchAll(
            "SELECT seat_id
             FROM showtime_seats
             WHERE showtime_id = ? AND hold_id = ? AND status = 'held'
             ORDER BY seat_id ASC
             FOR UPDATE",
            [$showtimeId, $holdId]
        );

        return array_map(static fn (array $row): int => (int) $row['seat_id'], $rows);
    }

    /**
     * Ghế đang `held` bởi hold, đọc không khóa (hiển thị hold hiện tại).
     *
     * @return list<int>
     */
    public function seatIdsOfHold(int $showtimeId, int $holdId): array
    {
        $rows = $this->fetchAll(
            "SELECT seat_id FROM showtime_seats
             WHERE showtime_id = ? AND hold_id = ? AND status = 'held'
             ORDER BY seat_id ASC",
            [$showtimeId, $holdId]
        );

        return array_map(static fn (array $row): int => (int) $row['seat_id'], $rows);
    }

    /**
     * `available` → `held` cho hold; trả số ghế đã đổi (caller so với số ghế yêu cầu).
     *
     * @param list<int> $seatIds
     */
    public function assignHeld(int $showtimeId, array $seatIds, int $holdId, string $expiresAt, string $now): int
    {
        return $this->execute(
            "UPDATE showtime_seats
             SET status = 'held', hold_id = ?, expires_at = ?, version = version + 1, updated_at = ?
             WHERE showtime_id = ? AND seat_id IN (" . $this->placeholders($seatIds) . ")
               AND status = 'available'",
            [$holdId, $expiresAt, $now, $showtimeId, ...$seatIds]
        );
    }

    /**
     * `held` của đúng hold → `available`; trả số ghế đã đổi.
     *
     * @param list<int> $seatIds
     */
    public function releaseHeld(int $showtimeId, array $seatIds, int $holdId, string $now): int
    {
        return $this->execute(
            "UPDATE showtime_seats
             SET status = 'available', hold_id = NULL, expires_at = NULL, version = version + 1, updated_at = ?
             WHERE showtime_id = ? AND seat_id IN (" . $this->placeholders($seatIds) . ")
               AND status = 'held' AND hold_id = ?",
            [$now, $showtimeId, ...$seatIds, $holdId]
        );
    }

    /** @return list<array{seat_id:int,seat_code:string,seat_type:string,price_vnd:int}> */
    public function lockHeldDetailsByHold(int $showtimeId, int $holdId): array
    {
        $rows = $this->fetchAll(
            "SELECT seat_id, seat_code_snapshot, seat_type_snapshot, price_vnd
             FROM showtime_seats
             WHERE showtime_id = ? AND hold_id = ? AND status = 'held'
             ORDER BY seat_id ASC FOR UPDATE",
            [$showtimeId, $holdId]
        );
        return array_map(static fn (array $row): array => [
            'seat_id' => (int) $row['seat_id'],
            'seat_code' => (string) $row['seat_code_snapshot'],
            'seat_type' => (string) $row['seat_type_snapshot'],
            'price_vnd' => (int) $row['price_vnd'],
        ], $rows);
    }

    /** @param list<int> $seatIds */
    public function markPendingPayment(
        int $showtimeId,
        array $seatIds,
        int $holdId,
        int $bookingId,
        string $expiresAt,
        string $now
    ): int {
        return $this->execute(
            "UPDATE showtime_seats
             SET status = 'pending_payment', booking_id = ?, expires_at = ?, version = version + 1, updated_at = ?
             WHERE showtime_id = ? AND seat_id IN (" . $this->placeholders($seatIds) . ")
               AND status = 'held' AND hold_id = ?",
            [$bookingId, $expiresAt, $now, $showtimeId, ...$seatIds, $holdId]
        );
    }

    /** @return list<int> */
    public function lockByBooking(int $showtimeId, int $bookingId): array
    {
        $rows = $this->fetchAll(
            "SELECT seat_id FROM showtime_seats
             WHERE showtime_id = ? AND booking_id = ? AND status = 'pending_payment'
             ORDER BY seat_id ASC FOR UPDATE",
            [$showtimeId, $bookingId]
        );
        return array_map(static fn (array $row): int => (int) $row['seat_id'], $rows);
    }

    /**
     * `pending_payment` của đúng booking → `sold` (applyVerified, confirm). `hold_id` giữ
     * nguyên (đã bất biến từ lúc `markPendingPayment`, không đụng — CHECK `ck_showtime_seats_sold_nulls`
     * chỉ bắt `booking_id NOT NULL`/`expires_at NULL`, không bắt `hold_id`).
     *
     * @param list<int> $seatIds
     */
    public function markSold(int $showtimeId, array $seatIds, int $bookingId, string $now): int
    {
        return $this->execute(
            "UPDATE showtime_seats
             SET status = 'sold', expires_at = NULL, version = version + 1, updated_at = ?
             WHERE showtime_id = ? AND seat_id IN (" . $this->placeholders($seatIds) . ")
               AND status = 'pending_payment' AND booking_id = ?",
            [$now, $showtimeId, ...$seatIds, $bookingId]
        );
    }

    /** @param list<int> $seatIds */
    public function releasePending(int $showtimeId, array $seatIds, int $bookingId, string $now): int
    {
        return $this->execute(
            "UPDATE showtime_seats
             SET status = 'available', hold_id = NULL, booking_id = NULL, expires_at = NULL,
                 version = version + 1, updated_at = ?
             WHERE showtime_id = ? AND seat_id IN (" . $this->placeholders($seatIds) . ")
               AND status = 'pending_payment' AND booking_id = ?",
            [$now, $showtimeId, ...$seatIds, $bookingId]
        );
    }

    /** @param list<int> $values */
    private function placeholders(array $values): string
    {
        if ($values === []) {
            throw new \InvalidArgumentException('Danh sách seat_id rỗng.');
        }
        return implode(', ', array_fill(0, count($values), '?'));
    }
}