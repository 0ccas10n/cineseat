<?php

declare(strict_types=1);

namespace CinemaBooking\Migrate;

/**
 * bin/lib/sql_client.php — executor chạy NGUYÊN VĂN file `.up.sql` / `.down.sql`
 * bằng client `mysql` (Debian `default-mysql-client` → MariaDB client, xem
 * docker/php/Dockerfile).
 *
 * Vì sao cần: `DELIMITER` là chỉ dẫn phía CLIENT. `PDO::exec()` đưa cả file
 * cho server ⇒ server coi `DELIMITER $$` là SQL ⇒ lỗi 1064, và các câu trước
 * đó đã implicit commit. Client thì hiểu `DELIMITER` nên chạy được trọn file.
 *
 * Nguyên tắc (theo yêu cầu review):
 * - KHÔNG sửa file migration, KHÔNG parser/split SQL, KHÔNG đổi checksum:
 *   nội dung file đi nguyên vẹn qua stdin.
 * - Chạy BATCH, KHÔNG `--force`: SQL lỗi ⇒ client exit ≠ 0 và dừng ngay tại
 *   câu đó (câu sau không chạy).
 * - CHỈ coi là xong khi đã ghi ĐỦ byte SQL vào stdin VÀ client exit 0: client
 *   đọc một phần rồi thoát 0 (broken pipe) ⇒ SqlClientFailed, KHÔNG ghi metadata.
 * - Mật khẩu KHÔNG nằm trong argv/log: option file tạm ngoài repo, quyền 0600,
 *   xoá trong `finally` (kể cả khi lỗi).
 * - `proc_open` với argv dạng array ⇒ không ghép shell command.
 * - Target lấy ĐÚNG từ config đã được guard kiểm tra (host/port/db/user),
 *   không suy diễn từ nguồn khác.
 * - GIỚI HẠN: đường dẫn client là executable do người vận hành tin cậy chọn
 *   (`--sql-client`); không kiểm chữ ký, không allowlist. Preflight chỉ kiểm
 *   client chạy được (exit 0 + có output), KHÔNG dùng chuỗi `--version` làm
 *   bằng chứng đây là MySQL client.
 */

/** Đường dẫn client trong image `app` (đã xác minh sau khi build). */
const SQL_CLIENT_PATH = '/usr/bin/mysql';

/** Trần giữ lại khi ghép thông báo lỗi của client (byte cuối). */
const SQL_CLIENT_OUTPUT_KEEP = 4096;

final class SqlClientFailed extends \RuntimeException
{
}

/**
 * Escape giá trị theo định dạng MySQL option file: bọc dấu nháy kép, escape
 * `\` và `"`. Dấu nháy đơn không cần escape trong định dạng này.
 */
function quoteOptionValue(string $value): string
{
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

/**
 * Nội dung option file cho client.
 *
 * `skip-ssl` để KHỚP với app: connection PDO hiện không dùng TLS
 * (`SHOW STATUS LIKE 'Ssl_cipher'` → rỗng), còn MySQL 8.4 trong compose có
 * chứng thư tự ký nên client bắt TLS mặc định sẽ fail với
 * "TLS/SSL error: self-signed certificate in certificate chain".
 *
 * @param array<string,mixed> $config host, port, name, user, password
 */
function buildOptionFile(array $config): string
{
    $values = [
        'user'     => (string) ($config['user'] ?? ''),
        'password' => (string) ($config['password'] ?? ''),
        'host'     => (string) ($config['host'] ?? ''),
        'database' => (string) ($config['name'] ?? ''),
    ];

    foreach ($values as $key => $value) {
        if ($value === '') {
            throw new SqlClientFailed("Cannot build client option file: {$key} is empty.");
        }
        if (preg_match('/[\r\n]/', $value)) {
            // Option file là format dòng: nhét newline sẽ phá cấu trúc.
            throw new SqlClientFailed(
                "Cannot build client option file: {$key} contains a newline."
            );
        }
    }

    return "[client]\n"
        . 'user=' . quoteOptionValue($values['user']) . "\n"
        . 'password=' . quoteOptionValue($values['password']) . "\n"
        . 'host=' . quoteOptionValue($values['host']) . "\n"
        . 'port=' . (int) ($config['port'] ?? 3306) . "\n"
        . 'database=' . quoteOptionValue($values['database']) . "\n"
        . "skip-ssl\n";
}

/**
 * Ghi option file ra ngoài repo (`sys_get_temp_dir()` = `/tmp` trong container)
 * với quyền 0600 ngay từ lúc tạo (umask, không để cửa sổ file 0644).
 */
function writeOptionFile(string $dir, string $contents): string
{
    $path = $dir . DIRECTORY_SEPARATOR
        . 'cinema_migrate_' . getmypid() . '_' . bin2hex(random_bytes(6)) . '.cnf';

    $previousUmask = umask(0077);
    try {
        if (@file_put_contents($path, $contents) === false) {
            throw new SqlClientFailed("Cannot write client option file in {$dir}.");
        }
    } finally {
        umask($previousUmask);
    }

    @chmod($path, 0600);

    return $path;
}

/**
 * Bỏ bí mật khỏi output của client trước khi đưa vào thông báo lỗi.
 *
 * @param list<string> $secrets
 */
function redactSecrets(string $text, array $secrets): string
{
    foreach ($secrets as $secret) {
        if ($secret !== '') {
            $text = str_replace($secret, '***', $text);
        }
    }

    return $text;
}

/**
 * Chạy 1 file SQL bằng client, truyền NGUYÊN VĂN qua stdin.
 *
 * @param array<string,mixed> $config host, port, name, user, password
 * @return array{exit:int, stdout:string, stderr:string}
 * @throws SqlClientFailed khi không khởi chạy được client hoặc lỗi pipe
 */
function runSqlFile(
    array $config,
    string $sql,
    ?string $clientPath = null,
    ?string $tmpDir = null
): array {
    $clientPath ??= SQL_CLIENT_PATH;
    $tmpDir ??= sys_get_temp_dir();

    $optionFile = writeOptionFile($tmpDir, buildOptionFile($config));

    try {
        // --defaults-extra-file phải là option ĐẦU TIÊN của client.
        $argv = [
            $clientPath,
            '--defaults-extra-file=' . $optionFile,
            '--batch',
            '--default-character-set=utf8mb4',
        ];

        $pipes = [];
        $process = @proc_open(
            $argv,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new SqlClientFailed("Cannot start SQL client at {$clientPath}.");
        }

        try {
            [$exit, $stdout, $stderr] = pumpProcess($process, $pipes, $sql);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
        }

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    } finally {
        // Dọn option file kể cả khi client lỗi/không chạy được.
        @unlink($optionFile);
    }
}

/**
 * Bơm stdin và đọc stdout/stderr bằng `stream_select` để không treo pipe khi
 * output lớn hơn buffer (đọc tuần tự sẽ deadlock nếu client ghi stderr đầy
 * buffer trong khi ta còn đang ghi stdin).
 *
 * CHỈ coi là xong khi (a) đã ghi ĐỦ byte SQL vào stdin VÀ (b) process thoát 0.
 * Nếu pipe đóng sớm (broken pipe, client `head`-style, client tự chết) thì client
 * có thể trả exit 0 dù DDL chưa chạy trọn ⇒ phải ném SqlClientFailed để
 * `applyOne()` dừng TRƯỚC bước INSERT metadata.
 *
 * @param resource $process
 * @param array<int,resource> $pipes
 * @return array{0:int, 1:string, 2:string}
 * @throws SqlClientFailed khi không gửi hết SQL cho client
 */
function pumpProcess($process, array $pipes, string $sql): array
{
    foreach ([0, 1, 2] as $fd) {
        stream_set_blocking($pipes[$fd], false);
    }

    $open = [1 => $pipes[1], 2 => $pipes[2]];
    $stdout = '';
    $stderr = '';
    $total = strlen($sql);
    $written = 0;
    $stdinOpen = true;

    while ($stdinOpen || $open !== []) {
        $read = array_values($open);
        $write = $stdinOpen ? [$pipes[0]] : [];
        $except = null;

        $ready = @stream_select($read, $write, $except, 5);
        if ($ready === false) {
            break;
        }
        if ($ready === 0) {
            $status = proc_get_status($process);
            if ($status['running'] === false) {
                break;
            }
            continue;
        }

        foreach ($write as $stdin) {
            $chunk = $written < $total ? substr($sql, $written, 16384) : '';
            $wrote = $chunk === '' ? 0 : @fwrite($stdin, $chunk);
            if ($wrote === false || $wrote === 0 && $chunk !== '') {
                // Client đã đóng stdin (hoặc chết) — không còn gì để ghi.
                $stdinOpen = false;
                @fclose($pipes[0]);
                break;
            }
            $written += $wrote;
            if ($written >= $total) {
                $stdinOpen = false;
                @fclose($pipes[0]);
            }
        }

        foreach ($read as $stream) {
            $key = (int) array_search($stream, $open, true);
            $buffer = fread($stream, 16384);
            if ($buffer === false || $buffer === '') {
                if (feof($stream)) {
                    fclose($stream);
                    unset($open[$key]);
                }
                continue;
            }
            if ($key === 1) {
                $stdout .= $buffer;
            } else {
                $stderr .= $buffer;
            }
        }
    }

    if ($stdinOpen) {
        @fclose($pipes[0]);
    }

    $exit = proc_close($process);

    if ($written < $total && $exit === 0) {
        // Client đóng stdin sớm rồi thoát 0 — exit 0 KHÔNG đồng nghĩa DDL đã
        // chạy trọn, nên tuyệt đối không được báo thành công. Ném lỗi ⇒
        // applyOne() dừng TRƯỚC bước INSERT metadata.
        //
        // KHÔNG khẳng định "migration chưa được apply": client đã có thể chạy
        // các câu nhận được trước khi pipe đóng, mà MySQL DDL lại implicit
        // commit. `$written` là số byte ĐÃ GHI VÀO stdin, không phải số byte
        // client đã đọc.
        throw new SqlClientFailed(
            "Not all migration SQL was written to the SQL client's stdin: "
            . "{$written} of {$total} bytes were written before the client closed "
            . 'the pipe (broken pipe or the client exited early). Statements up '
            . 'to that point may already have been executed. No metadata was '
            . 'written for this version; check the database state before retrying.'
        );
    }

    // `$written < $total` với exit ≠ 0: trả về exit + stderr như bình thường để
    // thông báo lỗi SQL của client vẫn hiện ra (không nuốt chẩn đoán).

    return [$exit, $stdout, $stderr];
}