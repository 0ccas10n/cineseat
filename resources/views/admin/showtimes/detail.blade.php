{{-- Trang chi tiết suất chiếu: khung cho xem, sửa lịch, publish và hủy qua API; chỉ nhúng id đã kiểm và token CSRF. --}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/admin/showtimes">Suất chiếu</a></li>
        <li class="breadcrumb-item active" aria-current="page">Chi tiết</li>
    </ol>
</nav>

<div class="cb-page-head">
    <div>
        <h1 class="h4">Suất chiếu #{{ $showtime_id }}</h1>
        <p>Thời gian hiển thị theo giờ {{ $display_timezone }}; giá trị UTC gốc nằm trong thuộc tính <code>datetime</code>.</p>
    </div>
</div>

<div id="admin-showtimes"
     data-view="detail"
     data-showtime-id="{{ $showtime_id }}"
     data-detail-api="/api/admin/showtimes/detail"
     data-update-api="/api/admin/showtimes/update"
     data-publish-api="/api/admin/showtimes/publish"
     data-cancel-api="/api/admin/showtimes/cancel"
     data-list-path="/admin/showtimes"
     data-csrf-token="{{ $csrf_token }}"
     data-csrf-header="{{ $csrf_header }}"
     data-display-timezone="{{ $display_timezone }}">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="admin-showtimes-status" role="status" aria-live="polite">Đang tải chi tiết…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-showtimes-retry" hidden>Thử lại</button>
    </div>

    <div id="admin-showtimes-message" class="mb-3" tabindex="-1" data-page-message></div>

    <div id="admin-showtimes-results" class="cb-card mb-3" hidden>
        <h2 class="cb-card-title" id="admin-showtimes-caption" tabindex="-1">Thông tin suất chiếu</h2>
        <dl class="row" id="admin-showtime-detail"></dl>

        {{-- `hidden` nằm ở khung ngoài: `d-flex` có `!important` sẽ đè `[hidden]` nếu đặt chung. --}}
        <div id="admin-showtime-actions" hidden>
            <div class="d-flex flex-wrap gap-2 mb-3">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-showtime-edit"
                        aria-controls="admin-showtime-form" aria-expanded="false">Sửa lịch</button>
                <button type="button" class="btn btn-primary btn-sm" id="admin-showtime-publish">Publish (mở bán)</button>
                <button type="button" class="btn btn-outline-danger btn-sm" id="admin-showtime-cancel">Hủy suất</button>
            </div>
        </div>

        <form id="admin-showtime-form" data-drawer aria-labelledby="admin-showtime-form-title" novalidate hidden>
            <div class="cb-drawer-head">
                <h3 class="h5" id="admin-showtime-form-title">Sửa lịch suất nháp</h3>
            </div>
            <fieldset class="cb-field-group row g-3">
                <legend>Lịch chiếu và bán vé</legend>
                <div class="col-12">
                    <label for="st-starts" class="form-label">Bắt đầu</label>
                    <input type="datetime-local" class="form-control" id="st-starts" name="starts_at" required>
                </div>
                <div class="col-6">
                    <label for="st-sales-open" class="form-label">Mở bán</label>
                    <input type="datetime-local" class="form-control" id="st-sales-open" name="sales_open_at" required>
                </div>
                <div class="col-6">
                    <label for="st-sales-close" class="form-label">Đóng bán</label>
                    <input type="datetime-local" class="form-control" id="st-sales-close" name="sales_close_at" required>
                </div>
                <div class="col-6">
                    <label for="st-cleanup" class="form-label">Dọn phòng (phút)</label>
                    <input type="number" class="form-control" id="st-cleanup" name="cleanup_minutes" min="0" max="65535" step="1" required>
                </div>
            </fieldset>
            <fieldset class="cb-field-group row g-3">
                <legend>Định dạng</legend>
                <div class="col-6">
                    <label for="st-format" class="form-label">Định dạng</label>
                    <input type="text" class="form-control" id="st-format" name="format" maxlength="20" required>
                </div>
                <div class="col-6">
                    <label for="st-language" class="form-label">Ngôn ngữ</label>
                    <input type="text" class="form-control" id="st-language" name="language" maxlength="20" required>
                </div>
            </fieldset>
            <div class="cb-drawer-foot">
                <button type="submit" class="btn btn-primary btn-sm">Lưu thay đổi</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-showtime-form-close" data-drawer-close>Đóng</button>
            </div>
        </form>
    </div>

    <a href="/admin/showtimes?page=1" class="btn btn-outline-secondary btn-sm">Quay lại danh sách</a>
</div>

<noscript>
    <div class="alert alert-warning" role="note">Trang này cần JavaScript để tải dữ liệu suất chiếu.</div>
</noscript>

<script src="/assets/js/admin-showtimes.js" defer></script>
@endsection
