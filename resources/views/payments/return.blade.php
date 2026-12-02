{{-- Trang chờ chỉ đọc; trạng thái và đếm ngược do `payment-status.js` tải qua API. Phần `content` không có
    điều kiện hay vòng lặp Blade: `tests/JavaScript/PaymentStatusPageTest.mjs` đọc file này bằng cách thay
    các biểu thức in, không chạy PHP. --}}
@extends('layouts.main')

@section('title', $page_title ?? 'Cinema Booking')

@section('content')
<section id="payment-status-panel" data-status-api="/api/bookings/payment-status" data-booking-code="{{ $status['booking']['code'] }}" data-provider="{{ $provider }}">
    <h1 class="h2 mb-3">Trạng thái thanh toán</h1>
    <ol class="cb-steps" aria-label="Các bước đặt vé">
        <li data-step-done>Chọn ghế</li>
        <li data-step-done>Bắp nước</li>
        <li aria-current="step">Thanh toán</li>
        <li>Nhận vé</li>
    </ol>
    <p class="text-break">Đơn: <span class="cb-code">{{ $status['booking']['code'] }}</span></p>
    <p id="payment-state" class="h5" role="status" aria-live="polite">{{ $message }}</p>
    <p id="payment-countdown" aria-live="polite"></p>
    <p id="payment-review" class="alert alert-warning" role="status" hidden>Thanh toán cần đối soát</p>
    <p id="payment-error" class="text-danger" role="alert"></p>
    <button id="payment-retry" type="button" class="btn btn-primary" hidden>Thử lại</button>
    <div class="d-flex flex-wrap gap-4">
        <a href="/login">Đăng nhập</a>
        <a href="/">Về trang chủ</a>
    </div>
</section>
<script src="/assets/js/payment-status.js" defer></script>
@endsection
