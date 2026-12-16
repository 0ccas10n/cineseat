{{-- Trang chờ chỉ đọc; trạng thái và đếm ngược do `payment-status.js` tải qua API. Phần `content` không có
    điều kiện hay vòng lặp Blade: `tests/JavaScript/PaymentStatusPageTest.mjs` đọc file này bằng cách thay
    các biểu thức in, không chạy PHP. Nút hủy luôn ẩn trong Blade; `payment-status.js` quyết định khi nào hiện. --}}
@extends('layouts.main')

@section('title', $page_title ?? 'CINEVERSE')

@section('content')
<section id="payment-status-panel" data-status-api="/api/bookings/payment-status" data-booking-code="{{ $status['booking']['code'] }}" data-provider="{{ $provider }}" data-signed-in="{{ $signed_in }}" data-showtime-id="{{ $showtime_id }}" data-csrf-token="{{ $csrf_token }}" data-cancel-api="/api/bookings/cancel">
    <h1 class="h2 mb-3">{{ __('Trạng thái thanh toán') }}</h1>
    <ol class="cb-steps" aria-label="{{ __('Các bước đặt vé') }}">
        <li data-step-done>{{ __('Chọn ghế') }}</li>
        <li data-step-done>{{ __('Bắp nước') }}</li>
        <li id="payment-step-pay" aria-current="step">{{ __('Thanh toán') }}</li>
        <li id="payment-step-ticket">{{ __('Nhận vé') }}</li>
    </ol>
    <p class="text-break">{{ __('Đơn:') }} <span class="cb-code">{{ $status['booking']['code'] }}</span></p>
    <p id="payment-state" class="h5" role="status" aria-live="polite">{{ __($message) }}</p>
    <p id="payment-countdown" aria-live="polite" hidden></p>
    <div id="payment-transfer" class="cb-transfer card mb-3" data-transfer="{{ $transfer }}" hidden>
        <div class="card-body">
            <p id="payment-transfer-hint" class="mb-3">{{ __('Mở app ngân hàng, quét mã VietQR hoặc chuyển khoản đúng số tiền và nội dung bên dưới.') }}</p>
            <div id="payment-transfer-body" class="d-flex flex-wrap gap-4 align-items-start">
                <img id="payment-transfer-qr" class="cb-transfer-qr" width="240" height="240" alt="{{ __('Mã VietQR để thanh toán đơn') }}">
                <dl class="cb-transfer-info mb-0">
                    <dt>{{ __('Ngân hàng') }}</dt>
                    <dd id="payment-transfer-bank"></dd>
                    <dt>{{ __('Chủ tài khoản') }}</dt>
                    <dd id="payment-transfer-name"></dd>
                    <dt>{{ __('Số tài khoản') }}</dt>
                    <dd><span id="payment-transfer-account" class="cb-code"></span> <button type="button" class="btn btn-sm btn-outline-light ms-2" data-copy="payment-transfer-account" aria-label="{{ __('Sao chép số tài khoản') }}">{{ __('Sao chép') }}</button></dd>
                    <dt>{{ __('Số tiền') }}</dt>
                    <dd id="payment-transfer-amount"></dd>
                    <dt>{{ __('Nội dung') }}</dt>
                    <dd><span id="payment-transfer-description" class="cb-code"></span> <button type="button" class="btn btn-sm btn-outline-light ms-2" data-copy="payment-transfer-description" aria-label="{{ __('Sao chép nội dung chuyển khoản') }}">{{ __('Sao chép') }}</button></dd>
                </dl>
            </div>
            <p class="small text-secondary mt-3 mb-0">{{ __('Trang tự cập nhật khi nhận được tiền.') }} <a id="payment-transfer-link" rel="noopener noreferrer">{{ __('Mở trang thanh toán payOS') }}</a></p>
        </div>
    </div>
    <p id="payment-review" class="alert alert-warning" role="status" hidden>{{ __('Thanh toán cần đối soát') }}</p>
    <p id="payment-error" class="text-danger" role="alert"></p>
    <button id="payment-retry" type="button" class="btn btn-primary" hidden>{{ __('Thử lại') }}</button>
    <button id="payment-cancel" type="button" class="btn btn-outline-danger mb-3" aria-controls="payment-cancel-confirm" aria-expanded="false" hidden>{{ __('Hủy đặt vé') }}</button>
    <div id="payment-cancel-confirm" class="cb-cancel-confirm mb-3" role="group" aria-labelledby="payment-cancel-question" hidden>
        <p id="payment-cancel-question" class="mb-2">{{ __('Hủy đơn này? Nếu bạn đã chuyển khoản thì đừng hủy, tiền sẽ cần đối soát. Ghế đang giữ sẽ được nhả cho người khác.') }}</p>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-danger" id="payment-cancel-yes">{{ __('Hủy đơn') }}</button>
            <button type="button" class="btn btn-outline-secondary" id="payment-cancel-no">{{ __('Giữ đơn') }}</button>
        </div>
    </div>
    <p id="payment-ticket-note" hidden>{{ __('Vé đã được gửi tới email của bạn.') }}</p>
    <div class="d-flex flex-wrap gap-4">
        <a id="payment-ticket-link" class="btn btn-primary" hidden>{{ __('Xem vé') }}</a>
        <a id="payment-login" href="/login">{{ __('Đăng nhập') }}</a>
        <a href="/">{{ __('Về trang chủ') }}</a>
    </div>
</section>
<script src="/assets/js/payment-status.js" defer></script>
@endsection
