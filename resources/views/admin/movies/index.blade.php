{{--
    Trang quản trị phim — `GET /admin/movies?page=N`.

    - View KHÔNG chứa dữ liệu phim: `admin-movies.js` tải qua API và ghi DOM bằng `textContent`/`createElement`.
    - Chỉ nhúng giá trị controller đã kiểm (`$page` canonical) và token CSRF.
    - "Xóa" = lưu trữ (archived), luôn qua bước xác nhận; server mới là nơi quyết định.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<div class="cb-page-head">
    <div>
        <h1 class="h4">Phim</h1>
        <p>Phim ở trạng thái nháp chưa hiện với khách; lưu trữ thay cho xóa.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-secondary btn-sm" href="/admin/movies/import">Nhập từ TMDB</a>
        <button type="button" class="btn btn-primary btn-sm" id="admin-movie-new"
                aria-controls="admin-movie-form" aria-expanded="false" disabled>Thêm phim</button>
    </div>
</div>

<div id="admin-movies"
     data-page="{{ $page }}"
     data-list-api="/api/admin/movies"
     data-detail-api="/api/admin/movies/detail"
     data-create-api="/api/admin/movies"
     data-update-api="/api/admin/movies/update"
     data-archive-api="/api/admin/movies/archive"
     data-restore-api="/api/admin/movies/restore"
     data-csrf-token="{{ $csrf_token }}"
     data-csrf-header="{{ $csrf_header }}">
    <div class="cb-list-status">
        <span class="text-muted small" id="admin-movies-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-movies-retry" hidden>Thử lại</button>
    </div>

    <div id="admin-movies-message" class="mb-3" tabindex="-1" data-page-message></div>

    <form id="admin-movie-form" data-drawer aria-labelledby="admin-movie-form-title" novalidate hidden>
        <div class="cb-drawer-head">
            <h2 class="h5" id="admin-movie-form-title" tabindex="-1">Thêm phim</h2>
        </div>
        <fieldset class="cb-field-group row g-3">
        <legend>Thông tin chung</legend>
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
            <label for="mv-title-en" class="form-label">Tên tiếng Anh</label>
            <input type="text" class="form-control" id="mv-title-en" name="title_en" maxlength="200"
                   aria-describedby="mv-title-en-help">
            <div class="form-text" id="mv-title-en-help">Để trống thì trang tiếng Anh hiện tên tiếng Việt.</div>
        </div>
        </fieldset>
        <fieldset class="cb-field-group row g-3">
        <legend>Thời lượng và phát hành</legend>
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
        </fieldset>
        <fieldset class="cb-field-group row g-3">
        <legend>Hình ảnh và mô tả</legend>
        <div class="col-12">
            <label for="mv-poster-path" class="form-label">Ảnh poster (đường dẫn/URL)</label>
            <input type="text" class="form-control" id="mv-poster-path" name="poster_path" maxlength="500"
                   placeholder="/assets/img/... hoặc https://...">
        </div>
        <div class="col-12">
            <label for="mv-poster-path-en" class="form-label">Ảnh poster tiếng Anh (đường dẫn/URL)</label>
            <input type="text" class="form-control" id="mv-poster-path-en" name="poster_path_en" maxlength="500"
                   placeholder="/assets/img/... hoặc https://..." aria-describedby="mv-poster-path-en-help">
            <div class="form-text" id="mv-poster-path-en-help">Để trống thì trang tiếng Anh dùng poster tiếng Việt.</div>
        </div>
        <div class="col-12">
            <label for="mv-overview" class="form-label">Tóm tắt</label>
            <textarea class="form-control" id="mv-overview" name="overview" rows="4"></textarea>
        </div>
        <div class="col-12">
            <label for="mv-overview-en" class="form-label">Tóm tắt tiếng Anh</label>
            <textarea class="form-control" id="mv-overview-en" name="overview_en" rows="4"></textarea>
        </div>
        </fieldset>
        <div class="cb-drawer-foot">
            <button type="submit" class="btn btn-primary btn-sm" id="admin-movie-form-submit">Lưu</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-movie-form-close" data-drawer-close>Đóng</button>
        </div>
    </form>

    <section id="admin-movie-detail-panel" data-drawer aria-labelledby="admin-movie-detail-title" hidden>
        <div class="cb-drawer-head">
            <h2 class="h5" id="admin-movie-detail-title" tabindex="-1">Chi tiết phim</h2>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-movie-detail-close" data-drawer-close>Đóng chi tiết</button>
        </div>
        <div class="row g-3">
            <div class="col-4" id="admin-movie-poster"></div>
            <div class="col-8">
                <dl class="row mb-0" id="admin-movie-detail"></dl>
            </div>
        </div>
        <div id="admin-movie-actions" class="mt-3" hidden>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-movie-edit"
                        aria-controls="admin-movie-form" aria-expanded="false">Sửa</button>
                <button type="button" class="btn btn-outline-danger btn-sm" id="admin-movie-archive"
                        aria-controls="admin-movie-archive-confirm" aria-expanded="false">Lưu trữ (xóa)</button>
            </div>
        </div>
        <div id="admin-movie-restore-actions" class="mt-3" hidden>
            <button type="button" class="btn btn-outline-primary btn-sm" id="admin-movie-restore">Khôi phục về nháp</button>
        </div>
        <div id="admin-movie-archive-confirm" role="alertdialog"
             aria-labelledby="admin-movie-archive-question" hidden>
            <p class="mb-2" id="admin-movie-archive-question"></p>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-danger btn-sm" id="admin-movie-archive-yes">Xác nhận lưu trữ</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-movie-archive-no" data-confirm-no>Không</button>
            </div>
        </div>
    </section>

    <div id="admin-movies-results" hidden>
        <div class="table-responsive position-relative">
            <table class="table table-hover align-middle cb-table-actions">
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
        <ul class="pagination pagination-sm flex-wrap justify-content-center">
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
@endsection
