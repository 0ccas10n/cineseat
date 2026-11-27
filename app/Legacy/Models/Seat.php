<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/**
 * Seat — đọc layout ghế HIỆN TẠI của một phòng, chỉ để chụp snapshot lúc
 * publish suất. Sinh lưới và sửa sơ đồ ghế quản trị: `AdminRoomService`.
 *
 * Vì sao đọc layout hiện tại ở đây được: đây CHÍNH LÀ thời điểm inventory
 * được tạo, nên `seats` là sự thật tại lúc đó (`seed_runner.php` chụp
 * `row_index` y hệt vậy). Consumer đọc sơ đồ KHÔNG được quay lại bảng này —
 * xem `PublicCatalogService::showtimeSeats()`.
 *
 * Quy tắc:
 * - `findByRoom()` trả **toàn bộ** ghế của phòng, gồm cả `is_active = 0`.
 *   Ghế inactive phải vào inventory với `blocked`/`price_vnd = 0` (MVP đã
 *   chốt: đưa vào `blocked` để hiển thị rõ), nên không thể lọc ở SQL.
 * - `col_index_snapshot`/`row_index` đọc kiểu chuẩn hoá: PDO MySQL có thể trả
 *   int hoặc chuỗi số tuỳ prepared mode ⇒ ép về int TẠI ĐÂY, một chỗ, để
 *   mọi quyết định sau đó không phụ thuộc driver.
 * - Danh sách cột tường minh, KHÔNG `SELECT *`.
 */
final class Seat extends Model
{
    /**
     * Toàn bộ ghế của phòng (kể cả inactive), tất định theo `seat_id`.
     *
     * @return list<array<string,mixed>>
     */
    public function findByRoom(int $roomId): array
    {
        $rows = $this->fetchAll(
            'SELECT id, room_id, seat_type_id, code, row_label, row_index, col_index, is_active
             FROM seats
             WHERE room_id = ?
             ORDER BY id ASC',
            [$roomId]
        );

        return array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['room_id'] = (int) $row['room_id'];
            $row['seat_type_id'] = (int) $row['seat_type_id'];
            $row['row_index'] = (int) $row['row_index'];
            $row['col_index'] = (int) $row['col_index'];
            $row['is_active'] = (int) $row['is_active'];
            $row['code'] = (string) $row['code'];
            $row['row_label'] = (string) $row['row_label'];

            return $row;
        }, $rows);
    }
}
