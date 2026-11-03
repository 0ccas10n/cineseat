<?php

declare(strict_types=1);

/**
 * Trang quản trị phim — `GET /admin/movies?page=N`.
 *
 * Quy tắc:
 * - View KHÔNG chứa dữ liệu phim: `admin-movies.js` tải qua API và ghi DOM bằng
 *   `textContent`/`createElement`.
 * - Chỉ nhúng giá trị controller đã kiểm (`$page` canonical) và token CSRF, luôn escape.
 * - "Xóa" = lưu trữ (archived), luôn qua bước xác nhận; server mới là nơi quyết định
 *   có lưu trữ được hay không (còn suất draft/open thì bị chặn).
 * - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
 *
 * @var string $page
 * @var string $csrf_token
 * @var string $csrf_header
 */
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item">Quản trị</li>
        <li class="breadcrumb-item active" aria-current="page">Phim</li>
    </ol>
</nav>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
    <h1 class="h3 mb-0">Phim</h1>
    <button type="button" class="btn btn-primary btn-sm" id="admin-movie-new"
            aria-controls="admin-movie-form" aria-expanded="false" disabled>Thêm phim</button>
</div>

<div id="admin-movies"
     data-page="<?= $this->escape($page) ?>"
     data-list-api="/api/admin/movies"
     data-detail-api="/api/admin/movies/detail"
     data-create-api="/api/admin/movies"
     data-update-api="/api/admin/movies/update"
     data-archive-api="/api/admin/movies/archive"
     data-csrf-token="<?= $this->escape($csrf_token) ?>"
     data-csrf-header="<?= $this->escape($csrf_header) ?>">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="admin-movies-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-primary btn-sm" id="admin-movies-retry" hidden>Thử lại</button>
    </div>

    <div id="admin-movies-message" class="mb-3" tabindex="-1"></div>

    <form id="admin-movie-form" class="row g-3 border rounded p-3 mb-3" novalidate hidden>
        <h2 class="h5 col-12 mb-0" id="admin-movie-form-title" tabindex="-1">Thêm phim</h2>
        <div class="col-md-8">
            <label for="mv-title" class="form-label">Tên phim <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="mv-title" name="title" maxlength="200" required>
            <div class="form-text">Tối đa 200 ký tự. Slug được tạo tự động khi thêm và không đổi khi sửa tên.</div>
        </div>
        <div class="col-md-4">
            <label for="mv-status" class="form-label">Trạng thái</label>
            <select class="form-select" id="mv-status" name="status">
                <option value="draft">Nháp</option>
                <option value="published">Đã công bố</option>
            </select>
        </div>
        <div class="col-md-8">
            <label for="mv-original-title" class="form-label">Tên gốc</label>
            <input type="text" class="form-control" id="mv-original-title" name="original_title" maxlength="255">
        </div>
        <div class="col-md-4">
            <label for="mv-duration" class="form-label">Thời lượng (phút) <span class="text-danger">*</span></label>
            <input type="number" class="form-control" id="mv-duration" name="duration_minutes" min="1" max="65535" step="1" required>
        </div>
        <div class="col-md-4">
            <label for="mv-release-date" class="form-label">Ngày khởi chiếu</label>
            <input type="date" class="form-control" id="mv-release-date" name="release_date">
        </div>
        <div class="col-md-4">
            <label for="mv-age-rating" class="form-label">Phân loại độ tuổi</label>
            <input type="text" class="form-control" id="mv-age-rating" name="age_rating" maxlength="16">
        </div>
        <div class="col-md-4">
            <label for="mv-poster-path" class="form-label">Ảnh poster (đường dẫn/URL)</label>
            <input type="text" class="form-control" id="mv-poster-path" name="poster_path" maxlength="500"
                   placeholder="/assets/img/... hoặc https://...">
        </div>
        <div class="col-12">
            <label for="mv-overview" class="form-label">Tóm tắt</label>
            <textarea class="form-control" id="mv-overview" name="overview" rows="4"></textarea>
        </div>
        <div class="col-12">
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary btn-sm" id="admin-movie-form-submit">Lưu</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-movie-form-close">Đóng</button>
            </div>
        </div>
    </form>

    <section id="admin-movie-detail-panel" class="border rounded p-3 mb-3" aria-labelledby="admin-movie-detail-title" hidden>
        <h2 class="h5" id="admin-movie-detail-title" tabindex="-1">Chi tiết phim</h2>
        <div class="row g-3">
            <div class="col-md-3" id="admin-movie-poster"></div>
            <div class="col-md-9">
                <dl class="row mb-0" id="admin-movie-detail"></dl>
            </div>
        </div>
        <div id="admin-movie-actions" class="mt-3" hidden>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-outline-primary btn-sm" id="admin-movie-edit"
                        aria-controls="admin-movie-form" aria-expanded="false">Sửa</button>
                <button type="button" class="btn btn-outline-danger btn-sm" id="admin-movie-archive"
                        aria-controls="admin-movie-archive-confirm" aria-expanded="false">Lưu trữ (xóa)</button>
            </div>
        </div>
        <div id="admin-movie-archive-confirm" class="alert alert-warning mt-3 mb-0" role="alertdialog"
             aria-labelledby="admin-movie-archive-question" hidden>
            <p class="mb-2" id="admin-movie-archive-question"></p>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-danger btn-sm" id="admin-movie-archive-yes">Xác nhận lưu trữ</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-movie-archive-no">Không</button>
            </div>
        </div>
        <button type="button" class="btn btn-link btn-sm px-0 mt-2" id="admin-movie-detail-close">Đóng chi tiết</button>
    </section>

    <div id="admin-movies-results" hidden>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle">
                <caption id="admin-movies-caption" tabindex="-1">Danh sách phim (mới tạo trước)</caption>
                <thead>
                    <tr>
                        <th scope="col">ID</th>
                        <th scope="col">Tên phim</th>
                        <th scope="col">Thời lượng</th>
                        <th scope="col">Khởi chiếu</th>
                        <th scope="col">Phân loại</th>
                        <th scope="col">Trạng thái</th>
                        <th scope="col"><span class="visually-hidden">Thao tác</span></th>
                    </tr>
                </thead>
                <tbody id="admin-movies-rows"></tbody>
            </table>
        </div>
        <p class="text-muted" id="admin-movies-empty" hidden></p>
    </div>

    <nav aria-label="Phân trang phim" id="admin-movies-pager" hidden>
        <ul class="pagination pagination-sm flex-wrap">
            <li class="page-item"><a class="page-link" id="admin-movies-prev" href="#" hidden>Trang trước</a></li>
            <li class="page-item active" aria-current="page"><span class="page-link" id="admin-movies-current"></span></li>
            <li class="page-item"><a class="page-link" id="admin-movies-next" href="#" hidden>Trang sau</a></li>
        </ul>
    </nav>
</div>

<noscript>
    <div class="alert alert-warning" role="note">Trang này cần JavaScript để tải dữ liệu phim.</div>
</noscript>

<script src="/assets/js/admin-movies.js" defer></script>
