<?php
/** Khung kết quả chỉ đọc từ DB; polling được bổ sung ở M2d3. */
?>
<section id="payment-status-panel" data-status-api="/api/bookings/payment-status" data-booking-code="<?= $this->e($status['booking']['code']) ?>" data-provider="<?= $this->e($provider) ?>">
    <h1>Trạng thái thanh toán</h1>
    <p>Đơn: <?= $this->e($status['booking']['code']) ?></p>
    <p role="status" aria-live="polite"><?= $this->e($status['booking']['status']) ?></p>
    <?php if ($status['requires_review']): ?><p>Thanh toán cần đối soát.</p><?php endif; ?>
</section>
