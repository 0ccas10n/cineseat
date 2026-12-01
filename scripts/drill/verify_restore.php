<?php

// Kiểm ứng dụng sau khôi phục (O01), khi `app`, `worker`, `mailpit` đang chạy: `/health` 200, hàng đợi thư rỗng,
// số job lỗi bằng số lúc sao lưu, Mailpit có thư cho **từng** đơn đã xác nhận, và link xem đơn trong thư mới nhất mở
// được. `same-key`: mọi vé có mã QR. `other-key` (`CINEMA_APP_KEYS` khác lúc sao lưu): đơn vẫn mở nhưng không vé nào
// giải mã được QR. Không in token hay nội dung thư.
//
// Mailpit phải là bản mới dựng và mọi thư xác nhận còn nằm trong hàng đợi lúc sao lưu (worker dừng trước khi seed).
//
//   php scripts/drill/verify_restore.php <same-key|other-key> <số dòng failed_jobs lúc sao lưu>

declare(strict_types=1);

require __DIR__ . '/guard.php';
require __DIR__ . '/client.php';

$mode = $argv[1] ?? '';
$expectedFailed = $argv[2] ?? '';
if (!in_array($mode, ['same-key', 'other-key'], true) || !ctype_digit($expectedFailed)) {
    fwrite(STDERR, "Dùng: verify_restore.php <same-key|other-key> <số failed_jobs lúc sao lưu>\n");
    exit(2);
}
$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_NAME')),
    (string) getenv('CINEMA_DB_USER'),
    (string) getenv('CINEMA_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$app = new DrillClient('http://app');
$mailpit = new DrillClient('http://mailpit:8025');

$health = $app->send('/health')['status'];
$deadline = time() + 120;
do {
    $jobs = (int) $pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
} while ($jobs > 0 && time() < $deadline && sleep(2) === 0);
$failed = (int) $pdo->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn();

$confirmed = $pdo->query("SELECT public_code FROM bookings WHERE status = 'confirmed'")->fetchAll(PDO::FETCH_COLUMN);
$withoutMail = 0;
foreach ($confirmed as $code) {
    $found = $mailpit->expect(200, '/api/v1/search?query=' . rawurlencode((string) $code))['json'];
    $withoutMail += (int) (($found['messages_count'] ?? 0) < 1);
}
$messages = $mailpit->expect(200, '/api/v1/messages')['json'];
$latest = (string) ($messages['messages'][0]['ID'] ?? '');
$view = 0;
$withQr = 0;
$withoutQr = 0;
if ($latest !== '') {
    $mail = $mailpit->expect(200, "/api/v1/message/{$latest}")['json'];
    if (preg_match('/#token=([A-Za-z0-9_-]{43})/', (string) ($mail['Text'] ?? '') . ($mail['HTML'] ?? ''), $match) === 1) {
        $app->start((int) $pdo->query("SELECT MAX(id) FROM showtimes WHERE status = 'open'")->fetchColumn());
        $response = $app->send('/api/bookings/view', ['token' => $match[1]]);
        $view = $response['status'];
        $withQr = substr_count($response['body'], '"qrDataUri":"data:');
        $withoutQr = substr_count($response['body'], '"qrDataUri":null');
    }
}

$result = [
    'health' => $health,
    'jobs_waiting' => $jobs,
    'failed_jobs' => $failed,
    'mails' => (int) ($messages['total'] ?? 0),
    'confirmed_bookings' => count($confirmed),
    'confirmed_without_mail' => $withoutMail,
    'guest_view' => $view,
    'tickets_with_qr' => $withQr,
    'tickets_without_qr' => $withoutQr,
    'ok' => $health === 200 && $jobs === 0 && $failed === (int) $expectedFailed
        && $confirmed !== [] && $withoutMail === 0 && $view === 200
        && ($mode === 'same-key' ? $withQr > 0 && $withoutQr === 0 : $withQr === 0 && $withoutQr > 0),
];
echo json_encode($result), PHP_EOL;
exit($result['ok'] ? 0 : 1);
