{{--
    Trang "Thanh toán" của quản trị — `GET /admin/payments`.

    - View KHÔNG chứa dữ liệu: `admin-payments.js` đọc/ghi qua API và ghi DOM bằng `textContent`/`createElement`.
    - Mọi thao tác đi qua form xác nhận trong drawer chi tiết (không dùng hộp thoại của trình duyệt).
    - Phần `content` không có điều kiện hay vòng lặp Blade: `tests/JavaScript/AdminPaymentsPageTest.mjs` đọc file này.
    - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
--}}
@extends('layouts.admin')

@section('title', $page_title)

@section('content')
<section id="admin-payments"
         data-list-api="/api/admin/payments"
         data-detail-api="/api/admin/payments/detail"
         data-action-api="/api/admin/"
         data-csrf-token="{{ $csrf_token }}"
         data-csrf-header="{{ $csrf_header }}">
    <div class="cb-page-head">
        <div>
            <h1 class="h4">Thanh toán cần xử lý</h1>
            <p>Hoàn tiền luôn làm tay ngoài hệ thống; trang này chỉ ghi sổ và đối soát.</p>
        </div>
    </div>

    <div class="cb-segmented" role="group" aria-label="Nhóm cần xử lý">
        <button type="button" class="btn btn-sm active" data-group="review" aria-pressed="true">
            Review mở <span class="badge">–</span>
        </button>
        <button type="button" class="btn btn-sm" data-group="manual" aria-pressed="false">
            Chờ người xử lý <span class="badge">–</span>
        </button>
        <button type="button" class="btn btn-sm" data-group="skipped" aria-pressed="false">
            Cổng không hỏi được <span class="badge">–</span>
        </button>
    </div>

    <div class="cb-list-status">
        <span class="text-muted small" id="payments-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="payments-retry" hidden>Thử lại</button>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle cb-table-actions" style="min-width: 56rem">
            <thead>
            <tr>
                <th scope="col" data-sort="text">Đơn</th>
                <th scope="col">Cổng</th>
                <th scope="col" class="text-end" data-sort="number">Cần trả</th>
                <th scope="col" class="text-end" data-sort="number">Đã thu</th>
                <th scope="col">Trạng thái</th>
                <th scope="col">Lý do review</th>
                <th scope="col" data-sort="date">Tạo lúc</th>
                <th scope="col"><span class="visually-hidden">Thao tác</span></th>
            </tr>
            </thead>
            <tbody id="payments-list"></tbody>
        </table>
    </div>
    <div class="cb-pager">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="payments-prev" disabled>Trang trước</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="payments-next" disabled>Trang sau</button>
    </div>

    <div id="payments-message" role="status" aria-live="polite" tabindex="-1" data-page-message></div>

    <section id="payment-detail" data-drawer aria-labelledby="payment-detail-title" hidden>
        <div class="cb-drawer-head">
            <h2 class="h5 text-break" id="payment-detail-title" tabindex="-1">Chi tiết</h2>
            <button type="button" class="btn-close" data-drawer-close aria-label="Đóng chi tiết thanh toán"></button>
        </div>
        <div id="payment-detail-body"></div>
        <form id="payment-action" class="cb-card cb-action-form" novalidate hidden>
            <h3 class="h6" id="payment-action-title" tabindex="-1"></h3>
            <p id="payment-action-summary" class="mb-2 text-break" aria-live="polite"></p>
            <div id="payment-action-fields" class="row g-3 mb-2"></div>
            <div id="payment-action-error" class="text-danger mb-2" role="alert"></div>
            <button type="submit" class="btn btn-primary btn-sm" id="payment-action-submit">Xác nhận</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="payment-action-cancel" data-confirm-no>Bỏ qua</button>
        </form>
    </section>

    <noscript><p>Bật JavaScript để dùng trang thanh toán.</p></noscript>
</section>
<script src="/assets/js/admin-payments.js" defer></script>
@endsection
