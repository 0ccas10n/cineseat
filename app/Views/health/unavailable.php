<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $this->escape($page_title ?? '503 — Service Unavailable') ?></title>
</head>
<body class="bg-light">
    <main class="container py-5 text-center">
        <h1 class="display-1 text-danger">503</h1>
        <h2>Service Unavailable</h2>
        <p class="text-muted">Hệ thống tạm thời không khả dụng. Vui lòng thử lại sau.</p>
    </main>
</body>
</html>
