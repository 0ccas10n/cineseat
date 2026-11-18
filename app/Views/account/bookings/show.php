<?php
// Phản hồi chỉ nhận ảnh QR đã tạo sẵn, không truyền token thô tới view.
?>
<a href="/account/bookings">Quay lại Vé của tôi</a>
<h1 class="mt-3 mb-4">Chi tiết đơn đặt vé</h1>

<dl class="row">
    <dt class="col-sm-3">Mã đơn</dt>
    <dd class="col-sm-9 text-break"><?= $this->e($booking['code']) ?></dd>
    <dt class="col-sm-3">Trạng thái</dt>
    <dd class="col-sm-9"><?= $this->e($booking['statusLabel']) ?></dd>
    <dt class="col-sm-3">Thời gian đặt</dt>
    <dd class="col-sm-9"><?= $this->e($booking['createdAtLocal']) ?></dd>
    <dt class="col-sm-3">Khách hàng</dt>
    <dd class="col-sm-9"><?= $this->e($booking['customerName']) ?></dd>
    <dt class="col-sm-3">Phim</dt>
    <dd class="col-sm-9"><?= $this->e($booking['movieTitle']) ?></dd>
    <dt class="col-sm-3">Rạp và phòng</dt>
    <dd class="col-sm-9"><?= $this->e($booking['cinemaName']) ?> · <?= $this->e($booking['roomCode']) ?></dd>
    <dt class="col-sm-3">Giờ chiếu</dt>
    <dd class="col-sm-9"><?= $this->e($booking['startsAtLocal']) ?></dd>
</dl>

<h2 class="h4">Ghế</h2>
<ul class="list-group mb-4">
    <?php foreach ($booking['seats'] as $seat): ?>
        <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
            <span><?= $this->e($seat['seatCode']) ?> · <?= $this->e($seat['seatType']) ?></span>
            <span><?= $this->e($seat['priceText']) ?></span>
        </li>
    <?php endforeach; ?>
</ul>

<?php if ($booking['concessions'] !== []): ?>
    <h2 class="h4">Combo</h2>
    <ul class="list-group mb-4">
        <?php foreach ($booking['concessions'] as $line): ?>
            <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
                <span><?= $this->e($line['name']) ?> × <?= $this->e($line['quantity']) ?></span>
                <span><?= $this->e($line['lineTotalText']) ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<p class="fw-bold">Tổng cộng <?= $this->e($booking['totalText']) ?></p>

<?php if ($booking['tickets'] !== []): ?>
    <h2 class="h4 mt-4">Vé</h2>
    <p>Không chia sẻ mã QR.</p>
    <div class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3">
        <?php foreach ($booking['tickets'] as $ticket): ?>
            <div class="col">
                <section class="card h-100">
                    <div class="card-body">
                        <h3 class="h5">Ghế <?= $this->e($ticket['seatCode']) ?></h3>
                        <p><?= $this->e($ticket['stateLabel']) ?></p>
                        <?php if ($ticket['qrDataUri'] !== null): ?>
                            <img src="<?= $this->e($ticket['qrDataUri']) ?>"
                                 alt="Mã QR vé ghế <?= $this->e($ticket['seatCode']) ?>"
                                 width="200" height="200" class="img-fluid">
                        <?php elseif ($ticket['state'] !== 'void'): ?>
                            <p>Mã QR tạm thời không hiển thị được</p>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
