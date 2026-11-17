<?php
/** Form fake chỉ nhận field đã ký từ server; tương tác AJAX thuộc M2d3. */
$returnUrl = '/payments/return?' . http_build_query(['provider' => 'fake', 'code' => $payment['bookingCode']]);
?>
<section>
    <h1>Thanh toán giả lập (dev/test)</h1>
    <p>Số tiền: <?= $this->e($payment['amountVnd']) ?> VND</p>
    <?php foreach ($fields as $result => $payload): ?>
        <form method="post" action="/api/payments/fake/ipn" data-return-url="<?= $this->e($returnUrl) ?>">
            <?php foreach ($payload as $name => $value): ?>
                <input type="hidden" name="<?= $this->e($name) ?>" value="<?= $this->e($value) ?>">
            <?php endforeach; ?>
            <button class="btn btn-primary" type="submit"><?= $result === 'success' ? 'Trả thành công (giả lập)' : 'Trả thất bại (giả lập)' ?></button>
        </form>
    <?php endforeach; ?>
    <a href="<?= $this->e($returnUrl) ?>">Không thanh toán, quay lại đơn</a>
</section>
