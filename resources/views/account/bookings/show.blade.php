{{-- Phản hồi chỉ nhận ảnh QR đã tạo sẵn, không truyền token thô tới view. --}}
@extends('layouts.main')

@section('title', $page_title)

@section('local_scripts_only', '1')

@section('content')
<a href="/account/bookings">Quay lại Vé của tôi</a>
<h1 class="mt-3 mb-3">Chi tiết đơn đặt vé</h1>

<ol class="cb-steps" aria-label="Các bước đặt vé">
    <li data-step-done>Chọn ghế</li>
    <li data-step-done>Bắp nước</li>
    <li @if ($booking['status'] === 'pending_payment') aria-current="step" @else data-step-done @endif>Thanh toán</li>
    <li @if ($booking['status'] === 'confirmed') aria-current="step" @endif>Nhận vé</li>
</ol>

<dl class="row">
    <dt class="col-sm-3">Mã đơn</dt>
    <dd class="col-sm-9 text-break cb-code">{{ $booking['code'] }}</dd>
    <dt class="col-sm-3">Trạng thái</dt>
    <dd class="col-sm-9"><span class="cb-status cb-status-{{ $booking['status'] }}">{{ $booking['statusLabel'] }}</span></dd>
    <dt class="col-sm-3">Thời gian đặt</dt>
    <dd class="col-sm-9">{{ $booking['createdAtLocal'] }}</dd>
    <dt class="col-sm-3">Khách hàng</dt>
    <dd class="col-sm-9">{{ $booking['customerName'] }}</dd>
    <dt class="col-sm-3">Phim</dt>
    <dd class="col-sm-9">{{ $booking['movieTitle'] }}</dd>
    <dt class="col-sm-3">Rạp và phòng</dt>
    <dd class="col-sm-9 d-flex flex-wrap column-gap-3"><span>{{ $booking['cinemaName'] }}</span><span>Phòng {{ $booking['roomCode'] }}</span></dd>
    <dt class="col-sm-3">Giờ chiếu</dt>
    <dd class="col-sm-9">{{ $booking['startsAtLocal'] }}</dd>
</dl>

<h2 class="h4">Ghế</h2>
<ul class="list-group mb-4">
    @foreach ($booking['seats'] as $seat)
        <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
            <span class="d-flex flex-wrap column-gap-3"><span class="fw-semibold">{{ $seat['seatCode'] }}</span><span class="text-muted">{{ $seat['seatType'] }}</span></span>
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

<p class="fw-bold">Tổng cộng {{ $booking['totalText'] }}</p>

@if ($booking['tickets'] !== [])
    <h2 class="h4 mt-4">Vé</h2>
    <p>Không chia sẻ mã QR.</p>
    <div class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3">
        @foreach ($booking['tickets'] as $ticket)
            <div class="col">
                <section class="cb-ticket h-100">
                    <div class="cb-ticket-info">
                        <h3 class="h4 cb-display mb-1">Ghế {{ $ticket['seatCode'] }}</h3>
                        <p class="mb-0">{{ $ticket['stateLabel'] }}</p>
                    </div>
                    @if ($ticket['qrDataUri'] !== null)
                        <div class="cb-ticket-stub">
                            <img src="{{ $ticket['qrDataUri'] }}"
                                 alt="Mã QR vé ghế {{ $ticket['seatCode'] }}"
                                 width="224" height="224" class="img-fluid cb-qr">
                        </div>
                    @elseif ($ticket['state'] !== 'void')
                        <div class="cb-ticket-stub">
                            <p class="mb-0">Mã QR tạm thời không hiển thị được</p>
                        </div>
                    @endif
                </section>
            </div>
        @endforeach
    </div>
@endif
@endsection
