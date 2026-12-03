{{--
    Trang "Nhật ký" của quản trị — `GET /admin/audit-logs`. Chỉ đọc.

    - View KHÔNG chứa dữ liệu: `admin-audit-logs.js` đọc qua API và ghi DOM bằng `textContent`/`createElement`.
    - Phần `content` không có biến, điều kiện hay vòng lặp Blade: `tests/JavaScript/AdminAuditLogsPageTest.mjs` đọc file này.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<section id="admin-audit-logs" data-api="/api/admin/audit-logs">
    <div class="cb-page-head">
        <div>
            <h1 class="h4">Nhật ký thao tác</h1>
            <p>Ai đã làm gì với thanh toán, hoàn tiền, vé và đơn.</p>
        </div>
    </div>

    <form id="audit-filter" class="cb-toolbar" novalidate>
        <div>
            <label class="form-label" for="audit-type">Loại đối tượng</label>
            <select class="form-select form-select-sm" id="audit-type" name="entity_type">
                <option value="">Tất cả</option>
                <option value="payment_transaction">Lượt thanh toán</option>
                <option value="payment_review">Review thanh toán</option>
                <option value="refund">Hoàn tiền</option>
                <option value="ticket">Vé</option>
                <option value="booking">Đơn</option>
            </select>
        </div>
        <div>
            <label class="form-label" for="audit-id">Mã số đối tượng (cần chọn loại)</label>
            <input class="form-control form-control-sm" id="audit-id" name="entity_id" inputmode="numeric" maxlength="19">
        </div>
        <button type="submit" class="btn btn-outline-secondary btn-sm">Lọc</button>
    </form>

    <div id="audit-message" role="alert"></div>
    <div class="cb-list-status">
        <span class="text-muted small" id="audit-status" role="status" aria-live="polite">Đang tải nhật ký…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="audit-retry" hidden>Thử lại</button>
    </div>

    <ul class="list-group mb-2" id="audit-list"></ul>
    <div class="cb-pager">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="audit-prev" disabled>Trang trước</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="audit-next" disabled>Trang sau</button>
    </div>

    <noscript><p>Bật JavaScript để xem nhật ký.</p></noscript>
</section>
<script src="/assets/js/admin-audit-logs.js" defer></script>
@endsection
