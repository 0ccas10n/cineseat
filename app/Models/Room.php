<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/**
 * Room — đọc phòng cho publisher (bước 4 `integration-plan.md`).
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