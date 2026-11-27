<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/**
 * Room — đọc/khóa phòng cho vòng đời suất chiếu (bước 4 `integration-plan.md`).
 * Quản trị phòng và ghế: `AdminRoomService`.
 *
 * Quy tắc:
 * - Hai truy vấn TÁCH BIỆT, không JOIN: `lockById()` khóa dòng phòng (mutex
 *   lịch, theo `docs/database-design.md` mục 6), `findById()` chỉ đọc dùng
 *   cho pre-read trước khi mở transaction. Không có lý do gộp: pre-read phải
 *   chạy NGOÀI transaction (không giữ khóa), còn khóa phải chạy TRONG
 *   transaction.
 * - `lockById()` là **locking read** thật (`FOR UPDATE`). Không nhầm với
 *   plain `SELECT`: chỉ `SELECT ... FOR UPDATE` mới giữ X-lock tới hết
 *   transaction.
 * - Danh sách cột tường minh, KHÔNG `SELECT *`.
 */
final class Room extends Model
{
    /**
     * Phòng theo id (đọc không khóa). `null` = không tồn tại.
     *
     * @return array<string,mixed>|null
     */
    public function findById(int $roomId): ?array
    {
        return $this->fetchOne(
            'SELECT id, cinema_id, code, row_count, col_count, layout_version, is_active
             FROM rooms
             WHERE id = ?
             LIMIT 1',
            [$roomId]
        );
    }

    /**
     * Phòng chọn được trong form tạo suất quản trị: phòng active thuộc rạp active,
     * đúng điều kiện `ShowtimeCreator` chấp nhận. Chỉ đọc, không khóa.
     *
     * shortcut: không phân trang, cần nâng cấp khi số phòng lên vài trăm.
     *
     * @return list<array<string,mixed>>
     */
    public function listActiveForAdmin(): array
    {
        return $this->fetchAll(
            'SELECT r.id, r.code, c.name AS cinema_name
             FROM rooms r
             JOIN cinemas c ON c.id = r.cinema_id
             WHERE r.is_active = 1 AND c.is_active = 1
             ORDER BY c.name ASC, r.code ASC, r.id ASC'
        );
    }

    /**
     * Khóa dòng phòng (mutex lịch) và đọc lại nguồn cần validate.
     *
     * `FOR UPDATE` chỉ có tác dụng bên trong transaction đang mở. Trả về
     * `null` nếu phòng không tồn tại — trường hợp này caller vẫn rollback
     * được, chỉ là không có dòng để khóa.
     *
     * @return array<string,mixed>|null
     */
    public function lockById(int $roomId): ?array
    {
        return $this->fetchOne(
            'SELECT id, cinema_id, code, row_count, col_count, layout_version, is_active
             FROM rooms
             WHERE id = ?
             LIMIT 1
             FOR UPDATE',
            [$roomId]
        );
    }
}
