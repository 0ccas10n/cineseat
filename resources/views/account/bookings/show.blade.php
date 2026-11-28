{{-- Phản hồi chỉ nhận ảnh QR đã tạo sẵn, không truyền token thô tới view. --}}
@extends('layouts.main')

@section('title', $page_title)

@section('content')
<a href="/account/bookings">Quay lại Vé của tôi</a>
<h1 class="mt-3 mb-4">Chi tiết đơn đặt vé</h1>

<dl class="row">
    <dt class="col-sm-3">Mã đơn</dt>
    <dd class="col-sm-9 text-break">{{ $booking['code'] }}</dd>
    <dt class="col-sm-3">Trạng thái</dt>
    <dd class="col-sm-9">{{ $booking['statusLabel'] }}</dd>
    <dt class="col-sm-3">Thời gian đặt</dt>
    <dd class="col-sm-9">{{ $booking['createdAtLocal'] }}</dd>
    <dt class="col-sm-3">Khách hàng</dt>
    <dd class="col-sm-9">{{ $booking['customerName'] }}</dd>
    <dt class="col-sm-3">Phim</dt>
    <dd class="col-sm-9">{{ $booking['movieTitle'] }}</dd>
    <dt class="col-sm-3">Rạp và phòng</dt>
    <dd class="col-sm-9">{{ $booking['cinemaName'] }} · {{ $booking['roomCode'] }}</dd>
    <dt class="col-sm-3">Giờ chiếu</dt>
    <dd class="col-sm-9">{{ $booking['startsAtLocal'] }}</dd>
</dl>

<h2 class="h4">Ghế</h2>
<ul class="list-group mb-4">
    @foreach ($booking['seats'] as $seat)
        <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
            <span>{{ $seat['seatCode'] }} · {{ $seat['seatType'] }}</span>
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
                <section class="card h-100">
                    <div class="card-body">
                        <h3 class="h5">Ghế {{ $ticket['seatCode'] }}</h3>
                        <p>{{ $ticket['stateLabel'] }}</p>
                        @if ($ticket['qrDataUri'] !== null)
                            <img src="{{ $ticket['qrDataUri'] }}"
                                 alt="Mã QR vé ghế {{ $ticket['seatCode'] }}"
                                 width="200" height="200" class="img-fluid">
                        @elseif ($ticket['state'] !== 'void')
                            <p>Mã QR tạm thời không hiển thị được</p>
                        @endif
                    </div>
                </section>
            </div>
        @endforeach
    </div>
@endif
@endsection
