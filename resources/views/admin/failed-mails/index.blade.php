{{--
    Trang "Mail lỗi" của quản trị — `GET /admin/failed-mails`.

    - View KHÔNG chứa dữ liệu: `admin-failed-mails.js` đọc/ghi qua API và ghi DOM bằng `textContent`/`createElement`.
    - Gửi lại phải xác nhận trong trang (không dùng hộp thoại của trình duyệt).
    - Phần `content` chỉ có biến CSRF: `tests/JavaScript/AdminFailedMailsPageTest.mjs` đọc file này.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<section id="admin-failed-mails"
         data-api="/api/admin/failed-mails"
         data-csrf-token="{{ $csrf_token }}"
         data-csrf-header="{{ $csrf_header }}">
    <div class="cb-page-head">
        <div>
            <h1 class="h4">Mail xác nhận gửi lỗi</h1>
            <p>Sửa nguyên nhân (máy chủ mail, cấu hình) rồi mới gửi lại. Thư gửi lại giữ link cũ.</p>
        </div>
    </div>

    <div class="cb-list-status">
        <span class="text-muted small" id="mail-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="mail-retry" hidden>Thử lại</button>
    </div>

    <div id="mail-message" role="status" aria-live="polite" tabindex="-1"></div>

    <div id="mail-confirm" class="cb-confirm" role="alertdialog" aria-labelledby="mail-confirm-text" hidden>
        <p class="mb-2 text-break" id="mail-confirm-text" tabindex="-1"></p>
        <button type="button" class="btn btn-primary btn-sm" id="mail-confirm-yes">Gửi lại thư này</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="mail-confirm-no" data-confirm-no>Bỏ qua</button>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle cb-table-actions">
            <thead>
            <tr>
                <th scope="col">Đơn</th>
                <th scope="col">Lỗi lúc</th>
                <th scope="col">Lý do</th>
                <th scope="col"><span class="visually-hidden">Thao tác</span></th>
            </tr>
            </thead>
            <tbody id="mail-list"></tbody>
        </table>
    </div>
    <div class="cb-pager">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="mail-prev" disabled>Trang trước</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="mail-next" disabled>Trang sau</button>
    </div>

    <noscript><p>Bật JavaScript để dùng trang mail lỗi.</p></noscript>
</section>
<script src="/assets/js/admin-failed-mails.js" defer></script>
@endsection
