<?php

declare(strict_types=1);
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <title>Xác nhận đặt vé</title>
</head>
<body>
    <p>Xin chào <?= $this->e($customerName) ?>,</p>
    <p>Đơn đặt vé <strong><?= $this->e($bookingCode) ?></strong> đã được xác nhận.</p>
    <dl>
        <dt>Phim</dt>
        <dd><?= $this->e($movieTitle) ?></dd>
        <dt>Rạp và phòng</dt>
        <dd><?= $this->e($cinemaName) ?> — <?= $this->e($roomCode) ?></dd>
        <dt>Giờ chiếu</dt>
        <dd><?= $this->e($startsAtLocal) ?></dd>
    </dl>
    <p>Ghế</p>
    <ul>
        <?php foreach ($seats as $seat) : ?>
            <li><?= $this->e($seat['seatCode']) ?> (<?= $this->e($seat['seatType']) ?>)</li>
        <?php endforeach; ?>
    </ul>
    <?php if ($concessions !== []) : ?>
        <p>Combo</p>
        <ul>
            <?php foreach ($concessions as $line) : ?>
                <li><?= $this->e($line['name'])
                    . ' × ' . $this->e($line['quantity'])
                    . ' = ' . $this->e($line['lineTotalText']) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <p>Tổng cộng <strong><?= $this->e($totalText) ?></strong></p>
    <p><a href="<?= $this->e($link) ?>">Xem đơn đặt vé</a></p>
    <p><?= $this->e($appName) ?></p>
</body>
</html>
