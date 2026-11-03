<?php

declare(strict_types=1);

/**
 * Khung trang chi tiết suất chiếu quản trị — `GET /admin/showtimes/detail?showtime_id=N`.
 *
 * Quy tắc:
 * - View KHÔNG chứa dữ liệu suất chiếu: `admin-showtimes.js` tải qua API detail.
 * - `$showtime_id` là chuỗi số nguyên canonical controller đã kiểm; giữ dạng chuỗi
 *   để BIGINT không bị làm tròn khi JS đọc, và luôn escape.
 * - Không kiểm tồn tại ở đây: API trả 404 và JS báo "không tìm thấy".
 *
 * @var string $showtime_id
 * @var string $display_timezone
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
    Chỉ xem. Thời gian hiển thị theo giờ <?= $this->escape($display_timezone) ?>; giá trị UTC gốc nằm trong thuộc tính <code>datetime</code>.
</p>

<div id="admin-showtimes"
     data-view="detail"
     data-showtime-id="<?= $this->escape($showtime_id) ?>"
     data-detail-api="/api/admin/showtimes/detail"
     data-list-path="/admin/showtimes"
     data-display-timezone="<?= $this->escape($display_timezone) ?>">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="admin-showtimes-status" role="status" aria-live="polite">Đang tải chi tiết…</span>
        <button type="button" class="btn btn-outline-primary btn-sm" id="admin-showtimes-retry" hidden>Thử lại</button>
    </div>

    <div id="admin-showtimes-message" class="mb-3"></div>

    <div id="admin-showtimes-results" hidden>
        <h2 class="h5" id="admin-showtimes-caption" tabindex="-1">Thông tin suất chiếu</h2>
        <dl class="row" id="admin-showtime-detail"></dl>
    </div>

    <a href="/admin/showtimes" class="btn btn-outline-secondary btn-sm">Quay lại danh sách</a>
</div>

<noscript>
    <div class="alert alert-warning" role="note">Trang này cần JavaScript để tải dữ liệu suất chiếu.</div>
</noscript>

<script src="/assets/js/admin-showtimes.js" defer></script>
