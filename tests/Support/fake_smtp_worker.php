<?php

declare(strict_types=1);

/**
 * SMTP giả luôn từ chối đăng nhập, nhắc lại dấu dò trong câu trả lời — KHÔNG phải code production. Dùng để lỗi
 * gốc của Symfony chứa chuỗi bí mật. Chỉ nghe loopback; tự dừng sau 60 giây không có kết nối.
 *
 *   php tests/Support/fake_smtp_worker.php <marker> <ready_file>
 */

[, $marker, $readyFile] = $argv + array_fill(0, 3, null);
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
        fwrite($client, match ($command) {
            'EHLO' => "250-fake\r\n250 AUTH PLAIN\r\n",
            'AUTH' => "535 5.7.8 rejected credentials pass-{$marker}\r\n",
            default => "250 ok\r\n",
        });
    }
    fclose($client);
}
