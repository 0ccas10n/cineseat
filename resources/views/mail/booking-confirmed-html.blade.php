<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <title>Xác nhận đặt vé</title>
</head>
<body>
    <p>Xin chào {{ $customerName }},</p>
    <p>Đơn đặt vé <strong>{{ $bookingCode }}</strong> đã được xác nhận.</p>
    <dl>
        <dt>Phim</dt>
        <dd>{{ $movieTitle }}</dd>
        <dt>Rạp và phòng</dt>
        <dd>{{ $cinemaName }} — {{ $roomCode }}</dd>
        <dt>Giờ chiếu</dt>
        <dd>{{ $startsAtLocal }}</dd>
    </dl>
    <p>Ghế</p>
    <ul>
        @foreach ($seats as $seat)
            <li>{{ $seat['seatCode'] }} ({{ $seat['seatType'] }})</li>
        @endforeach
    </ul>
    @if ($concessions !== [])
        <p>Combo</p>
        <ul>
            @foreach ($concessions as $line)
                <li>{{ $line['name'] }} × {{ $line['quantity'] }} = {{ $line['lineTotalText'] }}</li>
            @endforeach
        </ul>
    @endif
    <p>Tổng cộng <strong>{{ $totalText }}</strong></p>
    <p><a href="{{ $link }}">Xem đơn đặt vé</a></p>
    <p>{{ $appName }}</p>
</body>
</html>
