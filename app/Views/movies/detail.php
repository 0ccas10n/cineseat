<?php

declare(strict_types=1);

/**
 * View trang chi tiết phim + lịch chiếu (Task 4.2) — `GET /movies?slug=...`.
 *
 * Quy tắc:
 * - View KHÔNG truy vấn DB, KHÔNG suy luận thời gian: controller đã chuyển
 *   `starts_at` (UTC) sang timezone hiển thị và gom theo ngày, truyền vào
 *   `$movie` + `$showtime_days`.
 * - Mọi giá trị từ DB đều escape theo đúng ngữ cảnh: text ra body, attribute
 *   vào trong `href`/`src`/`alt`.
 * - KHÔNG hiển thị giá / còn ghế — query hiện tại không kiểm chứng hai thứ đó.
 * - Link "Chọn ghế" chỉ tới `GET /showtimes/seats?showtime_id=N` (Task 4.3),
 *   route đã tồn tại. KHÔNG link tới xác nhận/đặt vé — route đó chưa có.
 *
 * @var array<string,mixed> $movie
 * @var list<array{date:string,showtimes:list<array<string,mixed>>}> $showtime_days
 */
$showtimeDays = $showtime_days ?? [];
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/">Trang chủ</a></li>
        <li class="breadcrumb-item active" aria-current="page">Chi tiết phim</li>
    </ol>
</nav>

<div class="row g-4 mb-4">
    <div class="col-md-4">
        <?php if ($movie['poster_url'] !== null) : ?>
            <img src="<?= $this->escape($movie['poster_url']) ?>"
                 class="img-fluid rounded"
                 alt="Poster phim <?= $this->escape($movie['title']) ?>">
        <?php else : ?>
            <div class="d-flex align-items-center justify-content-center bg-light text-muted rounded"
                 style="height: 400px;"
                 role="img"
                 aria-label="Chưa có poster cho phim <?= $this->escape($movie['title']) ?>">
                Không có poster
            </div>
        <?php endif; ?>
    </div>

    <div class="col-md-8">
        <h1 class="h2"><?= $this->escape($movie['title']) ?></h1>

        <?php if ($movie['original_title'] !== null) : ?>
            <p class="text-muted mb-2">
                Tên gốc: <?= $this->escape($movie['original_title']) ?>
            </p>
        <?php endif; ?>

        <ul class="list-unstyled mb-3">
            <li>Thời lượng: <?= $this->escape($movie['duration_minutes']) ?> phút</li>
            <?php if ($movie['release_date'] !== null) : ?>
                <li>Ngày phát hành: <?= $this->escape($movie['release_date']) ?></li>
            <?php endif; ?>
            <?php if ($movie['age_rating'] !== null) : ?>
                <li>
                    Phân loại tuổi:
                    <span class="badge text-bg-secondary"><?= $this->escape($movie['age_rating']) ?></span>
                </li>
            <?php endif; ?>
        </ul>

        <?php if ($movie['overview'] !== null) : ?>
            <h2 class="h5">Nội dung</h2>
            <p><?= $this->escape($movie['overview']) ?></p>
        <?php endif; ?>
    </div>
</div>

<h2 class="h4 mb-3">Lịch chiếu</h2>

<?php if ($showtimeDays === []) : ?>
    <div class="alert alert-info" role="status">
        Hiện chưa có suất chiếu
    </div>
<?php else : ?>
    <?php foreach ($showtimeDays as $day) : ?>
        <section class="mb-4" aria-label="Suất chiếu ngày <?= $this->escape($day['date']) ?>">
            <h3 class="h6 text-muted"><?= $this->escape($day['date']) ?></h3>
            <ul class="list-group">
                <?php foreach ($day['showtimes'] as $showtime) : ?>
                    <li class="list-group-item d-flex flex-wrap gap-3 align-items-center">
                        <span class="fw-semibold"><?= $this->escape($showtime['time']) ?></span>
                        <span><?= $this->escape($showtime['cinema_name']) ?></span>
                        <span class="text-muted">
                            Phòng <?= $this->escape($showtime['room_code']) ?>
                        </span>
                        <span class="badge text-bg-light border">
                            <?= $this->escape($showtime['format']) ?>
                        </span>
                        <span class="badge text-bg-light border">
                            <?= $this->escape($showtime['language']) ?>
                        </span>
                        <?php if ($showtime['id'] > 0) : ?>
                            <?php
                            // Link tới sơ đồ ghế (Task 4.3). Id là số nguyên từ
                            // DB nên không cần encode, vẫn escape như mọi khác.
                            $seatsHref = '/showtimes/seats?showtime_id=' . $showtime['id'];
                            ?>
                            <a class="btn btn-sm btn-outline-primary ms-auto"
                               href="<?= $this->escape($seatsHref) ?>">
                                Chọn ghế
                            </a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endforeach; ?>
<?php endif; ?>