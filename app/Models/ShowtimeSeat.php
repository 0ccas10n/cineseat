<?php

declare(strict_types=1);

namespace App\Models;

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
 * - KHÔNG trả `hold_id` / `booking_id` (ownership) cho phía client.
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
                    row_index_snapshot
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
}