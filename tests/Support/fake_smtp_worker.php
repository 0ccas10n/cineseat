<?php

declare(strict_types=1);

/**
 * SMTP giả cho test — KHÔNG phải code production. Chỉ nghe loopback; tự dừng sau 60 giây không có kết nối.
 *
 * - Mặc định: luôn từ chối đăng nhập, nhắc lại dấu dò, để lỗi gốc của Symfony chứa chuỗi bí mật.
 * - Có `release_file`: nhận thư, ghi một dòng vào `deliveries_file` rồi giữ câu trả lời (gửi dòng nối tiếp để
 *   client không hết giờ) tới khi file release xuất hiện.
 *
 *   php tests/Support/fake_smtp_worker.php <marker> <ready_file> [<release_file> <deliveries_file>]
 */

[, $marker, $readyFile, $releaseFile, $deliveriesFile] = $argv + array_fill(0, 5, null);
if ($readyFile === null) {
    fwrite(STDERR, "thiếu tham số\n");
    exit(2);
}

$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
file_put_contents($readyFile, (string) stream_socket_get_name($server, false));

while (($client = @stream_socket_accept($server, 60)) !== false) {
    fwrite($client, "220 fake ESMTP\r\n");
    while (($line = fgets($client)) !== false) {
        $command = strtoupper(substr($line, 0, 4));
        if ($command === 'QUIT') {
            fwrite($client, "221 bye\r\n");
            break;
        }
        if ($releaseFile !== null && $command === 'DATA') {
            fwrite($client, "354 go\r\n");
            while (($body = fgets($client)) !== false && rtrim($body, "\r\n") !== '.') {
            }
            file_put_contents((string) $deliveriesFile, "delivery\n", FILE_APPEND | LOCK_EX);
            // Dài hơn tổng các lần chờ của test; hết hạn thì đóng kết nối, không bao giờ tự báo đã nhận.
            $deadline = time() + 300;
            while (!file_exists($releaseFile)) {
                if (time() >= $deadline) {
                    break 2;
                }
                fwrite($client, "250-held\r\n");
                usleep(500000);
                clearstatcache();
            }
            fwrite($client, "250 queued\r\n");
            continue;
        }
        if ($releaseFile !== null) {
            fwrite($client, "250 ok\r\n");
            continue;
        }
        fwrite($client, match ($command) {
            'EHLO' => "250-fake\r\n250 AUTH PLAIN\r\n",
            'AUTH' => "535 5.7.8 rejected credentials pass-{$marker}\r\n",
            default => "250 ok\r\n",
        });
    }
    fclose($client);
}
