<?php
/** Hai form cố định chỉ chứa dữ liệu đã được server ký và kiểm quyền. */
$returnUrl = '/payments/return?' . http_build_query(['provider' => 'fake', 'code' => $payment['bookingCode']]);
?>
<section id="fake-payment-panel">
    <h1>Thanh toán giả lập (dev/test)</h1>
    <p>Số tiền: <?= $this->e($payment['amountVnd']) ?> VND</p>
    <p id="fake-payment-error" role="alert" aria-live="polite"></p>
    <form method="post" action="/api/payments/fake/ipn" data-return-url="<?= $this->e($returnUrl) ?>">
        <input type="hidden" name="merchant_ref" value="<?= $this->e($fields['success']['merchant_ref']) ?>">
        <input type="hidden" name="amount_vnd" value="<?= $this->e($fields['success']['amount_vnd']) ?>">
        <input type="hidden" name="result" value="<?= $this->e($fields['success']['result']) ?>">
        <input type="hidden" name="sig" value="<?= $this->e($fields['success']['sig']) ?>">
        <button class="btn btn-primary" type="submit">Trả thành công (giả lập)</button>
    </form>
    <form method="post" action="/api/payments/fake/ipn" data-return-url="<?= $this->e($returnUrl) ?>">
        <input type="hidden" name="merchant_ref" value="<?= $this->e($fields['fail']['merchant_ref']) ?>">
        <input type="hidden" name="amount_vnd" value="<?= $this->e($fields['fail']['amount_vnd']) ?>">
        <input type="hidden" name="result" value="<?= $this->e($fields['fail']['result']) ?>">
        <input type="hidden" name="sig" value="<?= $this->e($fields['fail']['sig']) ?>">
        <button class="btn btn-outline-primary" type="submit">Trả thất bại (giả lập)</button>
    </form>
    <a href="<?= $this->e($returnUrl) ?>">Không thanh toán, quay lại đơn</a>
</section>
<script src="/assets/js/fake-payment.js" defer></script>
