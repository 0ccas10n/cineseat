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
    <h1 class="h3 mb-2">Nhật ký thao tác</h1>

    <form id="audit-filter" class="row g-2 align-items-end mb-3" novalidate>
        <div class="col-12 col-md-5">
            <label class="form-label small mb-1" for="audit-type">Loại đối tượng</label>
            <select class="form-select" id="audit-type" name="entity_type">
                <option value="">Tất cả</option>
                <option value="payment_transaction">Lượt thanh toán</option>
                <option value="payment_review">Review thanh toán</option>
                <option value="refund">Hoàn tiền</option>
                <option value="ticket">Vé</option>
                <option value="booking">Đơn</option>
            </select>
        </div>
        <div class="col-8 col-md-4">
            <label class="form-label small mb-1" for="audit-id">Mã số đối tượng (cần chọn loại)</label>
            <input class="form-control" id="audit-id" name="entity_id" inputmode="numeric" maxlength="19">
        </div>
        <div class="col-4 col-md-2">
            <button type="submit" class="btn btn-primary w-100">Lọc</button>
        </div>
    </form>

    <div id="audit-message" role="alert"></div>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="audit-status" role="status" aria-live="polite">Đang tải nhật ký…</span>
        <button type="button" class="btn btn-outline-primary btn-sm" id="audit-retry" hidden>Thử lại</button>
    </div>

    <ul class="list-group mb-2" id="audit-list"></ul>
    <div class="d-flex justify-content-center gap-2 my-3">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="audit-prev" disabled>Trang trước</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="audit-next" disabled>Trang sau</button>
    </div>

    <noscript><p>Bật JavaScript để xem nhật ký.</p></noscript>
</section>
<script src="/assets/js/admin-audit-logs.js" defer></script>
@endsection
