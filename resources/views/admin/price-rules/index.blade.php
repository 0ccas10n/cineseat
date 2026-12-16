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
    <div class="cb-page-head">
        <div>
            <h1 class="h4">Giá vé</h1>
            <p>Giá chỉ áp cho suất chiếu publish sau khi tạo. Muốn đổi giá: ngừng giá cũ rồi tạo giá mới.</p>
        </div>
        <button type="button" class="btn btn-primary btn-sm" id="price-new" aria-controls="price-drawer">Tạo giá</button>
    </div>

    <div class="cb-toolbar">
        <div>
            <label class="form-label" for="price-cinema">Rạp</label>
            <select class="form-select form-select-sm" id="price-cinema"></select>
        </div>
    </div>
    <div class="cb-list-status">
        <span class="text-muted small" id="price-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="price-retry" hidden>Thử lại</button>
    </div>

    <div id="price-confirm" class="cb-confirm" role="alertdialog" aria-labelledby="price-confirm-text" hidden>
        <p class="mb-2 text-break" id="price-confirm-text" tabindex="-1"></p>
        <button type="button" class="btn btn-danger btn-sm" id="price-confirm-yes">Ngừng giá này</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="price-confirm-no" data-confirm-no>Bỏ qua</button>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle cb-table-actions" style="min-width: 56rem">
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
    <div class="cb-pager">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="price-prev" disabled>Trang trước</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="price-next" disabled>Trang sau</button>
    </div>

    <div id="price-message" role="status" aria-live="polite" tabindex="-1" data-page-message></div>

    <section id="price-drawer" data-drawer aria-labelledby="price-drawer-title" hidden>
        <div class="cb-drawer-head">
            <h2 class="h5" id="price-drawer-title" tabindex="-1">Tạo giá mới cho rạp đang chọn</h2>
        </div>
        <form id="price-form" novalidate>
            <fieldset class="cb-field-group row g-3">
                <legend>Áp dụng cho</legend>
                <div class="col-7">
                    <label class="form-label" for="price-seat-type">Loại ghế</label>
                    <select class="form-select" id="price-seat-type" name="seat_type_id"></select>
                </div>
                <div class="col-5">
                    <label class="form-label" for="price-format">Định dạng</label>
                    <input class="form-control" id="price-format" name="format" list="price-formats" maxlength="20">
                    <datalist id="price-formats"></datalist>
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
                <div class="col-6">
                    <label class="form-label" for="price-start">Giờ bắt đầu suất từ</label>
                    <input class="form-control" id="price-start" name="local_start_time" type="time">
                </div>
                <div class="col-6">
                    <label class="form-label" for="price-end">đến trước</label>
                    <input class="form-control" id="price-end" name="local_end_time" type="time">
                </div>
                <p class="col-12 text-muted small mb-0">Để trống cả hai ô giờ là cả ngày. Giờ bắt đầu lớn hơn giờ kết
                    thúc là khung qua nửa đêm.</p>
            </fieldset>
            <fieldset class="cb-field-group row g-3">
                <legend>Giá và ưu tiên</legend>
                <div class="col-7">
                    <label class="form-label" for="price-vnd">Giá (đồng, chỉ gõ chữ số)</label>
                    <input class="form-control" id="price-vnd" name="price_vnd" inputmode="numeric" maxlength="8">
                </div>
                <div class="col-5">
                    <label class="form-label" for="price-priority">Ưu tiên (số lớn thắng)</label>
                    <input class="form-control" id="price-priority" name="priority" inputmode="numeric" maxlength="4" value="0">
                </div>
            </fieldset>
            <fieldset class="cb-field-group row g-3">
                <legend>Thời gian hiệu lực</legend>
                <div class="col-12">
                    <label class="form-label" for="price-from">Hiệu lực từ (giờ rạp, để trống là không giới hạn)</label>
                    <input class="form-control" id="price-from" name="valid_from" type="datetime-local">
                </div>
                <div class="col-12">
                    <label class="form-label" for="price-until">Hết hiệu lực trước (giờ rạp)</label>
                    <input class="form-control" id="price-until" name="valid_until" type="datetime-local">
                </div>
            </fieldset>
            <div id="price-form-error" class="text-danger mb-2" role="alert"></div>
            <div class="cb-drawer-foot">
                <button type="submit" class="btn btn-primary btn-sm" id="price-submit" disabled>Tạo giá</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="price-form-close" data-drawer-close>Đóng</button>
            </div>
        </form>
    </section>

    <noscript><p>Bật JavaScript để dùng trang giá vé.</p></noscript>
</section>
<script src="/assets/js/admin-price-rules.js" defer></script>
@endsection
