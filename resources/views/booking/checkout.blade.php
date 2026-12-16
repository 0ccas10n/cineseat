{{-- Khung trang thanh toán. `checkout.js` dựng ghế, combo, tóm tắt, đếm ngược và đơn vào các container rỗng
    bằng `textContent`/`createElement`. Phần `content` không có điều kiện hay vòng lặp Blade:
    `tests/JavaScript/CheckoutPageTest.mjs` đọc file này bằng cách thay các biểu thức in, không chạy PHP.
    `maxlength` của ô liên hệ khớp giới hạn ở `BookingService::resolveContact`.
    `checkout-cancel-confirm` hỏi lại ngay tại chỗ trước khi hủy, vì hủy là nhả ghế. --}}
@extends('layouts.main')

@section('title', __($page_title))

@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/">{{ __('Trang chủ') }}</a></li>
        <li class="breadcrumb-item active" aria-current="page">{{ __('Thanh toán') }}</li>
    </ol>
</nav>

<ol class="cb-steps" id="checkout-steps" aria-label="{{ __('Các bước đặt vé') }}">
    <li data-step="seats" data-step-done>{{ __('Chọn ghế') }}</li>
    <li data-step="concessions" aria-current="step">{{ __('Bắp nước') }}</li>
    <li data-step="payment">{{ __('Thanh toán') }}</li>
</ol>

<header class="cb-booking-head">
    <h1>{{ __('Xác nhận đặt vé') }}</h1>
    <p class="cb-booking-movie">{{ $showtime['title'] }}</p>
    <p class="text-muted mb-0">{{ $showtime['info_line'] }}</p>
</header>

<div aria-live="polite" id="checkout-message" class="mb-3"></div>

<section id="checkout-panel" class="row g-4 mb-4" aria-labelledby="checkout-heading"
         data-showtime-id="{{ $showtime['id'] }}"
         data-bookings-api="/api/bookings"
         data-holds-api="/api/holds"
         data-concessions-api="/api/concessions"
         data-payment-providers="{{ $payment_providers_json }}">
    <div class="col-lg-7 cb-checkout-main">
        <h2 class="visually-hidden" id="checkout-heading">{{ __('Đặt vé') }}</h2>
        <p class="cb-checkout-status" id="checkout-status">{{ __('Đang tải…') }}</p>

        <div class="cb-panel cb-panel-seats">
            <h3><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i> {{ __('Ghế của bạn') }}</h3>
            <div id="checkout-seats"></div>
        </div>

        <div class="cb-panel cb-panel-concessions">
            <h3><i class="bi bi-cup-straw" aria-hidden="true"></i> {{ __('Bắp nước') }}</h3>
            <div id="checkout-concessions"></div>
        </div>

        <div id="checkout-contact" class="cb-panel">
            <h3><i class="bi bi-person" aria-hidden="true"></i> {{ __('Thông tin liên hệ') }}</h3>
            <p class="text-muted small">{{ __('Để trống nếu dùng thông tin tài khoản đã đăng nhập.') }}</p>
            <div class="row g-3">
                <div class="col-12 col-md-6">
                    <label class="form-label small" for="contact-name">{{ __('Họ tên') }}</label>
                    <input type="text" class="form-control" id="contact-name" maxlength="150" autocomplete="name">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small" for="contact-phone">{{ __('Điện thoại') }}</label>
                    <input type="tel" class="form-control" id="contact-phone" maxlength="20" autocomplete="tel">
                </div>
                <div class="col-12">
                    <label class="form-label small" for="contact-email">Email</label>
                    <input type="email" class="form-control" id="contact-email" maxlength="254" autocomplete="email">
                </div>
            </div>
        </div>

        <fieldset id="checkout-payment" class="cb-panel" hidden>
            <legend><i class="bi bi-credit-card" aria-hidden="true"></i> {{ __('Chọn cổng thanh toán') }}</legend>
            <div id="checkout-providers"></div>
        </fieldset>
    </div>

    <div class="col-lg-5 cb-summary-col">
        <div class="cb-summary">
            <h3 class="cb-summary-title">{{ __('Tóm tắt') }}</h3>
            <p id="checkout-countdown" hidden></p>

            <div id="checkout-summary" class="mb-3 fw-semibold"></div>

            <p id="checkout-payment-message" role="status" aria-live="polite"></p>

            <div class="cb-summary-actions">
                <button type="button" class="btn btn-primary btn-lg" id="checkout-submit" hidden>{{ __('Đặt vé') }}</button>
                <button type="button" class="btn btn-primary btn-lg" id="checkout-pay" hidden>{{ __('Thanh toán') }}</button>
                <button type="button" class="btn btn-outline-danger" id="checkout-cancel" aria-controls="checkout-cancel-confirm" aria-expanded="false" hidden>{{ __('Hủy đặt vé') }}</button>
            </div>
            <div id="checkout-cancel-confirm" class="cb-cancel-confirm" role="group" aria-labelledby="checkout-cancel-question" hidden>
                <p id="checkout-cancel-question" class="mb-2">{{ __('Hủy đơn này? Ghế đang giữ sẽ được nhả cho người khác.') }}</p>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-danger" id="checkout-cancel-yes">{{ __('Hủy đơn') }}</button>
                    <button type="button" class="btn btn-outline-secondary" id="checkout-cancel-no">{{ __('Giữ đơn') }}</button>
                </div>
            </div>
        </div>
    </div>
</section>

<script src="/assets/js/checkout.js" defer></script>
@endsection
