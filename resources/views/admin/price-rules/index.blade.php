{{--
    Trang "Giá vé" của quản trị — `GET /admin/price-rules`. Chỉ liệt kê, tạo, ngừng.

    - View KHÔNG chứa dữ liệu: `admin-price-rules.js` đọc/ghi qua API và ghi DOM bằng `textContent`/`createElement`.
    - Ngừng giá phải xác nhận trong trang (không dùng hộp thoại của trình duyệt).
    - Phần `content` chỉ có biến CSRF: `tests/JavaScript/AdminPriceRulesPageTest.mjs` đọc file này.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<section id="admin-price-rules"
         data-api="/api/admin/price-rules"
         data-csrf-token="{{ $csrf_token }}"
         data-csrf-header="{{ $csrf_header }}">
    <h1 class="h3 mb-2">Giá vé</h1>
    <p class="text-muted small">Giá chỉ áp cho suất chiếu publish sau khi tạo. Muốn đổi giá: ngừng giá cũ rồi tạo
        giá mới.</p>

    <div class="row g-2 mb-2">
        <div class="col-12 col-md-5">
            <label class="form-label small mb-1" for="price-cinema">Rạp</label>
            <select class="form-select" id="price-cinema"></select>
        </div>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="price-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-primary btn-sm" id="price-retry" hidden>Thử lại</button>
    </div>

    <div class="table-responsive position-relative">
        <table class="table table-sm table-hover align-middle cb-table-actions" style="min-width: 56rem">
            <thead>
            <tr>
                <th scope="col">Loại ghế</th>
                <th scope="col">Định dạng</th>
                <th scope="col" class="text-end">Giá</th>
                <th scope="col" class="text-end">Ưu tiên</th>
                <th scope="col">Hiệu lực (giờ rạp)</th>
                <th scope="col">Thứ</th>
                <th scope="col">Khung giờ</th>
                <th scope="col">Trạng thái</th>
                <th scope="col"><span class="visually-hidden">Thao tác</span></th>
            </tr>
            </thead>
            <tbody id="price-list"></tbody>
        </table>
    </div>
    <div class="d-flex justify-content-center gap-2 my-3">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="price-prev" disabled>Trang trước</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="price-next" disabled>Trang sau</button>
    </div>

    <div id="price-message" role="status" aria-live="polite" tabindex="-1"></div>

    <div id="price-confirm" class="border border-danger rounded p-3 mb-3" hidden>
        <p class="mb-2 text-break" id="price-confirm-text" tabindex="-1"></p>
        <button type="button" class="btn btn-danger" id="price-confirm-yes">Ngừng giá này</button>
        <button type="button" class="btn btn-outline-secondary" id="price-confirm-no">Bỏ qua</button>
    </div>

    <h2 class="h5">Tạo giá mới cho rạp đang chọn</h2>
    <form id="price-form" class="row g-3 cb-form-card" novalidate>
        <div class="col-12 col-md-4">
            <label class="form-label" for="price-seat-type">Loại ghế</label>
            <select class="form-select" id="price-seat-type" name="seat_type_id"></select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label" for="price-format">Định dạng</label>
            <input class="form-control" id="price-format" name="format" list="price-formats" maxlength="20">
            <datalist id="price-formats"></datalist>
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label" for="price-vnd">Giá (đồng, chỉ gõ chữ số)</label>
            <input class="form-control" id="price-vnd" name="price_vnd" inputmode="numeric" maxlength="8">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label" for="price-priority">Ưu tiên (số lớn thắng)</label>
            <input class="form-control" id="price-priority" name="priority" inputmode="numeric" maxlength="4" value="0">
        </div>
        <div class="col-12 col-md-6">
            <label class="form-label" for="price-from">Hiệu lực từ (giờ rạp, để trống là không giới hạn)</label>
            <input class="form-control" id="price-from" name="valid_from" type="datetime-local">
        </div>
        <div class="col-12 col-md-6">
            <label class="form-label" for="price-until">Hết hiệu lực trước (giờ rạp)</label>
            <input class="form-control" id="price-until" name="valid_until" type="datetime-local">
        </div>
        <fieldset class="col-12">
            <legend class="form-label fs-6">Thứ áp dụng (không chọn ngày nào là mọi ngày)</legend>
            <div id="price-weekdays" class="d-flex flex-wrap gap-3">
                <label><input class="form-check-input" type="checkbox" value="1"> Thứ 2</label>
                <label><input class="form-check-input" type="checkbox" value="2"> Thứ 3</label>
                <label><input class="form-check-input" type="checkbox" value="4"> Thứ 4</label>
                <label><input class="form-check-input" type="checkbox" value="8"> Thứ 5</label>
                <label><input class="form-check-input" type="checkbox" value="16"> Thứ 6</label>
                <label><input class="form-check-input" type="checkbox" value="32"> Thứ 7</label>
                <label><input class="form-check-input" type="checkbox" value="64"> Chủ nhật</label>
            </div>
        </fieldset>
        <div class="col-6 col-md-3">
            <label class="form-label" for="price-start">Giờ bắt đầu suất từ</label>
            <input class="form-control" id="price-start" name="local_start_time" type="time">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label" for="price-end">đến trước</label>
            <input class="form-control" id="price-end" name="local_end_time" type="time">
        </div>
        <p class="col-12 text-muted small mb-0">Để trống cả hai ô giờ là cả ngày. Giờ bắt đầu lớn hơn giờ kết thúc là
            khung qua nửa đêm.</p>
        <div class="col-12">
            <div id="price-form-error" class="text-danger mb-2" role="alert"></div>
            <button type="submit" class="btn btn-primary" id="price-submit" disabled>Tạo giá</button>
        </div>
    </form>

    <noscript><p>Bật JavaScript để dùng trang giá vé.</p></noscript>
</section>
<script src="/assets/js/admin-price-rules.js" defer></script>
@endsection
