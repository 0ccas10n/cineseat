{{--
    Trang nhập phim từ TMDB — `GET /admin/movies/import`.

    - View KHÔNG chứa dữ liệu phim: `admin-tmdb-import.js` đọc/ghi qua `/api/admin/tmdb/*` và ghi DOM bằng
      `textContent`/`createElement`.
    - Nhập hoặc đồng bộ lại luôn qua bản xem trước; server mới là nơi quyết định.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
    - Bảng lấy tên từ tiêu đề (`aria-labelledby`): `caption` ẩn làm khung cuộn tràn 1 px.
    - Bảng xem trước không dùng `table-responsive`: kiểu của quản trị giới hạn chiều cao, thành cuộn lồng cuộn.
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item">Quản trị</li>
        <li class="breadcrumb-item"><a href="/admin/movies">Phim</a></li>
        <li class="breadcrumb-item active" aria-current="page">Nhập từ TMDB</li>
    </ol>
</nav>

<div class="cb-admin-header">
    <h1 class="h3">Nhập phim từ TMDB</h1>
    <a class="btn btn-outline-secondary btn-sm" href="/about">Ghi công TMDB</a>
</div>

<div id="admin-tmdb"
     data-search-api="/api/admin/tmdb/search"
     data-preview-api="/api/admin/tmdb/preview"
     data-imported-api="/api/admin/tmdb/imported"
     data-import-api="/api/admin/tmdb/import"
     data-csrf-token="{{ $csrf_token }}"
     data-csrf-header="{{ $csrf_header }}">
    <p class="text-muted small">
        Phim mới được tạo ở trạng thái nháp. Dữ liệu lấy từ TMDB phải được đồng bộ lại trong vòng 6 tháng.
    </p>

    <form id="tmdb-search" class="row g-2 align-items-end cb-form-card mb-3" role="search" novalidate>
        <div class="col-sm-8 col-lg-5">
            <label for="tmdb-query" class="form-label">Tên phim cần tìm</label>
            <input type="search" class="form-control" id="tmdb-query" name="q" maxlength="100" autocomplete="off">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary" id="tmdb-search-submit">Tìm trên TMDB</button>
        </div>
    </form>

    <div id="tmdb-search-status" class="mb-3" role="status" aria-live="polite"></div>

    <div id="tmdb-message" class="mb-3" role="status" aria-live="polite" tabindex="-1"></div>

    <section id="tmdb-preview" class="border rounded p-3 mb-3 bg-body" aria-labelledby="tmdb-preview-title" hidden>
        <h2 class="h5 text-break" id="tmdb-preview-title" tabindex="-1">Xem trước</h2>
        <p class="alert alert-warning" id="tmdb-preview-warning" hidden></p>
        <div class="overflow-x-auto">
            <table class="table table-sm align-top" aria-labelledby="tmdb-preview-title">
                <thead>
                    <tr>
                        <th scope="col">Trường</th>
                        <th scope="col" id="tmdb-current-head" hidden>Hiện tại</th>
                        <th scope="col">TMDB</th>
                    </tr>
                </thead>
                <tbody id="tmdb-preview-rows"></tbody>
            </table>
        </div>
        <div class="mb-3" id="tmdb-duration-block" hidden>
            <label for="tmdb-duration" class="form-label">Thời lượng (phút) — TMDB chưa có, hãy nhập</label>
            <input type="number" class="form-control w-auto" id="tmdb-duration" min="1" max="65535" step="1">
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-primary btn-sm" id="tmdb-confirm">Xác nhận nhập</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="tmdb-cancel">Hủy</button>
        </div>
    </section>

    <section id="tmdb-results" class="mb-4" aria-labelledby="tmdb-results-title" hidden>
        <h2 class="h5" id="tmdb-results-title">Kết quả tìm</h2>
        <ul class="list-group mb-2" id="tmdb-results-list"></ul>
        <p class="text-muted" id="tmdb-results-empty" hidden>Không tìm thấy phim nào.</p>
        <div class="d-flex align-items-center gap-2">
            <button type="button" class="btn btn-outline-secondary btn-sm" id="tmdb-results-prev">Trang trước</button>
            <span class="small" id="tmdb-results-page"></span>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="tmdb-results-next">Trang sau</button>
        </div>
    </section>

    <section aria-labelledby="tmdb-imported-title">
        <h2 class="h5" id="tmdb-imported-title">Phim đã nhập</h2>
        <p class="small text-muted" id="tmdb-imported-status" role="status" aria-live="polite">Đang tải danh sách…</p>
        <button type="button" class="btn btn-outline-primary btn-sm mb-2" id="tmdb-imported-retry" hidden>Thử lại</button>
        <div class="table-responsive position-relative">
            <table class="table table-sm table-hover align-middle cb-table-actions" aria-labelledby="tmdb-imported-title">
                <thead>
                    <tr>
                        <th scope="col">ID</th>
                        <th scope="col">Tên phim</th>
                        <th scope="col">TMDB ID</th>
                        <th scope="col">Trạng thái</th>
                        <th scope="col">Đồng bộ lần cuối</th>
                        <th scope="col"><span class="visually-hidden">Thao tác</span></th>
                    </tr>
                </thead>
                <tbody id="tmdb-imported-rows"></tbody>
            </table>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-outline-secondary btn-sm" id="tmdb-imported-prev">Trang trước</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="tmdb-imported-next">Trang sau</button>
        </div>
    </section>
</div>

<noscript>
    <div class="alert alert-warning" role="note">Trang này cần JavaScript để nhập phim.</div>
</noscript>

<script src="/assets/js/admin-tmdb-import.js" defer></script>
@endsection
