<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Showtime — tra 1 suất chiếu theo id, áp đúng điều kiện "người dùng được
 * phép xem sơ đồ ghế" (Task 4.3 phần consumer).
 *
 * Quy tắc:
 * - Điều kiện khớp `Movie::findBookableShowtimes()` (Task 4.2) để suất hiện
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
}