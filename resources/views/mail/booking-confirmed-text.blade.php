{{-- Thư thuần văn bản: in nguyên dữ liệu như bản cũ, escape HTML sẽ làm hỏng tên và link. --}}Xin chào {!! $customerName !!},

Đơn đặt vé {!! $bookingCode !!} đã được xác nhận.

Phim: {!! $movieTitle !!}
Rạp và phòng: {!! $cinemaName !!} — {!! $roomCode !!}
Giờ chiếu: {!! $startsAtLocal !!}

Ghế
@foreach ($seats as $seat)
- {!! $seat['seatCode'] !!} ({!! $seat['seatType'] !!})
@endforeach
@if ($concessions !== [])

Combo
@foreach ($concessions as $line)
- {!! $line['name'] !!} × {!! $line['quantity'] !!} = {!! $line['lineTotalText'] !!}
@endforeach
@endif

Tổng cộng: {!! $totalText !!}
Xem đơn đặt vé: {!! $link !!}

{!! $appName !!}
