{{-- Trang chờ chỉ đọc; trạng thái và đếm ngược do `payment-status.js` tải qua API. Phần `content` không có
    điều kiện hay vòng lặp Blade: `tests/JavaScript/PaymentStatusPageTest.mjs` đọc file này bằng cách thay
    các biểu thức in, không chạy PHP. --}}
@extends('layouts.main')

@section('title', $page_title ?? 'Cinema Booking')

@section('content')
<section id="payment-status-panel" data-status-api="/api/bookings/payment-status" data-booking-code="{{ $status['booking']['code'] }}" data-provider="{{ $provider }}">
    <h1>Trạng thái thanh toán</h1>
    <p>Đơn: {{ $status['booking']['code'] }}</p>
    <p id="payment-state" role="status" aria-live="polite">{{ $message }}</p>
    <p id="payment-countdown" aria-live="polite"></p>
    <p id="payment-review" role="status" hidden>Thanh toán cần đối soát</p>
    <p id="payment-error" role="alert"></p>
    <button id="payment-retry" type="button" class="btn btn-primary" hidden>Thử lại</button>
    <a href="/login">Đăng nhập</a> · <a href="/">Về trang chủ</a>
</section>
<script src="/assets/js/payment-status.js" defer></script>
@endsection
