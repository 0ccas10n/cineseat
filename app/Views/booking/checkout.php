<?php

declare(strict_types=1);

/**
 * View khung trang thanh toán (Task 8.3, M1c) — `GET /checkout?showtime_id=N`.
 *
 * Quy tắc:
 * - View KHÔNG chứa cấu trúc điều kiện/lặp PHP nào trong phần dưới breadcrumb/h1: chỉ
 *   biểu thức escape ngắn cho `title`/`info_line`/`id` (Controller đã gộp sẵn các mảnh
 *   điều kiện thành chuỗi). `tests/JavaScript/CheckoutPageTest.mjs` đọc file này bằng
 *   regex thay thế các biểu thức đó, KHÔNG chạy PHP.
 * - Mọi nội dung động (ghế đang giữ, combo, tóm tắt, đếm ngược, trạng thái đơn)
 *   do `checkout.js` dựng vào các container rỗng dưới đây bằng `textContent`/
 *   `createElement` — view không biết trước hold/booking nào.
 * - Input liên hệ để trống mặc định; `maxlength` khớp giới hạn server
 *   (`name` 150, `email` 254, `phone` 20 — `BookingService::resolveContact`).
 *
 * @var array{id:int,title:string,info_line:string} $showtime
 */
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/">Trang chủ</a></li>
        <li class="breadcrumb-item active" aria-current="page">Thanh toán</li>
    </ol>
</nav>

<h1 class="h3 mb-1">Xác nhận đặt vé</h1>
<p class="text-muted"><?= $this->escape($showtime['title']) ?></p>
<p class="text-muted"><?= $this->escape($showtime['info_line']) ?></p>

<div aria-live="polite" id="checkout-message" class="mb-3"></div>

<section id="checkout-panel" class="border rounded p-3 mb-4" aria-labelledby="checkout-heading"
         data-showtime-id="<?= $this->escape($showtime['id']) ?>"
         data-bookings-api="/api/bookings"
         data-holds-api="/api/holds"
         data-concessions-api="/api/concessions"
         data-payment-providers="<?= $this->escape($payment_providers_json) ?>">
    <h2 class="h6" id="checkout-heading">Đặt vé</h2>
    <p class="mb-2" id="checkout-status">Đang tải…</p>
    <p class="mb-2 fw-semibold" id="checkout-countdown" hidden></p>

    <div id="checkout-seats" class="mb-3"></div>

    <div id="checkout-concessions" class="mb-3"></div>

    <div id="checkout-contact" class="mb-3">
        <h3 class="h6">Thông tin liên hệ</h3>
        <p class="text-muted small">Để trống nếu dùng thông tin tài khoản đã đăng nhập.</p>
        <div class="row g-2">
            <div class="col-12 col-md-4">
                <label class="form-label small" for="contact-name">Họ tên</label>
                <input type="text" class="form-control form-control-sm" id="contact-name" maxlength="150">
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label small" for="contact-email">Email</label>
                <input type="email" class="form-control form-control-sm" id="contact-email" maxlength="254">
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label small" for="contact-phone">Điện thoại</label>
                <input type="tel" class="form-control form-control-sm" id="contact-phone" maxlength="20">
            </div>
        </div>
    </div>

    <div id="checkout-summary" class="mb-3 fw-semibold"></div>

    <fieldset id="checkout-payment" class="mb-3" hidden>
        <legend class="h6">Chọn cổng thanh toán</legend>
        <div id="checkout-providers"></div>
    </fieldset>
    <p id="checkout-payment-message" role="status" aria-live="polite"></p>

    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-primary btn-sm" id="checkout-submit" hidden>Đặt vé</button>
        <button type="button" class="btn btn-success btn-sm" id="checkout-pay" hidden>Thanh toán</button>
        <button type="button" class="btn btn-outline-danger btn-sm" id="checkout-cancel" hidden>Hủy đặt vé</button>
    </div>
</section>

<script src="/assets/js/checkout.js" defer></script>
