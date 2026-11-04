<?php

declare(strict_types=1);

/**
 * Trang quản trị phòng — `GET /admin/rooms?page=N` (Task 5.3 batch 1).
 *
 * Quy tắc:
 * - View KHÔNG chứa dữ liệu phòng: `admin-rooms.js` tải qua API và ghi DOM bằng
 *   `textContent`/`createElement`. Chỉ nhúng dropdown rạp đang hoạt động, giá trị
 *   controller đã kiểm (`$page` canonical, giới hạn kích thước) và token CSRF, luôn escape.
 * - Tạo phòng sinh đủ lưới ghế loại thường; sửa chỉ đổi mã và tên. Rạp, số hàng, số cột
 *   chỉ nhập khi tạo (khối `admin-room-create-only` ẩn và bị khóa khi sửa).
 * - Khối có `hidden` không mang utility `d-flex` (`!important` sẽ đè `[hidden]`).
 *
 * @var string $page
 * @var list<array<string,mixed>> $cinemas
 * @var int $max_rows
 * @var int $max_cols
 * @var string $csrf_token
 * @var string $csrf_header
 */
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item">Quản trị</li>
        <li class="breadcrumb-item active" aria-current="page">Phòng</li>
    </ol>
</nav>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
    <h1 class="h3 mb-0">Phòng chiếu</h1>
    <button type="button" class="btn btn-primary btn-sm" id="admin-room-new"
            aria-controls="admin-room-form" aria-expanded="false" disabled>Thêm phòng</button>
</div>

<div id="admin-rooms"
     data-page="<?= $this->escape($page) ?>"
     data-list-api="/api/admin/rooms"
     data-detail-api="/api/admin/rooms/detail"
     data-create-api="/api/admin/rooms"
     data-update-api="/api/admin/rooms/update"
     data-seat-map-api="/api/admin/rooms/seats"
     data-seat-update-api="/api/admin/rooms/seats/update"
     data-csrf-token="<?= $this->escape($csrf_token) ?>"
     data-csrf-header="<?= $this->escape($csrf_header) ?>">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <span class="text-muted small" id="admin-rooms-status" role="status" aria-live="polite">Đang tải danh sách…</span>
        <button type="button" class="btn btn-outline-primary btn-sm" id="admin-rooms-retry" hidden>Thử lại</button>
    </div>

    <div id="admin-rooms-message" class="mb-3" tabindex="-1"></div>

    <form id="admin-room-form" class="row g-3 border rounded p-3 mb-3" novalidate hidden>
        <h2 class="h5 col-12 mb-0" id="admin-room-form-title" tabindex="-1">Thêm phòng</h2>
        <div class="col-md-4">
            <label for="rm-code" class="form-label">Mã phòng <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="rm-code" name="code" maxlength="32" required
                   pattern="[A-Za-z0-9][A-Za-z0-9_\-]{0,31}" autocomplete="off">
            <div class="form-text">Chữ/số không dấu, "-" hoặc "_"; duy nhất trong rạp.</div>
        </div>
        <div class="col-md-8">
            <label for="rm-name" class="form-label">Tên phòng <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="rm-name" name="name" maxlength="100" required>
        </div>
        <div class="col-12" id="admin-room-create-only">
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="rm-cinema" class="form-label">Rạp <span class="text-danger">*</span></label>
                    <select class="form-select" id="rm-cinema" name="cinema_id" required>
                        <option value="">— Chọn rạp —</option>
                        <?php foreach ($cinemas as $cinema) : ?>
                            <option value="<?= $this->escape($cinema['id']) ?>"><?= $this->escape($cinema['name']) ?> (<?= $this->escape($cinema['code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($cinemas === []) : ?>
                        <div class="form-text text-danger" id="admin-room-no-cinema">Chưa có rạp nào đang hoạt động nên chưa tạo được phòng.</div>
                    <?php endif; ?>
                </div>
                <div class="col-6 col-md-3">
                    <label for="rm-rows" class="form-label">Số hàng <span class="text-danger">*</span></label>
                    <input type="number" class="form-control" id="rm-rows" name="row_count" min="1"
                           max="<?= $this->escape($max_rows) ?>" step="1" required>
                    <div class="form-text">1–<?= $this->escape($max_rows) ?> (hàng A–Z).</div>
                </div>
                <div class="col-6 col-md-3">
                    <label for="rm-cols" class="form-label">Số cột <span class="text-danger">*</span></label>
                    <input type="number" class="form-control" id="rm-cols" name="col_count" min="1"
                           max="<?= $this->escape($max_cols) ?>" step="1" required>
                    <div class="form-text">1–<?= $this->escape($max_cols) ?>.</div>
                </div>
                <p class="col-12 small text-muted mb-0" id="admin-room-seat-preview" aria-live="polite"></p>
            </div>
        </div>
        <p class="col-12 small text-muted mb-0" id="admin-room-edit-note" hidden>
            Chỉ sửa được mã và tên. Rạp, kích thước và sơ đồ ghế giữ nguyên.
        </p>
        <div class="col-12">
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary btn-sm" id="admin-room-form-submit">Lưu</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-room-form-close">Đóng</button>
            </div>
        </div>
    </form>

    <section id="admin-room-detail-panel" class="border rounded p-3 mb-3" aria-labelledby="admin-room-detail-title" hidden>
        <h2 class="h5" id="admin-room-detail-title" tabindex="-1">Chi tiết phòng</h2>
        <dl class="row mb-0" id="admin-room-detail"></dl>
        <div id="admin-room-actions" class="mt-3" hidden>
            <button type="button" class="btn btn-outline-primary btn-sm" id="admin-room-edit"
                    aria-controls="admin-room-form" aria-expanded="false">Sửa mã/tên</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-room-seatmap-open"
                    aria-controls="admin-room-seatmap" aria-expanded="false">Xem sơ đồ ghế</button>
        </div>

        <section id="admin-room-seatmap" class="mt-3" aria-labelledby="admin-room-seatmap-title" hidden>
            <h3 class="h6" id="admin-room-seatmap-title" tabindex="-1">Sơ đồ ghế</h3>
            <p class="small text-muted mb-2" id="admin-room-seatmap-note">
                Đổi loại ghế và khóa/mở ghế chỉ áp dụng cho các suất publish sau; suất đã publish giữ nguyên
                sơ đồ và giá đã chụp. Loại VIP chỉ là thông tin của ghế, chưa có giá hay bán vé VIP riêng.
            </p>
            <p class="small mb-2" id="admin-room-seatmap-status" role="status" aria-live="polite"></p>
            <div id="admin-room-seat-grid" class="mb-2"></div>
            <div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="small" id="admin-room-seat-selected" aria-live="polite">Chưa chọn ghế nào.</span>
                    <label class="small mb-0" for="rm-seat-type">Loại ghế</label>
                    <select class="form-select form-select-sm w-auto" id="rm-seat-type"></select>
                    <button type="button" class="btn btn-primary btn-sm" id="admin-room-seat-set-type" disabled>Đặt loại</button>
                    <button type="button" class="btn btn-outline-danger btn-sm" id="admin-room-seat-deactivate" disabled>Khóa ghế</button>
                    <button type="button" class="btn btn-outline-success btn-sm" id="admin-room-seat-activate" disabled>Mở ghế</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="admin-room-seat-clear" disabled>Bỏ chọn</button>
                </div>
            </div>
        </section>
        <button type="button" class="btn btn-link btn-sm px-0 mt-2" id="admin-room-detail-close">Đóng chi tiết</button>
    </section>

    <div id="admin-rooms-results" hidden>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle">
                <caption id="admin-rooms-caption" tabindex="-1">Danh sách phòng (mới tạo trước)</caption>
                <thead>
                    <tr>
                        <th scope="col">ID</th>
                        <th scope="col">Rạp</th>
                        <th scope="col">Mã</th>
                        <th scope="col">Tên phòng</th>
                        <th scope="col">Kích thước</th>
                        <th scope="col">Số ghế</th>
                        <th scope="col">Trạng thái</th>
                        <th scope="col"><span class="visually-hidden">Thao tác</span></th>
                    </tr>
                </thead>
                <tbody id="admin-rooms-rows"></tbody>
            </table>
        </div>
        <p class="text-muted" id="admin-rooms-empty" hidden></p>
    </div>

    <nav aria-label="Phân trang phòng" id="admin-rooms-pager" hidden>
        <ul class="pagination pagination-sm flex-wrap">
            <li class="page-item"><a class="page-link" id="admin-rooms-prev" href="#" hidden>Trang trước</a></li>
            <li class="page-item active" aria-current="page"><span class="page-link" id="admin-rooms-current"></span></li>
            <li class="page-item"><a class="page-link" id="admin-rooms-next" href="#" hidden>Trang sau</a></li>
        </ul>
    </nav>
</div>

<noscript>
    <div class="alert alert-warning" role="note">Trang này cần JavaScript để tải dữ liệu phòng.</div>
</noscript>

<script src="/assets/js/admin-rooms.js" defer></script>
