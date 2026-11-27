<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/**
 * Movie — truy xuất bảng `movies` cho vòng đời suất chiếu (quản trị phim: `AdminMovieService`).
 * Truy vấn đọc công khai nằm ở `App\Services\Catalog\PublicCatalogService`.
 *
 * Danh sách cột tường minh, KHÔNG `SELECT *`; KHÔNG có HTML hay logic hiển thị.
 */
final class Movie extends Model
{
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
}
