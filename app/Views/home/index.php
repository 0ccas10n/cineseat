<?php

declare(strict_types=1);

/**
 * View trang chủ — danh sách phim đang chiếu (Task 4.1).
 *
 * Quy tắc:
 * - View KHÔNG truy vấn DB: mọi dữ liệu đã do HomeController chuẩn hoá và
 *   truyền vào qua biến `$movies`.
 * - Mọi giá trị từ DB đều được escape khi đưa vào HTML/attribute.
 * - KHÔNG hiển thị giá / còn ghế (query hiện tại không kiểm chứng hai thứ đó).
 * - Card chỉ link `/movies?slug=...` (Task 4.2) khi slug hợp lệ; KHÔNG link
 *   tới chọn ghế / đặt vé — các route đó chưa tồn tại.
 *
 * @var list<array<string,mixed>> $movies
 */
$movies = $movies ?? [];
?>
<div class="row mb-4">
    <div class="col-12 text-center">
        <h1 class="display-5">Chào mừng đến Cinema Booking</h1>
        <p class="lead text-muted">Đặt vé xem phim online — nhanh chóng và dễ dàng.</p>
    </div>
</div>

<h2 class="h4 mb-3">Phim đang chiếu</h2>

<?php if ($movies === []) : ?>
    <div class="alert alert-info" role="status">
        Hiện chưa có phim nào đang chiếu. Vui lòng quay lại sau.
    </div>
<?php else : ?>
    <div class="row g-3">
        <?php foreach ($movies as $movie) : ?>
            <div class="col-sm-6 col-md-4 col-lg-3">
                <div class="card h-100">
                    <?php if ($movie['poster_url'] !== null) : ?>
                        <img src="<?= $this->escape($movie['poster_url']) ?>"
                             class="card-img-top"
                             alt="Poster phim <?= $this->escape($movie['title']) ?>">
                    <?php else : ?>
                        <div class="card-img-top d-flex align-items-center justify-content-center bg-light text-muted"
                             style="height: 300px;"
                             role="img"
                             aria-label="Chưa có poster cho phim <?= $this->escape($movie['title']) ?>">
                            Không có poster
                        </div>
                    <?php endif; ?>
                    <div class="card-body">
                        <h3 class="card-title h5"><?= $this->escape($movie['title']) ?></h3>
                        <p class="card-text text-muted mb-0">
                            <?= $this->escape($movie['duration_minutes']) ?> phút
                            <?php if ($movie['age_rating'] !== null) : ?>
                                <span class="badge text-bg-secondary ms-1">
                                    <?= $this->escape($movie['age_rating']) ?>
                                </span>
                            <?php endif; ?>
                        </p>
                        <?php if ($movie['slug'] !== null) : ?>
                            <a class="btn btn-sm btn-outline-primary mt-3"
                               href="/movies?slug=<?= $this->escape(rawurlencode($movie['slug'])) ?>">
                                Xem lịch chiếu
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
