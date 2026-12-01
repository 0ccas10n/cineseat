{{-- Trang quản trị suất chiếu: khung danh sách; `admin-showtimes.js` tải dữ liệu qua API, view không chứa suất chiếu. --}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item">Quản trị</li>
        <li class="breadcrumb-item active" aria-current="page">Suất chiếu</li>
    </ol>
</nav>

<div class="cb-admin-header">
    <h1 class="h3">Suất chiếu</h1>
    <a href="/admin/showtimes/create" class="btn btn-primary btn-sm">Tạo suất chiếu</a>
</div>
<p class="text-muted small">
    Thời gian hiển thị theo giờ {{ $display_timezone }}; dữ liệu gốc lưu theo UTC.
</p>

<div id="admin-showtimes"
     data-view="list"
     data-page="{{ $page }}"
     data-list-api="/api/admin/showtimes"
     data-detail-path="/admin/showtimes/detail"
     data-display-timezone="{{ $display_timezone }}">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="admin-showtimes-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-primary btn-sm" id="admin-showtimes-retry" hidden>Thử lại</button>
    </div>

    <div id="admin-showtimes-message" class="mb-3"></div>

    <div id="admin-showtimes-results" hidden>
        <div class="table-responsive position-relative">
            <table class="table table-sm table-hover align-middle cb-table-actions">
                <caption id="admin-showtimes-caption" tabindex="-1">Danh sách suất chiếu</caption>
                <thead>
                    <tr>
                        <th scope="col">ID</th>
                        <th scope="col">Phim</th>
                        <th scope="col">Rạp · Phòng</th>
                        <th scope="col">Bắt đầu</th>
                        <th scope="col">Kết thúc</th>
                        <th scope="col">Định dạng · Ngôn ngữ</th>
                        <th scope="col">Trạng thái</th>
                        <th scope="col"><span class="visually-hidden">Thao tác</span></th>
                    </tr>
                </thead>
                <tbody id="admin-showtimes-rows"></tbody>
            </table>
        </div>
    </div>

    <nav aria-label="Phân trang suất chiếu" id="admin-showtimes-pager" hidden>
        <ul class="pagination pagination-sm flex-wrap justify-content-center">
            <li class="page-item"><a class="page-link" id="admin-showtimes-prev" href="#" hidden>Trang trước</a></li>
            <li class="page-item active" aria-current="page"><span class="page-link" id="admin-showtimes-current"></span></li>
            <li class="page-item"><a class="page-link" id="admin-showtimes-next" href="#" hidden>Trang sau</a></li>
        </ul>
    </nav>
</div>

<noscript>
    <div class="alert alert-warning" role="note">Trang này cần JavaScript để tải dữ liệu suất chiếu.</div>
</noscript>

<script src="/assets/js/admin-showtimes.js" defer></script>
@endsection
