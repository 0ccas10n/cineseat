<?php

declare(strict_types=1);

/**
 * Trang chi tiết suất chiếu quản trị — `GET /admin/showtimes/detail?showtime_id=N`.
 *
 * Quy tắc:
 * - View KHÔNG chứa dữ liệu suất chiếu: `admin-showtimes.js` tải qua API detail.
 * - `$showtime_id` là chuỗi số nguyên canonical controller đã kiểm; giữ dạng chuỗi
 *   để BIGINT không bị làm tròn khi JS đọc, và luôn escape.
 * - Không kiểm tồn tại ở đây: API trả 404 và JS báo "không tìm thấy".
 * - Khu thao tác (sửa/publish/hủy) chỉ hiện khi API báo suất `draft`; service vẫn
 *   là nơi quyết định, nút ẩn/hiện chỉ để tránh thao tác chắc chắn bị từ chối.
 *
 * @var string $showtime_id
 * @var string $display_timezone
 * @var string $csrf_token
 * @var string $csrf_header
 */
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item">Quản trị</li>
        <li class="breadcrumb-item"><a href="/admin/showtimes">Suất chiếu</a></li>
        <li class="breadcrumb-item active" aria-current="page">Chi tiết</li>
    </ol>
</nav>

<h1 class="h3 mb-1">Suất chiếu #<?= $this->escape($showtime_id) ?></h1>
<p class="text-muted small">
    Thời gian hiển thị theo giờ <?= $this->escape($display_timezone) ?>; giá trị UTC gốc nằm trong thuộc tính <code>datetime</code>.
</p>

<div id="admin-showtimes"
     data-view="detail"
     data-showtime-id="<?= $this->escape($showtime_id) ?>"
     data-detail-api="/api/admin/showtimes/detail"
     data-update-api="/api/admin/showtimes/update"
     data-publish-api="/api/admin/showtimes/publish"
     data-cancel-api="/api/admin/showtimes/cancel"
     data-list-path="/admin/showtimes"
     data-csrf-token="<?= $this->escape($csrf_token) ?>"
     data-csrf-header="<?= $this->escape($csrf_header) ?>"
     data-display-timezone="<?= $this->escape($display_timezone) ?>">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="admin-showtimes-status" role="status" aria-live="polite">Đang tải chi tiết…</span>
        <button type="button" class="btn btn-outline-primary btn-sm" id="admin-showtimes-retry" hidden>Thử lại</button>
    </div>

    <div id="admin-showtimes-message" class="mb-3" tabindex="-1"></div>

    <div id="admin-showtimes-results" hidden>
        <h2 class="h5" id="admin-showtimes-caption" tabindex="-1">Thông tin suất chiếu</h2>
        <dl class="row" id="admin-showtime-detail"></dl>

        <?php /* `hidden` nằm ở khung ngoài: `d-flex` có `!important` sẽ đè `[hidden]` nếu đặt chung. */ ?>
        <div id="admin-showtime-actions" hidden>
            <div class="d-flex flex-wrap gap-2 mb-3">
                <button type="button" class="btn btn-outline-primary btn-sm" id="admin-showtime-edit"
                        aria-controls="admin-showtime-form" aria-expanded="false">Sửa lịch</button>
                <button type="button" class="btn btn-success btn-sm" id="admin-showtime-publish">Publish (mở bán)</button>
                <button type="button" class="btn btn-outline-danger btn-sm" id="admin-showtime-cancel">Hủy suất</button>
            </div>
        </div>

        <form id="admin-showtime-form" class="row g-3 border rounded p-3 mb-3" novalidate hidden>
            <h3 class="h6 col-12 mb-0">Sửa lịch suất nháp</h3>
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
                <input type="text" class="form-control" id="st-format" name="format" maxlength="20" required>
            </div>
            <div class="col-md-4">
                <label for="st-language" class="form-label">Ngôn ngữ</label>
                <input type="text" class="form-control" id="st-language" name="language" maxlength="20" required>
            </div>
            <div class="col-md-4">
                <label for="st-cleanup" class="form-label">Dọn phòng (phút)</label>
                <input type="number" class="form-control" id="st-cleanup" name="cleanup_minutes" min="0" max="65535" step="1" required>
            </div>
            <div class="col-12 d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary btn-sm">Lưu thay đổi</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-showtime-form-close">Đóng</button>
            </div>
        </form>
    </div>

    <a href="/admin/showtimes" class="btn btn-outline-secondary btn-sm">Quay lại danh sách</a>
</div>

<noscript>
    <div class="alert alert-warning" role="note">Trang này cần JavaScript để tải dữ liệu suất chiếu.</div>
</noscript>

<script src="/assets/js/admin-showtimes.js" defer></script>
