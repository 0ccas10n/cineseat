<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/** Showtime — chi tiết suất cho trang vé (còn dùng tới P9). */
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
}
