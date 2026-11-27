<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/** Showtime — truy vấn suất chiếu còn dùng: chi tiết quản trị và khóa dòng suất. */
final class Showtime extends Model
{
    /**
     * Chi tiết một suất cho quản trị, không áp dụng điều kiện bán/public.
     *
     * @return array<string,mixed>|null
     */
    public function findAdminById(int $showtimeId): ?array
    {
        return $this->fetchOne(
            'SELECT s.id, s.movie_id, s.movie_title_snapshot, s.room_id,
                    c.name AS cinema_name, r.code AS room_code,
                    s.starts_at, s.ends_at, s.occupied_until,
                    s.sales_open_at, s.sales_close_at,
                    s.format, s.language, s.status, s.updated_at,
                    s.duration_minutes_snapshot, s.cleanup_minutes,
                    s.layout_version, s.created_at
             FROM showtimes s
             JOIN rooms r ON r.id = s.room_id
             JOIN cinemas c ON c.id = r.cinema_id
             WHERE s.id = ?
             LIMIT 1',
            [$showtimeId]
        );
    }

    // ==============================================================
    // Khóa suất (hold, booking, thanh toán)
    // ==============================================================

    /**
     * Khóa dòng suất và đọc lại nguồn cần validate + dùng cho overlap.
     *
     * `FOR UPDATE` là **locking read** thật, giữ X-lock tới hết transaction —
     * đây là điều làm `publish()` idempotent khi hai request cùng suất chạy
     * song song. Truy vấn RIÊNG, không JOIN `rooms`/`movies`/`cinemas`: khóa
     * phòng đã làm riêng và khóa thêm ngoài ý muốn sẽ mở đường deadlock.
     *
     * Cột `updated_at` đọc kèm để caller có thể phát hiện writer lạ đã đụng
     * dòng (dùng cho thông điệp khi phòng bị đổi).
     *
     * @return array<string,mixed>|null
     */
    public function lockById(int $showtimeId): ?array
    {
        return $this->fetchOne(
            'SELECT id, room_id, movie_id, status,
                    starts_at, ends_at, occupied_until,
                    sales_open_at, sales_close_at,
                    movie_title_snapshot, duration_minutes_snapshot,
                    cleanup_minutes, layout_version, format, language,
                    updated_at
             FROM showtimes
             WHERE id = ?
             LIMIT 1
             FOR UPDATE',
            [$showtimeId]
        );
    }
}
