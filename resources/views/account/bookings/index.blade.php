{{-- Dữ liệu danh sách đã được controller lọc theo tài khoản. --}}
@extends('layouts.main')

@section('title', $page_title)

@section('content')
<h1 class="mb-4">Vé của tôi</h1>

@if ($bookings === [])
    <p>Bạn chưa có đơn đặt vé nào.</p>
@else
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th scope="col">Mã đơn</th>
                    <th scope="col">Phim</th>
                    <th scope="col">Giờ chiếu</th>
                    <th scope="col">Trạng thái</th>
                    <th scope="col" class="text-end">Tổng cộng</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($bookings as $booking)
                    <tr>
                        <td>
                            <a href="/account/bookings/show?code={{ $booking['code'] }}"
                            >{{ substr($booking['code'], 0, 8) }}</a>
                        </td>
                        <td>{{ $booking['movieTitle'] }}</td>
                        <td>{{ $booking['startsAtLocal'] }}</td>
                        <td>{{ $booking['statusLabel'] }}</td>
                        <td class="text-end text-nowrap">{{ $booking['totalText'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

@if ($page > 1 || $hasNext)
    <nav class="d-flex gap-2" aria-label="Phân trang đơn đặt vé">
        @if ($page > 1)
            <a class="btn btn-outline-secondary" href="/account/bookings?page={{ $page - 1 }}">Trang trước</a>
        @endif
        @if ($hasNext)
            <a class="btn btn-outline-secondary" href="/account/bookings?page={{ $page + 1 }}">Trang sau</a>
        @endif
    </nav>
@endif
@endsection
