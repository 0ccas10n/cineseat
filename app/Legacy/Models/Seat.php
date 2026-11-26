<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use InvalidArgumentException;

/**
 * Seat — đọc layout ghế HIỆN TẠI của một phòng, chỉ để chụp snapshot lúc
 * publish suất; và sinh lưới ghế cho phòng mới tạo từ trang quản trị (Task 5.3).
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

    /**
     * Sơ đồ ghế cho trang quản trị: mọi ghế (kể cả inactive) kèm mã loại ghế, theo hàng rồi cột.
     *
     * @return list<array{id:int,code:string,row_label:string,row_index:int,col_index:int,seat_type_code:string,is_active:int}>
     */
    public function findMapByRoom(int $roomId): array
    {
        $rows = $this->fetchAll(
            'SELECT s.id, s.code, s.row_label, s.row_index, s.col_index, t.code AS seat_type_code, s.is_active
             FROM seats s
             JOIN seat_types t ON t.id = s.seat_type_id
             WHERE s.room_id = ?
             ORDER BY s.row_index ASC, s.col_index ASC, s.id ASC',
            [$roomId]
        );

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'code' => (string) $row['code'],
            'row_label' => (string) $row['row_label'],
            'row_index' => (int) $row['row_index'],
            'col_index' => (int) $row['col_index'],
            'seat_type_code' => (string) $row['seat_type_code'],
            'is_active' => (int) $row['is_active'],
        ], $rows);
    }

    /**
     * Loại ghế đang hoạt động trong danh sách mã cho trước, giữ đúng thứ tự `$codes`.
     *
     * @param list<string> $codes
     * @return list<array{code:string,name:string}>
     */
    public function listSeatTypesByCodes(array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $rows = $this->fetchAll(
            'SELECT code, name FROM seat_types
             WHERE is_active = 1 AND code IN (' . implode(', ', array_fill(0, count($codes), '?')) . ')',
            $codes
        );

        $byCode = [];
        foreach ($rows as $row) {
            $byCode[(string) $row['code']] = ['code' => (string) $row['code'], 'name' => (string) $row['name']];
        }
        $ordered = [];
        foreach ($codes as $code) {
            if (isset($byCode[$code])) {
                $ordered[] = $byCode[$code];
            }
        }
        return $ordered;
    }

    /**
     * Khóa `FOR UPDATE` các ghế được chọn CỦA ĐÚNG phòng (id tăng dần); id thuộc phòng khác hoặc
     * không tồn tại đơn giản không có trong kết quả. Caller sở hữu transaction và đã khóa phòng.
     *
     * @param list<int> $seatIds
     * @return list<array{id:int,seat_type_id:int,is_active:int}>
     */
    public function lockByRoomAndIds(int $roomId, array $seatIds): array
    {
        if ($seatIds === []) {
            return [];
        }
        $rows = $this->fetchAll(
            'SELECT id, seat_type_id, is_active
             FROM seats
             WHERE room_id = ? AND id IN (' . $this->placeholders($seatIds) . ')
             ORDER BY id ASC
             FOR UPDATE',
            [$roomId, ...$seatIds]
        );

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'seat_type_id' => (int) $row['seat_type_id'],
            'is_active' => (int) $row['is_active'],
        ], $rows);
    }

    /**
     * Đổi loại các ghế đã khóa; ràng `room_id` để id lạ không ghi được sang phòng khác.
     *
     * @param list<int> $seatIds
     * @return int Số dòng đã đổi.
     */
    public function updateSeatType(int $roomId, array $seatIds, int $seatTypeId): int
    {
        if ($seatIds === []) {
            return 0;
        }
        return $this->execute(
            'UPDATE seats SET seat_type_id = ?, updated_at = UTC_TIMESTAMP(6)
             WHERE room_id = ? AND id IN (' . $this->placeholders($seatIds) . ')',
            [$seatTypeId, $roomId, ...$seatIds]
        );
    }

    /**
     * Khóa/mở các ghế đã khóa; ràng `room_id` như `updateSeatType`.
     *
     * @param list<int> $seatIds
     * @return int Số dòng đã đổi.
     */
    public function updateActive(int $roomId, array $seatIds, bool $active): int
    {
        if ($seatIds === []) {
            return 0;
        }
        return $this->execute(
            'UPDATE seats SET is_active = ?, updated_at = UTC_TIMESTAMP(6)
             WHERE room_id = ? AND id IN (' . $this->placeholders($seatIds) . ')',
            [$active ? 1 : 0, $roomId, ...$seatIds]
        );
    }

    /** @param list<int> $ids */
    private function placeholders(array $ids): string
    {
        return implode(', ', array_fill(0, count($ids), '?'));
    }

    public function countByRoom(int $roomId): int
    {
        $row = $this->fetchOne('SELECT COUNT(*) AS total FROM seats WHERE room_id = ?', [$roomId]);

        return $row === null ? 0 : (int) $row['total'];
    }
}