{{-- Form tạo suất nháp: chỉ nhúng danh mục phim đã công bố, phòng đang hoạt động và token CSRF; ghi qua API. --}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/admin/showtimes">Suất chiếu</a></li>
        <li class="breadcrumb-item active" aria-current="page">Tạo mới</li>
    </ol>
</nav>

<div class="cb-page-head">
    <div>
        <h1 class="h4">Tạo suất chiếu</h1>
        <p>Suất mới ở trạng thái nháp. Nhập giờ theo {{ $display_timezone }}.</p>
    </div>
</div>

<div id="admin-showtimes"
     data-view="create"
     data-create-api="/api/admin/showtimes"
     data-detail-path="/admin/showtimes/detail"
     data-csrf-token="{{ $csrf_token }}"
     data-csrf-header="{{ $csrf_header }}"
     data-display-timezone="{{ $display_timezone }}">
    <div id="admin-showtimes-message" class="mb-3" tabindex="-1" data-page-message></div>

    @if ($movies === [] || $rooms === [])
        <div class="alert alert-warning" role="note">
            Cần ít nhất một phim đã công bố và một phòng đang hoạt động để tạo suất chiếu.
        </div>
    @else
        <form id="admin-showtime-form" class="cb-card cb-form-page" novalidate>
            <fieldset class="cb-field-group row g-3">
            <legend>Phim và phòng</legend>
            <div class="col-md-6">
                <label for="st-movie" class="form-label">Phim</label>
                <select class="form-select" id="st-movie" name="movie_id" required>
                    <option value="">— Chọn phim —</option>
                    @foreach ($movies as $movie)
                        <option value="{{ $movie['id'] }}">
                            {{ $movie['title'] }} ({{ $movie['duration_minutes'] }} phút)
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6">
                <label for="st-room" class="form-label">Phòng</label>
                <select class="form-select" id="st-room" name="room_id" required>
                    <option value="">— Chọn phòng —</option>
                    @foreach ($rooms as $room)
                        <option value="{{ $room['id'] }}">
                            {{ $room['cinema_name'] }} · {{ $room['code'] }}
                        </option>
                    @endforeach
                </select>
            </div>
            </fieldset>
            <fieldset class="cb-field-group row g-3">
            <legend>Lịch chiếu và bán vé</legend>
            <div class="col-md-4">
                <label for="st-starts" class="form-label">Bắt đầu</label>
                <input type="datetime-local" class="form-control" id="st-starts" name="starts_at" required>
            </div>
            <div class="col-md-4">
                <label for="st-sales-open" class="form-label">Mở bán</label>
                <input type="datetime-local" class="form-control" id="st-sales-open" name="sales_open_at" required>
            </div>
            <div class="col-md-4">
                <label for="st-sales-close" class="form-label">Đóng bán</label>
                <input type="datetime-local" class="form-control" id="st-sales-close" name="sales_close_at" required>
            </div>
            <div class="col-md-4">
                <label for="st-cleanup" class="form-label">Dọn phòng (phút)</label>
                <input type="number" class="form-control" id="st-cleanup" name="cleanup_minutes" value="30" min="0" max="65535" step="1" required>
            </div>
            </fieldset>
            <fieldset class="cb-field-group row g-3">
            <legend>Định dạng</legend>
            <div class="col-md-4">
                <label for="st-format" class="form-label">Định dạng</label>
                <input type="text" class="form-control" id="st-format" name="format" value="2D" maxlength="20" required>
            </div>
            <div class="col-md-4">
                <label for="st-language" class="form-label">Ngôn ngữ</label>
                <input type="text" class="form-control" id="st-language" name="language" value="vi" maxlength="20" required>
            </div>
            </fieldset>
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary btn-sm">Tạo suất nháp</button>
                <a href="/admin/showtimes" class="btn btn-outline-secondary btn-sm">Hủy bỏ</a>
            </div>
        </form>
    @endif
</div>

<noscript>
    <div class="alert alert-warning" role="note">Trang này cần JavaScript để gửi form.</div>
</noscript>

<script src="/assets/js/admin-showtimes.js" defer></script>
@endsection
