<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;
use InvalidArgumentException;

/**
 * Seat — đọc layout ghế HIỆN TẠI của một phòng, chỉ để chụp snapshot lúc
 * publish suất; và sinh lưới ghế cho phòng mới tạo từ trang quản trị (Task 5.3).
 *
 * Vì sao đọc layout hiện tại ở đây được: đây CHÍNH LÀ thời điểm inventory
 * được tạo, nên `seats` là sự thật tại lúc đó (`seed_runner.php` chụp
 * `row_index` y hệt vậy). Consumer đọc sơ đồ KHÔNG được quay lại bảng này —
 * xem `ShowtimeSeat::findByShowtime()`.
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

    /**
     * Id loại ghế đang hoạt động theo mã, khóa chia sẻ trong transaction của caller. `null` = không có.
     */
    public function lockActiveSeatTypeId(string $code): ?int
    {
        $row = $this->fetchOne(
            'SELECT id FROM seat_types WHERE code = ? AND is_active = 1 LIMIT 1 FOR SHARE',
            [$code]
        );

        return $row === null ? null : (int) $row['id'];
    }

    /**
     * Sinh lưới `$rowCount × $colCount` ghế active cùng một loại bằng MỘT câu INSERT nhiều dòng.
     * Hàng 1..N có nhãn A..; mã ghế `<nhãn><cột>` (ví dụ `A1`, `Z30`), duy nhất trong phòng.
     * Caller sở hữu transaction; ≤ 26 hàng để nhãn là một chữ cái.
     *
     * @return int Số dòng đã chèn.
     */
    public function insertGrid(int $roomId, int $seatTypeId, int $rowCount, int $colCount): int
    {
        if ($rowCount < 1 || $rowCount > 26 || $colCount < 1) {
            throw new InvalidArgumentException('Seat grid is outside the supported range.');
        }

        $values = [];
        $params = [];
        for ($row = 1; $row <= $rowCount; $row++) {
            $label = chr(ord('A') + $row - 1);
            for ($col = 1; $col <= $colCount; $col++) {
                $values[] = '(?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))';
                array_push($params, $roomId, $seatTypeId, $label . $col, $label, $row, $col);
            }
        }

        return $this->execute(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active, created_at, updated_at)
             VALUES ' . implode(', ', $values),
            $params
        );
    }

    public function countByRoom(int $roomId): int
    {
        $row = $this->fetchOne('SELECT COUNT(*) AS total FROM seats WHERE room_id = ?', [$roomId]);

        return $row === null ? 0 : (int) $row['total'];
    }
}