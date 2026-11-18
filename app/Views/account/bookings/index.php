<?php
// Dữ liệu danh sách đã được controller lọc theo tài khoản.
?>
<h1 class="mb-4">Vé của tôi</h1>

<?php if ($bookings === []): ?>
    <p>Bạn chưa có đơn đặt vé nào.</p>
<?php else: ?>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th scope="col">Mã đơn</th>
                    <th scope="col">Phim</th>
                    <th scope="col">Giờ chiếu</th>
                    <th scope="col">Trạng thái</th>
                    <th scope="col" class="text-end">Tổng cộng</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($bookings as $booking): ?>
                    <tr>
                        <td>
                            <a href="/account/bookings/show?code=<?= $this->e($booking['code']) ?>"
                            ><?= $this->e(substr($booking['code'], 0, 8)) ?></a>
                        </td>
                        <td><?= $this->e($booking['movieTitle']) ?></td>
                        <td><?= $this->e($booking['startsAtLocal']) ?></td>
                        <td><?= $this->e($booking['statusLabel']) ?></td>
                        <td class="text-end text-nowrap"><?= $this->e($booking['totalText']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php if ($page > 1 || $hasNext): ?>
    <nav class="d-flex gap-2" aria-label="Phân trang đơn đặt vé">
        <?php if ($page > 1): ?>
            <a class="btn btn-outline-secondary" href="/account/bookings?page=<?= $this->e($page - 1) ?>">Trang trước</a>
        <?php endif; ?>
        <?php if ($hasNext): ?>
            <a class="btn btn-outline-secondary" href="/account/bookings?page=<?= $this->e($page + 1) ?>">Trang sau</a>
        <?php endif; ?>
    </nav>
<?php endif; ?>
