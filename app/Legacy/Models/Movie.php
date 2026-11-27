<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/**
 * Movie — danh sách phim cho form tạo suất quản trị (vòng đời suất: `ShowtimeQueries`).
 * Truy vấn đọc công khai nằm ở `App\Services\Catalog\PublicCatalogService`.
 *
 * Danh sách cột tường minh, KHÔNG `SELECT *`; KHÔNG có HTML hay logic hiển thị.
 */
final class Movie extends Model
{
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
