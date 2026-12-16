{{-- Trang quản trị suất chiếu: khung danh sách; `admin-showtimes.js` tải dữ liệu qua API, view không chứa suất chiếu. --}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<div class="cb-page-head">
    <div>
        <h1 class="h4">Suất chiếu</h1>
        <p>Lịch theo giờ của rạp, danh sách theo giờ {{ $display_timezone }}; dữ liệu gốc lưu theo UTC.</p>
    </div>
    <a href="/admin/showtimes/create" class="btn btn-primary btn-sm">Tạo suất chiếu</a>
</div>

<div class="cb-segmented" role="group" aria-label="Cách xem suất chiếu">
    <button type="button" class="btn btn-sm active" data-showtimes-view="calendar" aria-pressed="true">Lịch</button>
    <button type="button" class="btn btn-sm" data-showtimes-view="list" aria-pressed="false">Danh sách</button>
</div>

<section id="showtime-calendar" data-api="/api/admin/showtimes/day" data-detail-path="/admin/showtimes/detail"
         aria-label="Lịch suất chiếu theo phòng và giờ">
    <form id="showtime-calendar-filter" class="cb-toolbar" novalidate>
        <div>
            <label class="form-label" for="showtime-calendar-cinema">Rạp</label>
            <select class="form-select form-select-sm" id="showtime-calendar-cinema" name="cinema_id"></select>
        </div>
        <div>
            <label class="form-label" for="showtime-calendar-date">Ngày</label>
            <input class="form-control form-control-sm" id="showtime-calendar-date" name="date" type="date"
                   min="2000-01-01" max="2999-12-31">
        </div>
        <div class="btn-group" role="group" aria-label="Đổi ngày">
            <button type="button" class="btn btn-outline-secondary btn-sm" data-day-step="-1" aria-label="Ngày trước">
                <i class="bi bi-chevron-left" aria-hidden="true"></i></button>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-day-step="1" aria-label="Ngày sau">
                <i class="bi bi-chevron-right" aria-hidden="true"></i></button>
        </div>
        <button type="submit" class="btn btn-outline-secondary btn-sm">Xem</button>
        <p class="cb-cal-legend mb-0 ms-auto"><span class="cb-cal-swatch is-overlap" aria-hidden="true"></span>Trùng
            phòng (tính cả thời gian dọn)</p>
    </form>
    <div class="cb-list-status">
        <span class="text-muted small" id="showtime-calendar-status" role="status" aria-live="polite">Đang tải lịch…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="showtime-calendar-retry" hidden>Thử lại</button>
    </div>
    <div class="cb-cal" id="showtime-calendar-grid" hidden></div>
</section>

<div id="showtime-list-view" hidden>
<div id="admin-showtimes"
     data-view="list"
     data-page="{{ $page }}"
     data-list-api="/api/admin/showtimes"
     data-detail-path="/admin/showtimes/detail"
     data-display-timezone="{{ $display_timezone }}">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="admin-showtimes-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-showtimes-retry" hidden>Thử lại</button>
    </div>

    <div id="admin-showtimes-message" class="mb-3"></div>

    <div id="admin-showtimes-results" hidden>
        <div class="table-responsive position-relative">
            <table class="table table-hover align-middle cb-table-actions">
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

</div>

<noscript>
    <div class="alert alert-warning" role="note">Trang này cần JavaScript để tải dữ liệu suất chiếu.</div>
</noscript>

<script src="/assets/js/admin-showtimes.js" defer></script>
<script src="/assets/js/admin-showtime-calendar.js" defer></script>
@endsection
