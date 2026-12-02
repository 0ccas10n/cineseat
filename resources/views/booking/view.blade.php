{{-- Trang xem đơn của khách: `booking-view.js` đọc token ở fragment, gọi API rồi ghi DOM bằng textContent.
    Phần `content` không có điều kiện hay vòng lặp Blade: `tests/JavaScript/BookingViewPageTest.mjs` đọc file này
    bằng cách thay biểu thức in. --}}
@extends('layouts.main')

@section('title', $page_title)

@section('local_scripts_only', '1')

@section('content')
<section id="guest-booking"
         data-view-api="{{ $view_api }}"
         data-csrf-token="{{ $csrf_token }}"
         data-csrf-header="{{ $csrf_header }}">
    <h1 class="mb-3">Chi tiết đơn đặt vé</h1>
    <ol class="cb-steps" aria-label="Các bước đặt vé">
        <li data-step-done>Chọn ghế</li>
        <li data-step-done>Bắp nước</li>
        <li data-step-done>Thanh toán</li>
        <li aria-current="step">Nhận vé</li>
    </ol>
    <p id="guest-booking-state" role="status" aria-live="polite">Đang tải đơn đặt vé…</p>
    <p id="guest-booking-error" role="alert" class="text-danger"></p>
    <button id="guest-booking-retry" type="button" class="btn btn-outline-primary" hidden>Thử lại</button>
    <noscript><p>Bật JavaScript để mở liên kết xem đơn đặt vé.</p></noscript>

    <div id="guest-booking-detail" hidden>
        <dl class="row">
            <dt class="col-sm-3">Mã đơn</dt>
            <dd class="col-sm-9 text-break cb-code" data-booking-field="code"></dd>
            <dt class="col-sm-3">Trạng thái</dt>
            <dd class="col-sm-9"><span data-booking-field="statusLabel"></span></dd>
            <dt class="col-sm-3">Thời gian đặt</dt>
            <dd class="col-sm-9" data-booking-field="createdAtLocal"></dd>
            <dt class="col-sm-3">Khách hàng</dt>
            <dd class="col-sm-9" data-booking-field="customerName"></dd>
            <dt class="col-sm-3">Phim</dt>
            <dd class="col-sm-9" data-booking-field="movieTitle"></dd>
            <dt class="col-sm-3">Rạp và phòng</dt>
            <dd class="col-sm-9" data-booking-field="venue"></dd>
            <dt class="col-sm-3">Giờ chiếu</dt>
            <dd class="col-sm-9" data-booking-field="startsAtLocal"></dd>
        </dl>
        <h2 class="h4">Ghế</h2>
        <ul id="guest-booking-seats" class="list-group mb-4"></ul>
        <section id="guest-booking-concession-section" hidden>
            <h2 class="h4">Combo</h2>
            <ul id="guest-booking-concessions" class="list-group mb-4"></ul>
        </section>
        <p class="fw-bold">Tổng cộng <span data-booking-field="totalText"></span></p>
        <section id="guest-booking-ticket-section" hidden>
            <h2 class="h4">Vé</h2>
            <p>Không chia sẻ mã QR.</p>
            <ul id="guest-booking-tickets" class="list-unstyled row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3"></ul>
        </section>
    </div>
</section>
<script src="/assets/js/booking-view.js" defer></script>
@endsection
