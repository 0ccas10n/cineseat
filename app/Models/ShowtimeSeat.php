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
}