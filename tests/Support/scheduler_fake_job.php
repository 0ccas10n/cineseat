<?php

declare(strict_types=1);

/**
 * Job giả cho test ProcessRunnerTrait và scheduler (F1d) — KHÔNG phải code production.
 *
 * Cách chạy: php tests/Support/scheduler_fake_job.php <mode> [arg]
 *   ok             exit 0
 *   fail           in 'fail-stdout' / 'fail-stderr', exit 3
 *   sleep <pidFile> ghi pid vào <pidFile> rồi ngủ 30 s (mô phỏng job treo)
 *   print          in một dòng chứa token giả + một dòng bộ đếm, exit 0
 *   env <NAME>     in getenv(NAME) (rỗng nếu không có), không xuống dòng
 *   flood          ghi xen kẽ 1 MiB stdout + 1 MiB stderr, exit 0
 */

$mode = $argv[1] ?? '';

// Ghi hết chuỗi (fwrite có thể ghi thiếu khi pipe đầy).
$writeAll = static function ($stream, string $data): void {
    while ($data !== '') {
        $written = fwrite($stream, $data);
        if ($written === false || $written === 0) {
            exit(4);
        }
        $data = substr($data, $written);
    }
};

switch ($mode) {
    case 'ok':
        exit(0);
    case 'fail':
        $writeAll(STDOUT, "fail-stdout\n");
        $writeAll(STDERR, "fail-stderr\n");
        exit(3);
    case 'sleep':
        $pidFile = $argv[2] ?? '';
        if ($pidFile === '' || file_put_contents($pidFile, (string) getmypid()) === false) {
            exit(2);
        }
        sleep(30);
        exit(0);
    case 'print':
        $writeAll(STDOUT, "token=f1dSECRET leak\nexpired_holds=3 showtimes=1\n");
        exit(0);
    case 'env':
        $value = getenv($argv[2] ?? '');
        $writeAll(STDOUT, $value === false ? '' : $value);
        exit(0);
    case 'flood':
        $chunk = str_repeat('x', 65536);
        for ($i = 0; $i < 16; $i++) {
            $writeAll(STDOUT, $chunk);
            $writeAll(STDERR, $chunk);
        }
        exit(0);
    default:
        fwrite(STDERR, "unknown mode\n");
        exit(2);
}
