<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $this->escape($page_title ?? 'Cinema Booking') ?></title>
    <?php if (!empty($page_description)): ?>
    <meta name="description" content="<?= $this->escape($page_description) ?>">
    <?php endif; ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
</head>
<body class="d-flex flex-column min-vh-100">
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark">
        <div class="container">
            <a class="navbar-brand" href="/">Cinema Booking</a>
            <ul class="navbar-nav ms-auto">
                <?php if (!empty($admin_nav)): /* Chỉ trang admin đã qua guard mới đặt cờ này. */ ?>
                <li class="nav-item"><a class="nav-link" href="/admin/movies">Quản lý phim</a></li>
                <li class="nav-item"><a class="nav-link" href="/admin/rooms">Quản lý phòng</a></li>
                <li class="nav-item"><a class="nav-link" href="/admin/showtimes">Quản lý suất chiếu</a></li>
                <?php endif; ?>
                <?php /* shortcut: link hiện cả khi chưa đăng nhập, đổi khi layout biết trạng thái đăng nhập. */ ?>
                <li class="nav-item"><a class="nav-link" href="/account/bookings">Vé của tôi</a></li>
                <li class="nav-item"><a class="nav-link" href="/login">Đăng nhập</a></li>
                <li class="nav-item"><a class="nav-link" href="/register">Đăng ký</a></li>
            </ul>
        </div>
    </nav>
    <main class="container py-4 flex-grow-1">
        <?= $content ?>
    </main>
    <footer class="bg-light py-3">
        <div class="container text-center text-muted">
            <small>&copy; <?= date('Y') ?> Cinema Booking</small>
        </div>
    </footer>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
</body>
</html>