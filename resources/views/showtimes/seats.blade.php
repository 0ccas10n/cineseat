{{-- Sơ đồ ghế. `seat-map.js` đọc các id và `data-*` ở đây; `grid-column` giữ khoảng trống cột.
    `data-seat-kind` (thường/VIP/đôi) chỉ để tô màu: JS ghi đè `class` của ghế nhưng không đụng thuộc tính này.
    `seat-zoom.js` phóng to/thu nhỏ bằng biến `--seat-zoom` trên `.seat-map-frame` (nút, chụm hai ngón, Ctrl + cuộn).
    Phần tử ẩn bằng `hidden` không mang class `d-*` (Bootstrap `!important` đè `[hidden]`). --}}
@extends('layouts.main')

@section('title', __($page_title))

@section('container_class', 'container-xxl')

@section('content')
@php
// Loại ghế suy từ tên loại đã chụp lúc tạo suất; tên lạ coi là ghế thường.
$seatKind = static function (string $type): string {
    $type = mb_strtolower($type);
    if (str_contains($type, 'vip')) {
        return 'vip';
    }
    return preg_match('/couple|sweet|đôi|doi/u', $type) === 1 ? 'couple' : 'standard';
};
$kindsPresent = [];
foreach ($seat_groups as $group) {
    foreach ($group['seats'] as $seat) {
        $kindsPresent[$seatKind((string) $seat['seat_type'])] = true;
    }
}
@endphp
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/">{{ __('Trang chủ') }}</a></li>
        <li class="breadcrumb-item active" aria-current="page">{{ __('Chọn ghế') }}</li>
    </ol>
</nav>

<ol class="cb-steps" aria-label="{{ __('Các bước đặt vé') }}">
    <li aria-current="step">{{ __('Chọn ghế') }}</li>
    <li>{{ __('Bắp nước') }}</li>
    <li>{{ __('Thanh toán') }}</li>
</ol>

<header class="cb-booking-head">
    <h1>{{ __('Chọn ghế') }}</h1>
    <p class="cb-booking-movie">{{ $showtime['title'] }}</p>
    <ul class="cb-chips mb-0">
        @if ($showtime['starts_at_display'] !== '')
            <li>{{ $showtime['starts_at_display'] }}</li>
        @endif
        <li>{{ $showtime['cinema_name'] }}</li>
        <li>{{ __('Phòng :room', ['room' => $showtime['room_code']]) }}</li>
        @if ($showtime['format'] !== '')
            <li>{{ $showtime['format'] }}</li>
        @endif
        @if ($showtime['language'] !== '')
            <li>{{ $showtime['language'] }}</li>
        @endif
    </ul>
</header>

<div class="seat-toolbar">
    <span class="seat-toolbar-status" id="seat-status">{{ __('Đang tải trạng thái ghế…') }}</span>
    <button type="button"
            class="btn btn-outline-secondary btn-sm"
            id="seat-reload"
            data-seat-map
            data-showtime-id="{{ $showtime['id'] }}">
        <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> {{ __('Tải lại') }}
    </button>
</div>

<div aria-live="polite" id="seat-message" class="mb-3"></div>

@if ($seat_groups === [])
    <div class="alert alert-info" role="status">
        {{ __('Chưa có dữ liệu ghế cho suất này') }}
    </div>
@else
    <a class="visually-hidden-focusable" href="#hold-panel">{{ __('Bỏ qua sơ đồ, tới phần giữ ghế') }}</a>

    <div class="seat-stage">
        <div class="seat-zoom" role="group" aria-label="{{ __('Phóng to sơ đồ ghế') }}">
            <button type="button" class="seat-zoom-btn" id="seat-zoom-out" aria-label="{{ __('Thu nhỏ sơ đồ') }}" hidden>
                <i class="bi bi-dash-lg" aria-hidden="true"></i>
            </button>
            <output class="seat-zoom-level" id="seat-zoom-level" hidden>100%</output>
            <button type="button" class="seat-zoom-btn" id="seat-zoom-in" aria-label="{{ __('Phóng to sơ đồ') }}" hidden>
                <i class="bi bi-plus-lg" aria-hidden="true"></i>
            </button>
            <button type="button" class="seat-zoom-btn" id="seat-zoom-fit" aria-label="{{ __('Vừa khung') }}" hidden>
                <i class="bi bi-arrows-angle-contract" aria-hidden="true"></i>
            </button>
        </div>

        <div class="seat-screen" aria-hidden="true"><span>{{ __('Màn hình') }}</span></div>

        {{-- Nhãn hàng đứng ngoài khung cuộn để luôn thấy; tên hàng cho trình đọc nằm ở `role="group"`. --}}
        <div class="seat-map-frame">
            <div class="seat-row-labels" aria-hidden="true">
                @foreach ($seat_groups as $group)
                    <span class="seat-row-label">{{ $group['row_label'] }}</span>
                @endforeach
            </div>
            <div class="seat-map">
                <div class="seat-map-inner">
                    @foreach ($seat_groups as $group)
                        <div class="seat-row">
                            <div class="seat-row-seats" role="group"
                                 aria-label="{{ __('Hàng ghế :row', ['row' => $group['row_label']]) }}">
                                @foreach ($group['seats'] as $seat)
                                    @php
                                    $status = (string) $seat['status'];
                                    $seatId = (int) $seat['seat_id'];
                                    $colIndex = (int) $seat['col_index'];
                                    // Dấu chấm phân tách nghìn kiểu Việt Nam, không phụ thuộc locale của server.
                                    $price = str_replace(',', '.', number_format((int) $seat['price_vnd']));
                                    $label = __('Hàng :row, ghế :seat, :type, :price đồng, :status', [
                                        'row' => $group['row_label'],
                                        'seat' => $seat['code'],
                                        'type' => __((string) $seat['seat_type']),
                                        'price' => $price,
                                        'status' => __((string) $seat['status_label']),
                                    ]);
                                    @endphp
                                    <button type="button"
                                            class="seat seat-status-{{ $status }}{{ $seat['selectable'] ? '' : ' seat-locked' }}"
                                            style="grid-column: {{ $colIndex }};"
                                            data-seat-map
                                            data-seat-id="{{ $seatId }}"
                                            data-seat-kind="{{ $seatKind((string) $seat['seat_type']) }}"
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
            </div>
            <div class="seat-row-labels" aria-hidden="true">
                @foreach ($seat_groups as $group)
                    <span class="seat-row-label">{{ $group['row_label'] }}</span>
                @endforeach
            </div>
        </div>

        <ul class="seat-legend" aria-label="{{ __('Chú thích sơ đồ ghế') }}">
            <li><span class="seat" data-seat-kind="standard" aria-hidden="true"></span> {{ __('Ghế thường') }}</li>
            @if (isset($kindsPresent['vip']))
                <li><span class="seat" data-seat-kind="vip" aria-hidden="true"></span> {{ __('Ghế VIP') }}</li>
            @endif
            @if (isset($kindsPresent['couple']))
                <li><span class="seat" data-seat-kind="couple" aria-hidden="true"></span> {{ __('Ghế đôi') }}</li>
            @endif
            <li><span class="seat seat-sample-chosen" aria-hidden="true"></span> {{ __('Đang chọn') }}</li>
            <li><span class="seat seat-mine" aria-hidden="true"></span> {{ __('Bạn đang giữ') }}</li>
            <li><span class="seat seat-status-sold" aria-hidden="true"></span> {{ __('Đã bán / không bán') }}</li>
        </ul>

        <p class="seat-help">
            {{ __('Chọn bằng chuột hoặc phím') }} <kbd>Tab</kbd> {{ __('rồi') }} <kbd>Enter</kbd>/<kbd>Space</kbd>, {{ __('phím mũi tên để chuyển ghế.') }}
            {{ __('Trên điện thoại, chụm hai ngón hoặc dùng nút') }} <i class="bi bi-plus-lg" aria-hidden="true"></i> {{ __('để phóng to,') }}
            {{ __('kéo ngang để xem hết hàng. Mỗi lần giữ tối đa 8 ghế trong 5 phút; đổi ghế không kéo dài thời gian.') }}
        </p>
    </div>

    {{-- Thanh tóm tắt dính đáy: ghế đã chọn, tổng tiền, đồng hồ giữ ghế, nút giữ ghế/tiếp tục. --}}
    <div class="seat-bar">
        <div class="seat-bar-inner">
            <ul class="seat-selection" id="seat-selection" aria-label="{{ __('Ghế đã chọn') }}"></ul>

            <section id="hold-panel" class="seat-hold-panel" aria-labelledby="hold-heading"
                     data-showtime-id="{{ $showtime['id'] }}"
                     data-hold-api="/api/holds">
                <h2 class="visually-hidden" id="hold-heading">{{ __('Giữ ghế') }}</h2>
                <div class="seat-hold-info">
                    <p id="hold-state">{{ __('Bạn chưa giữ ghế nào.') }}</p>
                    <p id="hold-countdown" hidden></p>
                </div>
                <div class="seat-bar-actions">
                    <button type="button" class="btn btn-primary" id="hold-submit">{{ __('Giữ ghế đã chọn') }}</button>
                    <button type="button" class="btn btn-outline-danger" id="hold-release" hidden>{{ __('Bỏ giữ') }}</button>
                </div>
            </section>
        </div>
    </div>
@endif

<link href="/assets/css/seat-map.css" rel="stylesheet">
<script src="/assets/js/seat-map.js" defer></script>
<script src="/assets/js/seat-zoom.js" defer></script>
@endsection
