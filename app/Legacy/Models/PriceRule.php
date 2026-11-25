<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/**
 * PriceRule — truy vấn các dòng `price_rules` ứng viên để PriceRuleService chọn giá.
 *
 * Quy tắc (hợp đồng giá đã chốt):
 * - Model CHỈ lọc các **chiều cơ bản**: `cinema_id`, `seat_type_id`, `is_active = 1`.
 *   Mọi chiều còn lại (`format`, khoảng hiệu lực, `weekday_mask`, cặp giờ, `priority`)
 *   do service quyết định — vì hợp đồng yêu cầu **không âm thầm bỏ rule hỏng**:
 *   phải nhìn thấy candidate hỏng mới báo được, không được lọc mất ở tầng SQL.
 * - `format` cố ý **không** đưa vào SQL. Cột dùng collation `utf8mb4_0900_ai_ci`
 *   (không phân biệt hoa/thường) nên `WHERE format = '2d'` sẽ khớp `2D` — sai hợp
 *   đồng, vốn yêu cầu so khớp chính xác, phân biệt hoa/thường và không phụ thuộc
 *   collation MySQL. Service so `===` trong PHP: cùng kết quả trên MySQL lẫn SQLite,
 *   không cần `COLLATE`/`BINARY` và không giả định collation đổi theo server.
 * - KHÔNG đọc đồng hồ hệ thống; không có tham số mốc thời gian ở đây.
 * - Danh sách cột tường minh, KHÔNG `SELECT *`. KHÔNG trả cột ngoài phạm vi giá.
 */
final class PriceRule extends Model
{
    /**
     * Rule ứng viên cho một (cinema, seat type) — đã lọc `is_active = 1`.
     *
     * Trả về MỌI format: service mới là nơi quyết định `format` (xem note class).
     * `ORDER BY id ASC` chỉ để thứ tự đọc tất định, KHÔNG phải thứ tự ưu tiên giá
     * (thứ tự đó thuộc `priority` của service).
     *
     * @return list<array<string,mixed>>
     */
    public function findActiveCandidates(int $cinemaId, int $seatTypeId): array
    {
        return $this->fetchAll(
            'SELECT id, seat_type_id, format,
                    valid_from, valid_until,
                    weekday_mask, local_start_time, local_end_time,
                    price_vnd, priority
             FROM price_rules
             WHERE cinema_id = ?
               AND seat_type_id = ?
               AND is_active = 1
             ORDER BY id ASC',
            [$cinemaId, $seatTypeId]
        );
    }

    /**
     * Rule ứng viên cho NHIỀU loại ghế của cùng một rạp — MỘT SELECT.
     *
     * Cùng bộ chiều cơ bản như `findActiveCandidates()`: chỉ lọc
     * `cinema_id`, `seat_type_id IN (...)`, `is_active = 1`. KHÔNG lọc `format`,
     * KHÔNG lọc thời gian/weekday/giờ địa phương — service quyết định, để
     * rule hỏng vẫn nổi lên thay vì bị lọc mất ở tầng SQL.
     *
     * Cột `seat_type_id` được lấy kèm để service chia nhóm. Thứ tự
     * `ORDER BY id ASC` GIỐNG query cũ ⇒ trong từng nhóm, thứ tự candidate
     * tương thích hoàn toàn với đường `findActiveCandidates()`.
     *
     * @param list<int> $seatTypeIds Chỉ ID dương; trùng bị loại. Rỗng ⇒ KHÔNG query.
     *
     * @return list<array<string,mixed>>
     */
    public function findActiveCandidatesForSeatTypes(int $cinemaId, array $seatTypeIds): array
    {
        // Chuẩn hoá: chỉ giữ ID dương, loại trùng. Rỗng ⇒ không query.
        $ids = [];
        foreach ($seatTypeIds as $seatTypeId) {
            $seatTypeId = (int) $seatTypeId;
            if ($seatTypeId > 0) {
                $ids[$seatTypeId] = $seatTypeId;
            }
        }

        if ($ids === []) {
            return [];
        }

        $ids = array_values($ids);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        return $this->fetchAll(
            'SELECT id, seat_type_id, format,
                    valid_from, valid_until,
                    weekday_mask, local_start_time, local_end_time,
                    price_vnd, priority
             FROM price_rules
             WHERE cinema_id = ?
               AND seat_type_id IN (' . $placeholders . ')
               AND is_active = 1
             ORDER BY id ASC',
            array_merge([$cinemaId], $ids)
        );
    }
}