{{--
    Trang "Đơn đặt vé" của quản trị — `GET /admin/bookings`. Chỉ đọc.

    - View KHÔNG chứa dữ liệu: `admin-bookings.js` đọc qua API và ghi DOM bằng `textContent`/`createElement`.
    - Phần `content` không có biến, điều kiện hay vòng lặp Blade: `tests/JavaScript/AdminBookingsPageTest.mjs` đọc file này.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<section id="admin-bookings"
         data-list-api="/api/admin/bookings"
         data-detail-api="/api/admin/bookings/detail">
    <h1 class="h3 mb-2">Đơn đặt vé</h1>

    <form id="bookings-filter" class="row g-2 align-items-end mb-3" novalidate>
        <div class="col-12 col-md-5">
            <label class="form-label small mb-1" for="bookings-q">Mã đơn hoặc email (gõ đầy đủ)</label>
            <input class="form-control" id="bookings-q" name="q" type="search" maxlength="254" autocomplete="off">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1" for="bookings-status-filter">Trạng thái</label>
            <select class="form-select" id="bookings-status-filter" name="status">
                <option value="">Tất cả</option>
                <option value="pending_payment">Chờ thanh toán</option>
                <option value="confirmed">Đã phát vé</option>
                <option value="cancelled">Đã hủy</option>
                <option value="expired">Hết hạn</option>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="bookings-showtime">Mã suất (số)</label>
            <input class="form-control" id="bookings-showtime" name="showtime_id" inputmode="numeric" maxlength="19">
        </div>
        <div class="col-12 col-md-2">
            <button type="submit" class="btn btn-primary w-100">Lọc</button>
        </div>
    </form>

    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="bookings-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-primary btn-sm" id="bookings-retry" hidden>Thử lại</button>
    </div>

    <div class="table-responsive position-relative">
        <table class="table table-sm table-hover align-middle cb-table-actions" style="min-width: 56rem">
            <thead>
            <tr>
                <th scope="col">Đơn</th>
                <th scope="col">Trạng thái</th>
                <th scope="col">Khách</th>
                <th scope="col">Suất chiếu</th>
                <th scope="col" class="text-end">Ghế</th>
                <th scope="col" class="text-end">Tổng</th>
                <th scope="col">Tạo lúc</th>
                <th scope="col"><span class="visually-hidden">Thao tác</span></th>
            </tr>
            </thead>
            <tbody id="bookings-list"></tbody>
        </table>
    </div>
    <div class="d-flex justify-content-center gap-2 my-3">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="bookings-prev" disabled>Trang trước</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="bookings-next" disabled>Trang sau</button>
    </div>

    <div id="bookings-message" role="alert"></div>

    <section id="booking-detail" aria-labelledby="booking-detail-title" hidden>
        <h2 class="h4 text-break" id="booking-detail-title" tabindex="-1">Chi tiết</h2>
        <div id="booking-detail-body"></div>
    </section>

    <noscript><p>Bật JavaScript để dùng trang đơn đặt vé.</p></noscript>
</section>
<script src="/assets/js/admin-bookings.js" defer></script>
@endsection
