{{-- Trang chờ chỉ đọc; trạng thái và đếm ngược do `payment-status.js` tải qua API. Phần `content` không có
    điều kiện hay vòng lặp Blade: `tests/JavaScript/PaymentStatusPageTest.mjs` đọc file này bằng cách thay
    các biểu thức in, không chạy PHP. --}}
@extends('layouts.main')

@section('title', $page_title ?? 'Cinema Booking')

@section('content')
<section id="payment-status-panel" data-status-api="/api/bookings/payment-status" data-booking-code="{{ $status['booking']['code'] }}" data-provider="{{ $provider }}" data-signed-in="{{ $signed_in }}">
    <h1 class="h2 mb-3">Trạng thái thanh toán</h1>
    <ol class="cb-steps" aria-label="Các bước đặt vé">
        <li data-step-done>Chọn ghế</li>
        <li data-step-done>Bắp nước</li>
        <li id="payment-step-pay" aria-current="step">Thanh toán</li>
        <li id="payment-step-ticket">Nhận vé</li>
    </ol>
    <p class="text-break">Đơn: <span class="cb-code">{{ $status['booking']['code'] }}</span></p>
    <p id="payment-state" class="h5" role="status" aria-live="polite">{{ $message }}</p>
    <p id="payment-countdown" aria-live="polite" hidden></p>
    <div id="payment-transfer" class="cb-transfer card mb-3" data-transfer="{{ $transfer }}" hidden>
        <div class="card-body">
            <p id="payment-transfer-hint" class="mb-3">Mở app ngân hàng, quét mã VietQR hoặc chuyển khoản đúng số tiền và nội dung bên dưới.</p>
            <div id="payment-transfer-body" class="d-flex flex-wrap gap-4 align-items-start">
                <img id="payment-transfer-qr" class="cb-transfer-qr" width="240" height="240" alt="Mã VietQR để thanh toán đơn">
                <dl class="cb-transfer-info mb-0">
                    <dt>Ngân hàng</dt>
                    <dd id="payment-transfer-bank"></dd>
                    <dt>Chủ tài khoản</dt>
                    <dd id="payment-transfer-name"></dd>
                    <dt>Số tài khoản</dt>
                    <dd><span id="payment-transfer-account" class="cb-code"></span> <button type="button" class="btn btn-sm btn-outline-light ms-2" data-copy="payment-transfer-account" aria-label="Sao chép số tài khoản">Sao chép</button></dd>
                    <dt>Số tiền</dt>
                    <dd id="payment-transfer-amount"></dd>
                    <dt>Nội dung</dt>
                    <dd><span id="payment-transfer-description" class="cb-code"></span> <button type="button" class="btn btn-sm btn-outline-light ms-2" data-copy="payment-transfer-description" aria-label="Sao chép nội dung chuyển khoản">Sao chép</button></dd>
                </dl>
            </div>
            <p class="small text-secondary mt-3 mb-0">Trang tự cập nhật khi nhận được tiền. <a id="payment-transfer-link" rel="noopener noreferrer">Mở trang thanh toán payOS</a></p>
        </div>
    </div>
    <p id="payment-review" class="alert alert-warning" role="status" hidden>Thanh toán cần đối soát</p>
    <p id="payment-error" class="text-danger" role="alert"></p>
    <button id="payment-retry" type="button" class="btn btn-primary" hidden>Thử lại</button>
    <p id="payment-ticket-note" hidden>Vé đã được gửi tới email của bạn.</p>
    <div class="d-flex flex-wrap gap-4">
        <a id="payment-ticket-link" class="btn btn-primary" hidden>Xem vé</a>
        <a id="payment-login" href="/login">Đăng nhập</a>
        <a href="/">Về trang chủ</a>
    </div>
</section>
<script src="/assets/js/payment-status.js" defer></script>
@endsection
