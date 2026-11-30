{{-- Khung trang thanh toán. `checkout.js` dựng ghế, combo, tóm tắt, đếm ngược và đơn vào các container rỗng
    bằng `textContent`/`createElement`. Phần `content` không có điều kiện hay vòng lặp Blade:
    `tests/JavaScript/CheckoutPageTest.mjs` đọc file này bằng cách thay các biểu thức in, không chạy PHP.
    `maxlength` của ô liên hệ khớp giới hạn ở `BookingService::resolveContact`. --}}
@extends('layouts.main')

@section('title', $page_title)

@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/">Trang chủ</a></li>
        <li class="breadcrumb-item active" aria-current="page">Thanh toán</li>
    </ol>
</nav>

<ol class="cb-steps" aria-label="Các bước đặt vé">
    <li>Chọn ghế</li>
    <li aria-current="step">Thanh toán</li>
    <li>Nhận vé</li>
</ol>

<h1 class="h2 mb-1">Xác nhận đặt vé</h1>
<p class="h5 mb-1">{{ $showtime['title'] }}</p>
<p class="text-muted">{{ $showtime['info_line'] }}</p>

<div aria-live="polite" id="checkout-message" class="mb-3"></div>

<section id="checkout-panel" class="row g-4 mb-4" aria-labelledby="checkout-heading"
         data-showtime-id="{{ $showtime['id'] }}"
         data-bookings-api="/api/bookings"
         data-holds-api="/api/holds"
         data-concessions-api="/api/concessions"
         data-payment-providers="{{ $payment_providers_json }}">
    <div class="col-lg-7">
        <h2 class="h5" id="checkout-heading">Đặt vé</h2>
        <p class="mb-2" id="checkout-status">Đang tải…</p>

        <div id="checkout-seats" class="mb-3"></div>

        <div id="checkout-concessions" class="mb-3"></div>

        <div id="checkout-contact" class="mb-3">
            <h3 class="h6">Thông tin liên hệ</h3>
            <p class="text-muted small">Để trống nếu dùng thông tin tài khoản đã đăng nhập.</p>
            <div class="row g-2">
                <div class="col-12 col-md-6">
                    <label class="form-label small" for="contact-name">Họ tên</label>
                    <input type="text" class="form-control" id="contact-name" maxlength="150" autocomplete="name">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small" for="contact-phone">Điện thoại</label>
                    <input type="tel" class="form-control" id="contact-phone" maxlength="20" autocomplete="tel">
                </div>
                <div class="col-12">
                    <label class="form-label small" for="contact-email">Email</label>
                    <input type="email" class="form-control" id="contact-email" maxlength="254" autocomplete="email">
                </div>
            </div>
        </div>

        <fieldset id="checkout-payment" class="mb-3" hidden>
            <legend class="h6">Chọn cổng thanh toán</legend>
            <div id="checkout-providers"></div>
        </fieldset>
    </div>

    <div class="col-lg-5">
        <div class="cb-summary">
            <p class="mb-2" id="checkout-countdown" hidden></p>

            <div id="checkout-summary" class="mb-3 fw-semibold"></div>

            <p id="checkout-payment-message" role="status" aria-live="polite"></p>

            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-primary flex-grow-1" id="checkout-submit" hidden>Đặt vé</button>
                <button type="button" class="btn btn-primary flex-grow-1" id="checkout-pay" hidden>Thanh toán</button>
                <button type="button" class="btn btn-outline-danger" id="checkout-cancel" hidden>Hủy đặt vé</button>
            </div>
        </div>
    </div>
</section>

<script src="/assets/js/checkout.js" defer></script>
@endsection
