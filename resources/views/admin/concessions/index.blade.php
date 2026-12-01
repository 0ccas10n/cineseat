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
    <h1 class="h3 mb-2">Bắp nước</h1>
    <p class="text-muted small">Đơn đã đặt giữ tên và giá lúc đặt; sửa ở đây chỉ ảnh hưởng đơn sau.</p>

    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="concession-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-primary btn-sm" id="concession-retry" hidden>Thử lại</button>
    </div>

    <div class="table-responsive position-relative">
        <table class="table table-sm table-hover align-middle cb-table-actions">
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
    <div class="d-flex justify-content-center gap-2 my-3">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="concession-prev" disabled>Trang trước</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="concession-next" disabled>Trang sau</button>
    </div>

    <div id="concession-message" role="status" aria-live="polite" tabindex="-1"></div>

    <h2 class="h5 text-break" id="concession-form-title" tabindex="-1">Thêm món mới</h2>
    <form id="concession-form" class="row g-3 cb-form-card" novalidate>
        <div class="col-12 col-md-3">
            <label class="form-label" for="concession-sku">SKU (không đổi được)</label>
            <input class="form-control" id="concession-sku" name="sku" maxlength="64" autocomplete="off">
        </div>
        <div class="col-12 col-md-5">
            <label class="form-label" for="concession-name">Tên</label>
            <input class="form-control" id="concession-name" name="name" maxlength="150" autocomplete="off">
        </div>
        <div class="col-12 col-md-4">
            <label class="form-label" for="concession-price">Giá (đồng, chỉ gõ chữ số)</label>
            <input class="form-control" id="concession-price" name="price_vnd" inputmode="numeric" maxlength="8">
        </div>
        <div class="col-12" id="concession-active-row" hidden>
            <label><input class="form-check-input" type="checkbox" id="concession-active" name="is_active">
                Đang bán</label>
        </div>
        <div class="col-12">
            <div id="concession-form-error" class="text-danger mb-2" role="alert"></div>
            <button type="submit" class="btn btn-primary" id="concession-submit" disabled>Thêm</button>
            <button type="button" class="btn btn-outline-secondary" id="concession-cancel" hidden>Bỏ sửa</button>
        </div>
    </form>

    <noscript><p>Bật JavaScript để dùng trang bắp nước.</p></noscript>
</section>
<script src="/assets/js/admin-concessions.js" defer></script>
@endsection
