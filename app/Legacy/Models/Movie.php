<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/**
 * Movie — truy xuất danh sách phim (bảng `movies`).
 *
 * Quy tắc (batch 1 của TASKS.md 3.4.4, phục vụ Task 4.1 + 4.2):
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

    /** Cột chi tiết quản trị: đủ cho form + token `updated_at`, không có tmdb_id/metadata/backdrop/trailer. */
    private const ADMIN_DETAIL_COLUMNS = 'id, slug, title, original_title, overview, duration_minutes,
                    release_date, age_rating, poster_path, status, created_at, updated_at';

    /** Token `updated_at` mới: luôn lớn hơn token cũ; NULL cũ ⇒ giờ DB. */
    private const NEXT_UPDATED_AT = 'COALESCE(GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND), UTC_TIMESTAMP(6))';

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

    /**
     * Lấy 1 phim theo id, bất kể `status`.
     *
     * Dành cho `ShowtimeUpdater`: phải báo RIÊNG "không tồn tại" với "tồn tại
     * nhưng không published". `findPublishedBySlug()` không dùng được cho việc đó:
     * nó lọc sẵn `published` nên `null` gộp mất cả hai nguyên nhân.
     *
     * `PLAIN SELECT`, KHÔNG khóa: Updater chỉ sửa lịch của suất draft đã có, mà
     * suất draft tồn tại thì archive phim đã bị chặn. Creator tạo suất mới nên
     * dùng `lockForShowtimeSnapshot()` thay vì method này.
     *
     * @return array<string,mixed>|null
     */
    public function findById(int $movieId): ?array
    {
        return $this->fetchOne(
            'SELECT id, title, duration_minutes, status
             FROM movies
             WHERE id = ?
             LIMIT 1',
            [$movieId]
        );
    }

    /**
     * Đọc phim để chụp snapshot cho suất mới, giữ khóa chia sẻ tới hết transaction của caller.
     *
     * `FOR SHARE` chặn archive/sửa phim (cần `FOR UPDATE`) chen vào giữa lúc kiểm `published`
     * và lúc INSERT suất; đọc khóa luôn thấy bản đã commit mới nhất. Caller phải đang ở trong
     * transaction và đã khóa phòng trước (thứ tự room → movie).
     *
     * @return array<string,mixed>|null
     */
    public function lockForShowtimeSnapshot(int $movieId): ?array
    {
        return $this->fetchOne(
            'SELECT id, title, duration_minutes, status
             FROM movies
             WHERE id = ?
             LIMIT 1
             FOR SHARE',
            [$movieId]
        );
    }

    /**
     * Chi tiết phim cho admin (mọi status): đúng các cột form quản trị dùng, không đọc metadata/TMDB.
     *
     * @return array<string,mixed>|null
     */
    public function findAdminById(int $movieId): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::ADMIN_DETAIL_COLUMNS . '
             FROM movies
             WHERE id = ?
             LIMIT 1',
            [$movieId]
        );
    }

    /**
     * Như `findAdminById()` nhưng khóa `FOR UPDATE`; caller (AdminMovieService) sở hữu transaction.
     *
     * @return array<string,mixed>|null
     */
    public function lockAdminById(int $movieId): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::ADMIN_DETAIL_COLUMNS . '
             FROM movies
             WHERE id = ?
             LIMIT 1
             FOR UPDATE',
            [$movieId]
        );
    }

    /**
     * Chèn phim từ form quản trị; cột ngoài form (tmdb_id, metadata_*, backdrop, trailer) để NULL.
     *
     * Lỗi trùng `uq_movies_slug` nổi lên dạng PDOException 1062 để service quyết định thử slug khác.
     *
     * @param array{slug:string,title:string,original_title:?string,overview:?string,duration_minutes:int,
     *              release_date:?string,age_rating:?string,poster_path:?string,status:string} $row
     */
    public function insertAdmin(array $row): int
    {
        $this->execute(
            'INSERT INTO movies (slug, title, original_title, overview, duration_minutes,
                                 release_date, age_rating, poster_path, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))',
            [
                $row['slug'],
                $row['title'],
                $row['original_title'],
                $row['overview'],
                $row['duration_minutes'],
                $row['release_date'],
                $row['age_rating'],
                $row['poster_path'],
                $row['status'],
            ]
        );

        return (int) $this->lastInsertId();
    }

    /**
     * Ghi tám trường form; slug và cột ngoài form không có trong SET nên giữ nguyên.
     *
     * Ràng `updated_at <=> token` và `status <> 'archived'` để writer ngoài protocol khóa cũng
     * không lọt. Token mới luôn lớn hơn token cũ (kể cả khi đồng hồ DB lùi); NULL cũ thì lấy giờ DB.
     *
     * @param array{title:string,original_title:?string,overview:?string,duration_minutes:int,
     *              release_date:?string,age_rating:?string,poster_path:?string,status:string} $row
     */
    public function updateAdminFields(int $movieId, ?string $expectedUpdatedAt, array $row): int
    {
        return $this->execute(
            'UPDATE movies
             SET title = ?, original_title = ?, overview = ?, duration_minutes = ?,
                 release_date = ?, age_rating = ?, poster_path = ?, status = ?,
                 updated_at = ' . self::NEXT_UPDATED_AT . '
             WHERE id = ? AND updated_at <=> ? AND status <> ?',
            [
                $row['title'],
                $row['original_title'],
                $row['overview'],
                $row['duration_minutes'],
                $row['release_date'],
                $row['age_rating'],
                $row['poster_path'],
                $row['status'],
                $movieId,
                $expectedUpdatedAt,
                'archived',
            ]
        );
    }

    /** Chuyển sang `archived` (xóa mềm); cùng điều kiện token như `updateAdminFields()`. */
    public function markArchived(int $movieId, ?string $expectedUpdatedAt): int
    {
        return $this->execute(
            'UPDATE movies
             SET status = ?, updated_at = ' . self::NEXT_UPDATED_AT . '
             WHERE id = ? AND updated_at <=> ? AND status <> ?',
            ['archived', $movieId, $expectedUpdatedAt, 'archived']
        );
    }

    /**
     * Số suất `draft` và `open` của phim; đọc thường (không khóa). Gọi sau khi đã khóa dòng phim
     * dưới READ COMMITTED nên thấy mọi suất đã commit của writer tuân thủ protocol.
     *
     * @return array{draft:int,open:int}
     */
    public function countActiveShowtimes(int $movieId): array
    {
        $row = $this->fetchOne(
            'SELECT COALESCE(SUM(status = ?), 0) AS draft_count, COALESCE(SUM(status = ?), 0) AS open_count
             FROM showtimes
             WHERE movie_id = ? AND status IN (?, ?)',
            ['draft', 'open', $movieId, 'draft', 'open']
        );

        return ['draft' => (int) ($row['draft_count'] ?? 0), 'open' => (int) ($row['open_count'] ?? 0)];
    }

    /**
     * Phim chọn được trong form tạo suất quản trị: chỉ `published`, đúng điều kiện
     * `ShowtimeCreator` chấp nhận (phim khác bị từ chối `MOVIE_NOT_PUBLISHED`).
     *
     * shortcut: không phân trang, cần nâng cấp khi danh mục phim lên vài trăm.
     *
     * @return list<array<string,mixed>>
     */
    public function listPublishedForAdmin(): array
    {
        return $this->fetchAll(
            'SELECT id, title, duration_minutes
             FROM movies
             WHERE status = ?
             ORDER BY title ASC, id ASC',
            ['published']
        );
    }

    /**
     * Một trang danh sách phim quản trị, mọi `status`, mới tạo trước (`id DESC`, PK nên tất định).
     *
     * Caller xin `per_page + 1` dòng để biết còn trang sau; không đếm tổng.
     * Chỉ các cột API quản trị trả về; không đọc overview, ảnh, trailer, metadata.
     *
     * @return list<array<string,mixed>>
     */
    public function findAdminPage(int $limit, int $offset): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new InvalidArgumentException('Admin movie pagination is outside the supported range.');
        }

        $statement = $this->pdo()->prepare(
            'SELECT id, slug, title, original_title, duration_minutes,
                    release_date, age_rating, status, updated_at
             FROM movies
             ORDER BY id DESC
             LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();

        /** @var list<array<string,mixed>> $rows */
        $rows = $statement->fetchAll();
        return $rows;
    }

    /**
     * Lấy 1 phim theo slug, CHỈ khi `status = 'published'`.
     *
     * `draft` / `archived` được coi như không tồn tại với người dùng (trả
     * `null`) ⇒ controller trả 404. Đây là hợp đồng của trang chi tiết
     * (Task 4.2), KHÁC với `findNowShowing()`: phim published không có suất
     * hợp lệ vẫn phải mở được trang chi tiết.
     *
     * @return array<string,mixed>|null
     */
    public function findPublishedBySlug(string $slug): ?array
    {
        return $this->fetchOne(
            'SELECT id, slug, title, original_title, overview,
                    duration_minutes, release_date, age_rating,
                    poster_path, backdrop_path, trailer_key
             FROM movies
             WHERE slug = ? AND status = ?',
            [$slug, 'published']
        );
    }

    /**
     * Lịch chiếu có thể bán của 1 phim tại mốc `$asOf` (Task 4.2).
     *
     * Điều kiện — GIỐNG HỆT tiêu chí "suất đang bán" của `findNowShowing()`
     * để trang chiếu khớp với lý do phim xuất hiện ở trang chủ:
     * `status = 'open'`, `sales_open_at <= $asOf`, `sales_close_at > $asOf`,
     * `starts_at > $asOf`; mốc sales NULL không đủ điều kiện.
     *
     * JOIN `rooms`/`cinemas` chỉ để lấy tên rạp + mã/tên phòng hiển thị.
     * KHÔNG lọc thêm theo `rooms.is_active` / `cinemas.is_active`: chưa có
     * căn cứ nghiệp vụ đã chốt cho điều đó, và lọc ở đây sẽ làm khuất 1
     * suất đang bán. KHÔNG đụng `showtime_seats`/`price_rules`.
     *
     * Thứ tự: `starts_at ASC, s.id ASC` — `id ASC` là tiebreaker ổn định
     * khi nhiều phòng chiếu cùng giờ (nếu chỉ `starts_at`, MySQL không bảo
     * đảm thứ tự giữa các dòng trùng phím).
     *
     * @return list<array<string,mixed>>
     */
    public function findBookableShowtimes(int $movieId, DateTimeImmutable $asOf): array
    {
        $asOfUtc = $asOf->setTimezone(new DateTimeZone('UTC'))->format(self::SQL_DATETIME);

        return $this->fetchAll(
            'SELECT s.id, s.movie_id, s.room_id, s.starts_at,
                    s.format, s.language,
                    r.code AS room_code, r.name AS room_name,
                    c.id AS cinema_id, c.code AS cinema_code, c.name AS cinema_name
             FROM showtimes s
             JOIN rooms r ON r.id = s.room_id
             JOIN cinemas c ON c.id = r.cinema_id
             WHERE s.movie_id = ?
               AND s.status = ?
               AND s.sales_open_at IS NOT NULL
               AND s.sales_open_at <= ?
               AND s.sales_close_at IS NOT NULL
               AND s.sales_close_at > ?
               AND s.starts_at > ?
             ORDER BY s.starts_at ASC, s.id ASC',
            [$movieId, 'open', $asOfUtc, $asOfUtc, $asOfUtc]
        );
    }
}
