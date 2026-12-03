{{--
    Trang "Bắp nước" của quản trị — `GET /admin/concessions`. Liệt kê, tạo, sửa tên/giá/bật tắt.

    - View KHÔNG chứa dữ liệu: `admin-concessions.js` đọc/ghi qua API và ghi DOM bằng `textContent`/`createElement`.
    - Một form cho cả tạo và sửa; SKU khóa khi sửa.
    - Phần `content` chỉ có biến CSRF: `tests/JavaScript/AdminConcessionsPageTest.mjs` đọc file này.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<section id="admin-concessions"
         data-api="/api/admin/concessions"
         data-csrf-token="{{ $csrf_token }}"
         data-csrf-header="{{ $csrf_header }}">
    <div class="cb-page-head">
        <div>
            <h1 class="h4">Bắp nước</h1>
            <p>Đơn đã đặt giữ tên và giá lúc đặt; sửa ở đây chỉ ảnh hưởng đơn sau.</p>
        </div>
        <button type="button" class="btn btn-primary btn-sm" id="concession-new"
                aria-controls="concession-drawer">Thêm món</button>
    </div>

    <div class="cb-list-status">
        <span class="text-muted small" id="concession-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="concession-retry" hidden>Thử lại</button>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle cb-table-actions">
            <thead>
            <tr>
                <th scope="col">SKU</th>
                <th scope="col">Tên</th>
                <th scope="col" class="text-end">Giá</th>
                <th scope="col">Trạng thái</th>
                <th scope="col"><span class="visually-hidden">Thao tác</span></th>
            </tr>
            </thead>
            <tbody id="concession-list"></tbody>
        </table>
    </div>
    <div class="cb-pager">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="concession-prev" disabled>Trang trước</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="concession-next" disabled>Trang sau</button>
    </div>

    <div id="concession-message" role="status" aria-live="polite" tabindex="-1" data-page-message></div>

    <section id="concession-drawer" data-drawer aria-labelledby="concession-form-title" hidden>
        <div class="cb-drawer-head">
            <h2 class="h5 text-break" id="concession-form-title" tabindex="-1">Thêm món mới</h2>
        </div>
        <form id="concession-form" novalidate>
            <fieldset class="cb-field-group row g-3">
                <legend>Món</legend>
                <div class="col-12">
                    <label class="form-label" for="concession-sku">SKU (không đổi được)</label>
                    <input class="form-control" id="concession-sku" name="sku" maxlength="64" autocomplete="off">
                </div>
                <div class="col-12">
                    <label class="form-label" for="concession-name">Tên</label>
                    <input class="form-control" id="concession-name" name="name" maxlength="150" autocomplete="off">
                </div>
            </fieldset>
            <fieldset class="cb-field-group row g-3">
                <legend>Giá bán</legend>
                <div class="col-12">
                    <label class="form-label" for="concession-price">Giá (đồng, chỉ gõ chữ số)</label>
                    <input class="form-control" id="concession-price" name="price_vnd" inputmode="numeric" maxlength="8">
                </div>
                <div class="col-12" id="concession-active-row" hidden>
                    <label><input class="form-check-input" type="checkbox" id="concession-active" name="is_active">
                        Đang bán</label>
                </div>
            </fieldset>
            <div id="concession-form-error" class="text-danger mb-2" role="alert"></div>
            <div class="cb-drawer-foot">
                <button type="submit" class="btn btn-primary btn-sm" id="concession-submit" disabled>Thêm</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="concession-cancel" data-drawer-close>Đóng</button>
            </div>
        </form>
    </section>

    <noscript><p>Bật JavaScript để dùng trang bắp nước.</p></noscript>
</section>
<script src="/assets/js/admin-concessions.js" defer></script>
@endsection
