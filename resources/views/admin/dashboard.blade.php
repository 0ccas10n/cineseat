{{--
    Trang tổng quan quản trị — `GET /admin`.

    - View KHÔNG chứa dữ liệu: `admin-dashboard.js` đọc qua API và ghi DOM bằng `textContent`/`createElement`.
    - Phần `content` không có biến, điều kiện hay vòng lặp Blade: `tests/JavaScript/AdminDashboardPageTest.mjs` đọc file này.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<section id="admin-dashboard" data-api="/api/admin/dashboard">
    <h1 class="h3 mb-3">Quản trị</h1>

    <nav id="admin-menu" class="d-flex flex-wrap gap-2 mb-4" aria-label="Các trang quản trị">
        <a class="btn btn-outline-primary" href="/admin/bookings">Đơn đặt vé</a>
        <a class="btn btn-outline-primary" href="/admin/payments">Thanh toán</a>
        <a class="btn btn-outline-primary" href="/admin/movies">Phim</a>
        <a class="btn btn-outline-primary" href="/admin/rooms">Phòng</a>
        <a class="btn btn-outline-primary" href="/admin/showtimes">Suất chiếu</a>
        <a class="btn btn-outline-primary" href="/admin/price-rules">Giá vé</a>
        <a class="btn btn-outline-primary" href="/admin/concessions">Bắp nước</a>
        <a class="btn btn-outline-primary" href="/admin/audit-logs">Nhật ký</a>
        <a class="btn btn-outline-primary" href="/admin/failed-mails">Mail lỗi</a>
    </nav>

    <h2 class="h5">Số liệu theo ngày</h2>
    <form id="dashboard-filter" class="row g-2 align-items-end mb-2" novalidate>
        <div class="col-12 col-md-5">
            <label class="form-label small mb-1" for="dashboard-cinema">Rạp</label>
            <select class="form-select" id="dashboard-cinema" name="cinema_id"></select>
        </div>
        <div class="col-8 col-md-4">
            <label class="form-label small mb-1" for="dashboard-date">Ngày (giờ rạp)</label>
            <input class="form-control" id="dashboard-date" name="date" type="date" min="2000-01-01" max="2999-12-31">
        </div>
        <div class="col-4 col-md-2">
            <button type="submit" class="btn btn-primary w-100">Xem</button>
        </div>
    </form>

    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="dashboard-status" role="status" aria-live="polite">Đang tải số liệu…</span>
        <button type="button" class="btn btn-outline-primary btn-sm" id="dashboard-retry" hidden>Thử lại</button>
    </div>

    <div id="dashboard-numbers" hidden>
        <div id="dashboard-day" class="row row-cols-2 row-cols-md-5 g-2 mb-2"></div>
        <p class="text-muted small">Tiền thu tính theo lúc hệ thống ghi nhận, gồm cả khoản thu phải hoàn lại. Đã hoàn
            tính theo giờ hoàn; yêu cầu chưa hoàn xong không trừ.</p>
        <h2 class="h5 mt-3">Đang chờ xử lý (toàn hệ thống, hiện tại)</h2>
        <div id="dashboard-now" class="row row-cols-1 row-cols-md-3 g-2"></div>
    </div>

    <noscript><p>Bật JavaScript để xem số liệu.</p></noscript>
</section>
<script src="/assets/js/admin-dashboard.js" defer></script>
@endsection
