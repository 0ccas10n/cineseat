<?php

declare(strict_types=1);

/**
 * Form tạo suất chiếu nháp — `GET /admin/showtimes/create`.
 *
 * Quy tắc:
 * - Chỉ liệt kê phim `published` và phòng active thuộc rạp active (controller đã lọc);
 *   Creator vẫn kiểm lại khi ghi, dropdown không phải nguồn quyết định.
 * - `admin-showtimes.js` đổi giờ nhập (giờ `$display_timezone`) sang UTC rồi POST qua
 *   API tạo kèm header CSRF; form không tự submit kiểu HTML.
 * - Mọi giá trị từ DB đều escape.
 *
 * @var list<array<string,mixed>> $movies
 * @var list<array<string,mixed>> $rooms
 * @var string $display_timezone
 * @var string $csrf_token
 * @var string $csrf_header
 */
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item">Quản trị</li>
        <li class="breadcrumb-item"><a href="/admin/showtimes">Suất chiếu</a></li>
        <li class="breadcrumb-item active" aria-current="page">Tạo mới</li>
    </ol>
</nav>

<h1 class="h3 mb-1">Tạo suất chiếu</h1>
<p class="text-muted small">
    Suất mới ở trạng thái nháp. Nhập giờ theo <?= $this->escape($display_timezone) ?>.
</p>

<div id="admin-showtimes"
     data-view="create"
     data-create-api="/api/admin/showtimes"
     data-detail-path="/admin/showtimes/detail"
     data-csrf-token="<?= $this->escape($csrf_token) ?>"
     data-csrf-header="<?= $this->escape($csrf_header) ?>"
     data-display-timezone="<?= $this->escape($display_timezone) ?>">
    <div id="admin-showtimes-message" class="mb-3" tabindex="-1"></div>

    <?php if ($movies === [] || $rooms === []) : ?>
        <div class="alert alert-warning" role="note">
            Cần ít nhất một phim đã công bố và một phòng đang hoạt động để tạo suất chiếu.
        </div>
    <?php else : ?>
        <form id="admin-showtime-form" class="row g-3" novalidate>
            <div class="col-md-6">
                <label for="st-movie" class="form-label">Phim</label>
                <select class="form-select" id="st-movie" name="movie_id" required>
                    <option value="">— Chọn phim —</option>
                    <?php foreach ($movies as $movie) : ?>
                        <option value="<?= $this->escape($movie['id']) ?>">
                            <?= $this->escape($movie['title']) ?> (<?= $this->escape($movie['duration_minutes']) ?> phút)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label for="st-room" class="form-label">Phòng</label>
                <select class="form-select" id="st-room" name="room_id" required>
                    <option value="">— Chọn phòng —</option>
                    <?php foreach ($rooms as $room) : ?>
                        <option value="<?= $this->escape($room['id']) ?>">
                            <?= $this->escape($room['cinema_name']) ?> · <?= $this->escape($room['code']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label for="st-starts" class="form-label">Bắt đầu</label>
                <input type="datetime-local" class="form-control" id="st-starts" name="starts_at" required>
            </div>
            <div class="col-md-4">
                <label for="st-sales-open" class="form-label">Mở bán</label>
                <input type="datetime-local" class="form-control" id="st-sales-open" name="sales_open_at" required>
            </div>
            <div class="col-md-4">
                <label for="st-sales-close" class="form-label">Đóng bán</label>
                <input type="datetime-local" class="form-control" id="st-sales-close" name="sales_close_at" required>
            </div>
            <div class="col-md-4">
                <label for="st-format" class="form-label">Định dạng</label>
                <input type="text" class="form-control" id="st-format" name="format" value="2D" maxlength="20" required>
            </div>
            <div class="col-md-4">
                <label for="st-language" class="form-label">Ngôn ngữ</label>
                <input type="text" class="form-control" id="st-language" name="language" value="vi" maxlength="20" required>
            </div>
            <div class="col-md-4">
                <label for="st-cleanup" class="form-label">Dọn phòng (phút)</label>
                <input type="number" class="form-control" id="st-cleanup" name="cleanup_minutes" value="30" min="0" max="65535" step="1" required>
            </div>
            <div class="col-12 d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary">Tạo suất nháp</button>
                <a href="/admin/showtimes" class="btn btn-outline-secondary">Hủy bỏ</a>
            </div>
        </form>
    <?php endif; ?>
</div>

<noscript>
    <div class="alert alert-warning" role="note">Trang này cần JavaScript để gửi form.</div>
</noscript>

<script src="/assets/js/admin-showtimes.js" defer></script>
