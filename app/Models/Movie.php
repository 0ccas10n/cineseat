<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Movie — truy xuất danh sách phim (bảng `movies`).
 *
 * Quy tắc (batch 1 của TASKS.md 3.4.4, phục vụ Task 4.1):
 * - `findNowShowing()` là hợp đồng lọc "phim đang chiếu": phim `published`
 *   và có ít nhất một suất `open` đang trong cửa sổ bán, chưa bắt đầu.
 * - Suất có `sales_open_at` hoặc `sales_close_at` NULL không đủ điều kiện —
 *   không xác định được mốc mở/đóng bán thì không coi là đang bán.
 * - KHÔNG lọc theo `release_date`: dictionary không có cột kết thúc phát
 *   hành, nên "đang chiếu" ở batch này do lịch chiếu quyết định.
 * - KHÔNG kiểm tra tồn ghế / giá — method KHÔNG tuyên bố phim còn ghế.
 * - Mốc thời gian đánh giá do caller truyền vào (`$asOf`), KHÔNG tự đọc
 *   đồng hồ bên trong method. `$asOf` được chuẩn hoá sang UTC khi bind
 *   (schema lưu UTC); KHÔNG đổi timezone toàn cục.
 * - Danh sách cột tường minh, KHÔNG `SELECT *`.
 * - KHÔNG có HTML, KHÔNG in ra output, KHÔNG chứa logic hiển thị giờ.
 */
final class Movie extends Model
{
    /** Format bind cho cột DATETIME(6). */
    private const SQL_DATETIME = 'Y-m-d H:i:s.u';

    /**
     * Danh sách phim đang chiếu tại mốc `$asOf`.
     *
     * Điều kiện: `movies.status = 'published'` và tồn tại suất chiếu thỏa
     * `showtimes.status = 'open'`, `sales_open_at <= $asOf`,
     * `sales_close_at > $asOf`, `starts_at > $asOf`.
     *
     * Thứ tự: `release_date DESC, id ASC` (`id ASC` là tiebreaker ổn định
     * khi nhiều phim trùng ngày hoặc `release_date` NULL).
     *
     * @return list<array<string,mixed>>
     */
    public function findNowShowing(DateTimeImmutable $asOf): array
    {
        $asOfUtc = $asOf->setTimezone(new DateTimeZone('UTC'))->format(self::SQL_DATETIME);

        return $this->fetchAll(
            'SELECT m.id, m.slug, m.title, m.original_title, m.overview,
                    m.duration_minutes, m.release_date, m.age_rating,
                    m.poster_path, m.backdrop_path, m.trailer_key
             FROM movies m
             WHERE m.status = ?
               AND EXISTS (
                   SELECT 1
                   FROM showtimes s
                   WHERE s.movie_id = m.id
                     AND s.status = ?
                     AND s.sales_open_at IS NOT NULL
                     AND s.sales_open_at <= ?
                     AND s.sales_close_at IS NOT NULL
                     AND s.sales_close_at > ?
                     AND s.starts_at > ?
               )
             ORDER BY m.release_date DESC, m.id ASC',
            ['published', 'open', $asOfUtc, $asOfUtc, $asOfUtc]
        );
    }
}
