<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Showtime — truy vấn suất chiếu.
 *
 * Quy tắc cho `findBookableById()` (Task 4.3 phần consumer):
 * - Điều kiện khớp `PublicCatalogService::bookableShowtimesOfMovie()` (Task 4.2) để suất hiện
 *   ở lịch chiếu thì mở được sơ đồ: `status = 'open'`,
     `sales_open_at <= $asOf < sales_close_at`, `starts_at > $asOf`.
 * - Mốc sales NULL KHÔNG đủ điều kiện — không xác định được mốc mở/đóng bán
     thì không phục vụ sơ đồ.
 * - Suất phải thuộc phim `published`: phim `draft`/`archived` coi như không
     tồn tại với người dùng (trả `null` ⇒ controller trả 404).
 * - `$asOf` do caller truyền vào, KHÔNG tự đọc đồng hồ; chuẩn hoá sang UTC khi
     bind (schema lưu UTC), KHÔNG đổi timezone toàn cục.
 * - Chỉ trả cột công khai để hiển thị. KHÔNG trả `hold_id`/`booking_id`.
 * - Danh sách cột tường minh, KHÔNG `SELECT *`.
 */
final class Showtime extends Model
{
    /** Format bind cho cột DATETIME(6). */
    private const SQL_DATETIME = 'Y-m-d H:i:s.u';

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

    /**
     * Suất chiếu đang bán được theo id, hoặc null nếu không hợp lệ.
     *
     * JOIN `movies` để kiểm phim còn published, `rooms`/`cinemas` chỉ để lấy
     * tên hiển thị. KHÔNG đụng `showtime_seats`/`price_rules` (Model ghế lo
     * riêng).
     *
     * @return array<string,mixed>|null
     */
    public function findBookableById(int $showtimeId, DateTimeImmutable $asOf): ?array
    {
        $asOfUtc = $asOf->setTimezone(new DateTimeZone('UTC'))->format(self::SQL_DATETIME);

        return $this->fetchOne(
            'SELECT s.id, s.movie_title_snapshot, s.starts_at,
                    s.format, s.language, s.duration_minutes_snapshot,
                    r.code AS room_code, r.name AS room_name,
                    c.name AS cinema_name
             FROM showtimes s
             JOIN movies m ON m.id = s.movie_id
             JOIN rooms r ON r.id = s.room_id
             JOIN cinemas c ON c.id = r.cinema_id
             WHERE s.id = ?
               AND m.status = ?
               AND s.status = ?
               AND s.sales_open_at IS NOT NULL
               AND s.sales_open_at <= ?
               AND s.sales_close_at IS NOT NULL
               AND s.sales_close_at > ?
               AND s.starts_at > ?',
            [$showtimeId, 'published', 'open', $asOfUtc, $asOfUtc, $asOfUtc]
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
