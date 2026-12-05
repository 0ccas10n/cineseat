{{-- Dữ liệu danh sách đã được controller lọc theo tài khoản. --}}
@extends('layouts.main')

@section('title', __($page_title))

@section('content')
<h1 class="mb-4">{{ __('Vé của tôi') }}</h1>

@if ($bookings === [])
    <div class="cb-empty">
        <i class="bi bi-ticket-perforated" aria-hidden="true"></i>
        <p class="mb-3">{{ __('Bạn chưa có đơn đặt vé nào.') }}</p>
        <a class="btn btn-primary" href="/">{{ __('Chọn phim') }}</a>
    </div>
@else
    <ul class="cb-booking-list">
        @foreach ($bookings as $booking)
            <li class="cb-booking-card">
                <div>
                    <h2 class="cb-display">{{ $booking['movieTitle'] }}</h2>
                    <p class="mb-1">{{ __('Giờ chiếu :time', ['time' => $booking['startsAtLocal']]) }}</p>
                    <p class="mb-0 text-muted">
                        {{ __('Mã đơn') }}
                        <a class="stretched-link cb-code" href="/account/bookings/show?code={{ $booking['code'] }}"
                        >{{ substr($booking['code'], 0, 8) }}</a>
                    </p>
                </div>
                <div class="cb-booking-total">
                    <p class="mb-2"><span class="cb-status cb-status-{{ $booking['status'] }}">{{ __($booking['statusLabel']) }}</span></p>
                    <p class="mb-0 fw-semibold text-nowrap">{{ $booking['totalText'] }}</p>
                </div>
            </li>
        @endforeach
    </ul>
@endif

@if ($page > 1 || $hasNext)
    <nav class="d-flex justify-content-center gap-2" aria-label="{{ __('Phân trang đơn đặt vé') }}">
        @if ($page > 1)
            <a class="btn btn-outline-secondary" href="/account/bookings?page={{ $page - 1 }}">{{ __('Trang trước') }}</a>
        @endif
        @if ($hasNext)
            <a class="btn btn-outline-secondary" href="/account/bookings?page={{ $page + 1 }}">{{ __('Trang sau') }}</a>
        @endif
    </nav>
@endif
@endsection
