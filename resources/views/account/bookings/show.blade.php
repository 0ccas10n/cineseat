{{-- Phản hồi chỉ nhận ảnh QR đã tạo sẵn, không truyền token thô tới view. --}}
@extends('layouts.main')

@section('title', __($page_title))

@section('local_scripts_only', '1')

@section('content')
<a href="/account/bookings">{{ __('Quay lại Vé của tôi') }}</a>
<h1 class="mt-3 mb-3">{{ __('Chi tiết đơn đặt vé') }}</h1>

<ol class="cb-steps" aria-label="{{ __('Các bước đặt vé') }}">
    <li data-step-done>{{ __('Chọn ghế') }}</li>
    <li data-step-done>{{ __('Bắp nước') }}</li>
    <li @if ($booking['status'] === 'pending_payment') aria-current="step" @else data-step-done @endif>{{ __('Thanh toán') }}</li>
    <li @if ($booking['status'] === 'confirmed') aria-current="step" @endif>{{ __('Nhận vé') }}</li>
</ol>

<dl class="row">
    <dt class="col-sm-3">{{ __('Mã đơn') }}</dt>
    <dd class="col-sm-9 text-break cb-code">{{ $booking['code'] }}</dd>
    <dt class="col-sm-3">{{ __('Trạng thái') }}</dt>
    <dd class="col-sm-9"><span class="cb-status cb-status-{{ $booking['status'] }}">{{ __($booking['statusLabel']) }}</span></dd>
    <dt class="col-sm-3">{{ __('Thời gian đặt') }}</dt>
    <dd class="col-sm-9">{{ $booking['createdAtLocal'] }}</dd>
    <dt class="col-sm-3">{{ __('Khách hàng') }}</dt>
    <dd class="col-sm-9">{{ $booking['customerName'] }}</dd>
    <dt class="col-sm-3">{{ __('Phim') }}</dt>
    <dd class="col-sm-9">{{ $booking['movieTitle'] }}</dd>
    <dt class="col-sm-3">{{ __('Rạp và phòng') }}</dt>
    <dd class="col-sm-9 d-flex flex-wrap column-gap-3"><span>{{ $booking['cinemaName'] }}</span><span>{{ __('Phòng :room', ['room' => $booking['roomCode']]) }}</span></dd>
    <dt class="col-sm-3">{{ __('Giờ chiếu') }}</dt>
    <dd class="col-sm-9">{{ $booking['startsAtLocal'] }}</dd>
</dl>

<h2 class="h4">{{ __('Ghế') }}</h2>
<ul class="list-group mb-4">
    @foreach ($booking['seats'] as $seat)
        <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
            <span class="d-flex flex-wrap column-gap-3"><span class="fw-semibold">{{ $seat['seatCode'] }}</span><span class="text-muted">{{ __($seat['seatType']) }}</span></span>
            <span>{{ $seat['priceText'] }}</span>
        </li>
    @endforeach
</ul>

@if ($booking['concessions'] !== [])
    <h2 class="h4">Combo</h2>
    <ul class="list-group mb-4">
        @foreach ($booking['concessions'] as $line)
            <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
                <span>{{ $line['name'] }} × {{ $line['quantity'] }}</span>
                <span>{{ $line['lineTotalText'] }}</span>
            </li>
        @endforeach
    </ul>
@endif

<p class="fw-bold">{{ __('Tổng cộng') }} {{ $booking['totalText'] }}</p>

@if ($booking['resumeUrl'] !== null)
    <a class="btn btn-primary" href="{{ $booking['resumeUrl'] }}">{{ __('Tiếp tục thanh toán') }}</a>
@endif

@if ($booking['tickets'] !== [])
    <h2 class="h4 mt-4">{{ __('Vé') }}</h2>
    <p>{{ __('Không chia sẻ mã QR.') }}</p>
    <div class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3">
        @foreach ($booking['tickets'] as $ticket)
            <div class="col">
                <section class="cb-ticket h-100">
                    <div class="cb-ticket-info">
                        <h3 class="h4 cb-display mb-1">{{ __('Ghế :seat', ['seat' => $ticket['seatCode']]) }}</h3>
                        <p class="mb-0">{{ __($ticket['stateLabel']) }}</p>
                    </div>
                    @if ($ticket['qrDataUri'] !== null)
                        <div class="cb-ticket-stub">
                            <img src="{{ $ticket['qrDataUri'] }}"
                                 alt="{{ __('Mã QR vé ghế :seat', ['seat' => $ticket['seatCode']]) }}"
                                 width="224" height="224" class="img-fluid cb-qr">
                        </div>
                    @elseif ($ticket['state'] !== 'void')
                        <div class="cb-ticket-stub">
                            <p class="mb-0">{{ __('Mã QR tạm thời không hiển thị được') }}</p>
                        </div>
                    @endif
                </section>
            </div>
        @endforeach
    </div>
@endif
@endsection
