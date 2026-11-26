{{-- Sơ đồ ghế. `seat-map.js` đọc các id và `data-*` ở đây; `grid-column` giữ khoảng trống cột.
    Phần tử ẩn bằng `hidden` không mang class `d-*` (Bootstrap `!important` đè `[hidden]`). --}}
@extends('layouts.main')

@section('title', $page_title)

@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/">Trang chủ</a></li>
        <li class="breadcrumb-item active" aria-current="page">Chọn ghế</li>
    </ol>
</nav>

<h1 class="h3 mb-1">Chọn ghế</h1>
<p class="text-muted">
    {{ $showtime['title'] }}
    @if ($showtime['starts_at_display'] !== '')
        · {{ $showtime['starts_at_display'] }}
    @endif
</p>
<p class="text-muted">
    {{ $showtime['cinema_name'] }}
    · Phòng {{ $showtime['room_code'] }}
    @if ($showtime['format'] !== '')
        · {{ $showtime['format'] }}
    @endif
    @if ($showtime['language'] !== '')
        · {{ $showtime['language'] }}
    @endif
</p>

<div class="alert alert-info" role="note">
    Chọn ghế rồi bấm <strong>Giữ ghế</strong>. Ghế chỉ thuộc về bạn sau khi trang báo
    <strong>đang giữ</strong>; mỗi lần giữ tối đa 8 ghế trong 5 phút, đổi ghế không kéo dài thời gian.
    Chưa có bước đặt vé/thanh toán.
</div>

<div class="d-flex flex-wrap align-items-center gap-3 mb-3">
    <button type="button"
            class="btn btn-outline-primary btn-sm"
            id="seat-reload"
            data-seat-map
            data-showtime-id="{{ $showtime['id'] }}">
        Tải lại trạng thái ghế
    </button>
    <span class="text-muted small" id="seat-status">Đang tải trạng thái ghế…</span>
</div>

<div aria-live="polite" id="seat-message" class="mb-3"></div>

@if ($seat_groups === [])
    <div class="alert alert-info" role="status">
        Chưa có dữ liệu ghế cho suất này
    </div>
@else
    <ul class="list-unstyled mb-3" id="seat-selection"></ul>

    <section id="hold-panel" class="border rounded p-3 mb-4" aria-labelledby="hold-heading"
             data-showtime-id="{{ $showtime['id'] }}"
             data-hold-api="/api/holds">
        <h2 class="h6" id="hold-heading">Giữ ghế</h2>
        <p class="mb-2" id="hold-state">Bạn chưa giữ ghế nào.</p>
        <p class="mb-2 fw-semibold" id="hold-countdown" hidden></p>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-primary btn-sm" id="hold-submit">Giữ ghế đã chọn</button>
            <button type="button" class="btn btn-outline-danger btn-sm" id="hold-release" hidden>Bỏ giữ</button>
        </div>
    </section>

    <div class="seat-map">
        @foreach ($seat_groups as $group)
            <div class="seat-row">
                <span class="seat-row-label">{{ $group['row_label'] }}</span>
                <div class="seat-row-seats" role="group"
                     aria-label="Hàng ghế {{ $group['row_label'] }}">
                    @foreach ($group['seats'] as $seat)
                        @php
                        $status = (string) $seat['status'];
                        $seatId = (int) $seat['seat_id'];
                        $colIndex = (int) $seat['col_index'];
                        // Dấu chấm phân tách nghìn kiểu Việt Nam. `number_format`
                        // mặc định theo locale en_US ⇒ ra dấu phẩy (75,000), phải
                        // tự thay nếu không muốn phụ thuộc locale của server.
                        $price = str_replace(',', '.', number_format((int) $seat['price_vnd']));
                        $label = sprintf(
                            'Hàng %s, ghế %s, %s, %s đồng, %s',
                            $group['row_label'],
                            $seat['code'],
                            $seat['seat_type'],
                            $price,
                            $seat['status_label']
                        );
                        @endphp
                        <button type="button"
                                class="seat seat-status-{{ $status }}{{ $seat['selectable'] ? '' : ' seat-locked' }}"
                                style="grid-column: {{ $colIndex }};"
                                data-seat-map
                                data-seat-id="{{ $seatId }}"
                                data-status="{{ $status }}"
                                data-price="{{ $seat['price_vnd'] }}"
                                aria-pressed="false"
                                aria-label="{{ $label }}"
                                {{ $seat['selectable'] ? '' : 'disabled' }}>
                            <span class="seat-code">{{ $seat['code'] }}</span>
                        </button>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>

    <p class="text-muted small">
        Chọn bằng chuột hoặc phím <kbd>Tab</kbd> rồi <kbd>Enter</kbd>/<kbd>Space</kbd>;
        dùng các phím mũi tên để chuyển ghế. Ghế ghi
        <em>Trống</em> mới chọn được; ghế <em>bạn đang giữ</em> có thể bỏ chọn để đổi tập
        rồi bấm giữ lại.
    </p>
@endif

<link href="/assets/css/seat-map.css" rel="stylesheet">
<script src="/assets/js/seat-map.js" defer></script>
@endsection
