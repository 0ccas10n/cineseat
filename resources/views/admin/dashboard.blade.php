{{--
    Trang tổng quan quản trị — `GET /admin`.

    - View KHÔNG chứa dữ liệu: `admin-dashboard.js` đọc qua API và ghi DOM bằng `textContent`/`createElement`.
    - Phần `content` không có biến, điều kiện hay vòng lặp Blade: `tests/JavaScript/AdminDashboardPageTest.mjs` đọc file này.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
    - Menu các trang nằm ở sidebar của layout, trang này không lặp lại.
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<section id="admin-dashboard" data-api="/api/admin/dashboard" data-recent-api="/api/admin/bookings?per_page=8">
    <div class="cb-page-head">
        <div>
            <h1 class="h4">Tổng quan</h1>
            <p>Số liệu trong một ngày theo giờ của rạp.</p>
        </div>
        <form id="dashboard-filter" class="cb-toolbar mb-0" novalidate>
            <div>
                <label class="form-label" for="dashboard-cinema">Rạp</label>
                <select class="form-select form-select-sm" id="dashboard-cinema" name="cinema_id"></select>
            </div>
            <div>
                <label class="form-label" for="dashboard-date">Ngày</label>
                <input class="form-control form-control-sm" id="dashboard-date" name="date" type="date"
                       min="2000-01-01" max="2999-12-31">
            </div>
            <button type="submit" class="btn btn-outline-secondary btn-sm">Xem</button>
        </form>
    </div>

    <div class="cb-dashboard-status">
        <span class="text-muted small" id="dashboard-status" role="status" aria-live="polite">Đang tải số liệu…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="dashboard-retry" hidden>Thử lại</button>
    </div>

    <div id="dashboard-numbers" hidden>
        <div id="dashboard-kpis" class="cb-kpis"></div>

        <div class="cb-dashboard-grid">
            <div class="cb-card">
                <div class="cb-card-head">
                    <h2 class="cb-card-title">Doanh thu 7 ngày</h2>
                    <span class="cb-card-note" id="dashboard-trend-total"></span>
                </div>
                <svg id="dashboard-trend" class="cb-trend" viewBox="0 0 700 220" role="img"
                     aria-labelledby="dashboard-trend-label" preserveAspectRatio="none"></svg>
                <p class="visually-hidden" id="dashboard-trend-label"></p>
                <p class="cb-card-note mb-0">Doanh thu thuần: tiền thu theo lúc hệ thống ghi nhận, trừ tiền đã hoàn
                    theo giờ hoàn. Yêu cầu hoàn chưa xong không trừ.</p>
            </div>
            <div class="cb-card">
                <h2 class="cb-card-title">Cần xử lý</h2>
                <p class="cb-card-note">Toàn hệ thống, tại thời điểm tải trang.</p>
                <div id="dashboard-now" class="cb-now"></div>
            </div>
        </div>
    </div>

    <div class="cb-card cb-card-flush">
        <div class="cb-card-head">
            <h2 class="cb-card-title">Đơn vé gần đây</h2>
            <a class="small" href="/admin/bookings">Xem tất cả</a>
        </div>
        <p class="text-muted small px-3" id="dashboard-recent-status" role="status" aria-live="polite">Đang tải đơn…</p>
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th scope="col">Mã đơn</th>
                        <th scope="col">Khách</th>
                        <th scope="col">Suất chiếu</th>
                        <th scope="col" class="text-end">Tổng tiền</th>
                        <th scope="col">Trạng thái</th>
                        <th scope="col">Tạo lúc</th>
                    </tr>
                </thead>
                <tbody id="dashboard-recent"></tbody>
            </table>
        </div>
    </div>

    <noscript><p>Bật JavaScript để xem số liệu.</p></noscript>
</section>
<script src="/assets/js/admin-dashboard.js" defer></script>
@endsection
