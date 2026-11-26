<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use InvalidArgumentException;
use PDO;

/**
 * Movie — truy xuất bảng `movies` cho quản trị phim và vòng đời suất chiếu.
 * Truy vấn đọc công khai nằm ở `App\Services\Catalog\PublicCatalogService`.
 *
 * Danh sách cột tường minh, KHÔNG `SELECT *`; KHÔNG có HTML hay logic hiển thị.
 */
final class Movie extends Model
{
    /** Cột chi tiết quản trị: đủ cho form + token `updated_at`, không có tmdb_id/metadata/backdrop/trailer. */
    private const ADMIN_DETAIL_COLUMNS = 'id, slug, title, original_title, overview, duration_minutes,
                    release_date, age_rating, poster_path, status, created_at, updated_at';

    /** Token `updated_at` mới: luôn lớn hơn token cũ; NULL cũ ⇒ giờ DB. */
    private const NEXT_UPDATED_AT = 'COALESCE(GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND), UTC_TIMESTAMP(6))';

    /**
     * Lấy 1 phim theo id, bất kể `status`.
     *
     * Dành cho `ShowtimeUpdater`: phải báo RIÊNG "không tồn tại" với "tồn tại
     * nhưng không published". Truy vấn công khai theo slug lọc sẵn `published`
     * nên `null` gộp mất cả hai nguyên nhân.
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

}
