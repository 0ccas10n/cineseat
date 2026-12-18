{{--
    Trang "Đơn đặt vé" của quản trị — `GET /admin/bookings`. Đọc, và gửi lại mail xác nhận của đơn đã thanh toán.

    - View KHÔNG chứa dữ liệu: `admin-bookings.js` đọc qua API và ghi DOM bằng `textContent`/`createElement`.
    - Phần `content` chỉ có biến CSRF, không điều kiện hay vòng lặp Blade: `tests/JavaScript/AdminBookingsPageTest.mjs` đọc file này.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<section id="admin-bookings"
         data-list-api="/api/admin/bookings"
         data-detail-api="/api/admin/bookings/detail"
         data-resend-api="/api/admin/bookings/resend-mail"
         data-csrf-token="{{ $csrf_token }}"
         data-csrf-header="{{ $csrf_header }}">
    <div class="cb-page-head">
        <div>
            <h1 class="h4">Đơn vé</h1>
            <p>Tra đơn theo mã hoặc email, xem chi tiết thanh toán và vé.</p>
        </div>
    </div>

    <form id="bookings-filter" class="cb-toolbar" novalidate>
        <div class="cb-toolbar-grow">
            <label class="form-label" for="bookings-q">Mã đơn hoặc email (gõ đầy đủ)</label>
            <input class="form-control form-control-sm" id="bookings-q" name="q" type="search" maxlength="254"
                   autocomplete="off">
        </div>
        <div>
            <label class="form-label" for="bookings-status-filter">Trạng thái</label>
            <select class="form-select form-select-sm" id="bookings-status-filter" name="status">
                <option value="">Tất cả</option>
                <option value="confirmed">Đã thanh toán</option>
                <option value="pending_payment">Chờ thanh toán</option>
                <option value="cancelled">Đã hủy</option>
                <option value="expired">Hết hạn</option>
            </select>
        </div>
        <div>
            <label class="form-label" for="bookings-showtime">Mã suất</label>
            <input class="form-control form-control-sm" id="bookings-showtime" name="showtime_id" inputmode="numeric"
                   maxlength="19" size="8">
        </div>
        <button type="submit" class="btn btn-outline-secondary btn-sm">Lọc</button>
    </form>

    <div class="cb-list-status">
        <span class="text-muted small" id="bookings-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="bookings-retry" hidden>Thử lại</button>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle cb-table-actions" style="min-width: 56rem">
            <thead>
            <tr>
                <th scope="col" data-sort="text">Đơn</th>
                <th scope="col">Trạng thái</th>
                <th scope="col">Khách</th>
                <th scope="col">Suất chiếu</th>
                <th scope="col" class="text-end" data-sort="number">Ghế</th>
                <th scope="col" class="text-end" data-sort="number">Tổng</th>
                <th scope="col" data-sort="date">Tạo lúc</th>
                <th scope="col"><span class="visually-hidden">Thao tác</span></th>
            </tr>
            </thead>
            <tbody id="bookings-list"></tbody>
        </table>
    </div>
    <div class="cb-pager">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="bookings-prev" disabled>Trang trước</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="bookings-next" disabled>Trang sau</button>
    </div>

    <div id="bookings-message" role="alert" data-page-message></div>

    <section id="booking-detail" data-drawer aria-labelledby="booking-detail-title" hidden>
        <div class="cb-drawer-head">
            <h2 class="h5 text-break" id="booking-detail-title" tabindex="-1">Chi tiết</h2>
            <button type="button" class="btn-close" data-drawer-close aria-label="Đóng chi tiết đơn"></button>
        </div>
        <div id="booking-detail-body"></div>
    </section>

    <noscript><p>Bật JavaScript để dùng trang đơn đặt vé.</p></noscript>
</section>
<script src="/assets/js/admin-bookings.js" defer></script>
@endsection
