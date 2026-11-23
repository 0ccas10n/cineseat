<?php

declare(strict_types=1);

/**
 * bin/scheduler.php — chạy các job định kỳ trong config/cinema/scheduler.php (F1d, plan D5–D7).
 *
 * Lệnh:
 *   php bin/scheduler.php [--once] [--config=<path>] [--heartbeat=<path>]
 *   php bin/scheduler.php --health [--max-age=N] [--heartbeat=<path>]
 *
 * - Mặc định lặp vô hạn: mỗi tick chạy tuần tự từng job bằng subprocess
 *   [PHP_BINARY, <repo>/<script>, ...args], rồi ngủ max(0, interval - elapsed).
 *   Không dùng pcntl: vòng lặp dừng bằng SIGTERM của `docker stop`.
 * - --once: đúng một tick; exit 0 nếu mọi job exit 0, ngược lại 1.
 * - --health: exit 0 nếu heartbeat tồn tại, JSON có `at`/`pid`, và
 *   time() - filemtime() <= max-age (mặc định 90); ngược lại 1.
 * - Heartbeat mặc định: env CINEMA_SCHEDULER_HEARTBEAT, rồi /tmp/cinema-scheduler.heartbeat.
 * - Exit 2: sai tham số hoặc config (stderr chỉ nêu khóa sai, không in nội dung config).
 *
 * Log hygiene (F1c): mỗi job in `[scheduler] job=<name> exit=<code|timeout> ms=<n>`, cộng các
 * dòng stdout của job khớp dạng bộ đếm `a=1 b=2`; stdout khác và toàn bộ stderr của job bị bỏ.
 */

const SCHEDULER_JOB_NAME = '/\A[a-z0-9-]{1,40}\z/';
const SCHEDULER_COUNTER_LINE = '/\A[a-z_]+=\d+( [a-z_]+=\d+)*\z/';
const SCHEDULER_REAP_LIMIT_NS = 5_000_000_000;
const SCHEDULER_STDOUT_CAP = 1_048_576;

$repoRoot = dirname(__DIR__);

function schedulerInvalid(string $reason): never
{
    fwrite(STDERR, "[scheduler] {$reason}\n");
    exit(2);
}

function schedulerOut(string $line): void
{
    fwrite(STDOUT, $line . "\n");
    fflush(STDOUT);
}

/**
 * @return array{interval: int, timeout: int, jobs: array<string, list<string>>}
 */
function schedulerLoadConfig(string $path, string $repoRoot): array
{
    if (!is_file($path) || !is_readable($path)) {
        schedulerInvalid('config không đọc được');
    }
    try {
        $config = (static fn (string $file): mixed => require $file)($path);
    } catch (Throwable $e) {
        schedulerInvalid('config lỗi khi nạp (' . $e::class . ')');
    }
    if (!is_array($config)) {
        schedulerInvalid('config phải trả về array');
    }

    $interval = $config['interval_seconds'] ?? null;
    if (!is_int($interval) || $interval < 1 || $interval > 3600) {
        schedulerInvalid('config không hợp lệ: interval_seconds phải là int 1..3600');
    }
    $timeout = $config['job_timeout_seconds'] ?? null;
    if (!is_int($timeout) || $timeout < 1 || $timeout > $interval) {
        schedulerInvalid('config không hợp lệ: job_timeout_seconds phải là int 1..interval_seconds');
    }
    $jobs = $config['jobs'] ?? null;
    if (!is_array($jobs) || $jobs === []) {
        schedulerInvalid('config không hợp lệ: jobs phải là array khác rỗng');
    }

    $index = 0;
    foreach ($jobs as $name => $spec) {
        $index++;
        if (!is_string($name) || preg_match(SCHEDULER_JOB_NAME, $name) !== 1) {
            schedulerInvalid("config không hợp lệ: tên job #{$index}");
        }
        if (!is_array($spec) || $spec === [] || !array_is_list($spec)) {
            schedulerInvalid("config không hợp lệ: job #{$index} phải là list [script, ...args]");
        }
        foreach ($spec as $part) {
            if (!is_string($part)) {
                schedulerInvalid("config không hợp lệ: job #{$index} chỉ nhận chuỗi");
            }
        }
        $script = $spec[0];
        $relative = $script !== '' && $script[0] !== '/' && preg_match('/\A[A-Za-z]:/', $script) !== 1
            && !in_array('..', explode('/', str_replace('\\', '/', $script)), true);
        if (!$relative || !is_file($repoRoot . '/' . $script)) {
            schedulerInvalid("config không hợp lệ: script của job #{$index} phải là đường dẫn tương đối repo và tồn tại");
        }
    }

    return ['interval' => $interval, 'timeout' => $timeout, 'jobs' => $jobs];
}

/**
 * Đọc không chặn stdout (giữ tối đa SCHEDULER_STDOUT_CAP byte) và stderr (bỏ).
 *
 * @param array<int, resource> $pipes
 */
function schedulerDrain(array &$pipes, string &$stdout): void
{
    if ($pipes === []) {
        usleep(50_000);
        return;
    }
    $read = array_values($pipes);
    $write = null;
    $except = null;
    if (@stream_select($read, $write, $except, 0, 50_000) === false) {
        usleep(50_000);
    }
    foreach ($pipes as $index => $pipe) {
        $chunk = fread($pipe, 65536);
        if ($index === 1 && is_string($chunk) && strlen($stdout) < SCHEDULER_STDOUT_CAP) {
            $stdout .= substr($chunk, 0, SCHEDULER_STDOUT_CAP - strlen($stdout));
        }
        if (feof($pipe)) {
            fclose($pipe);
            unset($pipes[$index]);
        }
    }
}

/**
 * exitcode chỉ đúng ở lần đầu proc_get_status thấy running === false ⇒ ghi một lần.
 *
 * @param resource $proc
 */
function schedulerPoll($proc, ?int &$exit): void
{
    if ($exit !== null) {
        return;
    }
    $status = proc_get_status($proc);
    if ($status['running'] === false) {
        $exit = (int) $status['exitcode'];
    }
}

/**
 * Chạy một job; quá hạn ⇒ SIGKILL + reap có hạn 5 s.
 *
 * @param list<string> $spec
 * @return array{result: int|string, stdout: string, ms: int}
 */
function schedulerRunJob(array $spec, string $repoRoot, int $timeoutSec): array
{
    $t0 = hrtime(true);
    $command = array_merge([PHP_BINARY, $repoRoot . '/' . $spec[0]], array_slice($spec, 1));
    $pipes = [];
    $proc = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $repoRoot);
    if (!is_resource($proc)) {
        return ['result' => -1, 'stdout' => '', 'ms' => (int) ((hrtime(true) - $t0) / 1_000_000)];
    }

    $exit = null;
    schedulerPoll($proc, $exit);
    fclose($pipes[0]);
    unset($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $timedOut = false;
    $deadline = $t0 + $timeoutSec * 1_000_000_000;
    while (true) {
        schedulerDrain($pipes, $stdout);
        schedulerPoll($proc, $exit);
        if ($exit !== null && $pipes === []) {
            break;
        }
        if (hrtime(true) > $deadline) {
            $timedOut = true;
            break;
        }
    }

    if ($timedOut && $exit === null) {
        proc_terminate($proc, 9);
        $reapDeadline = hrtime(true) + SCHEDULER_REAP_LIMIT_NS;
        while ($exit === null && hrtime(true) <= $reapDeadline) {
            schedulerDrain($pipes, $stdout);
            schedulerPoll($proc, $exit);
        }
    }
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    if ($exit === null) {
        // Fail-closed: child vẫn chạy sau SIGKILL + 5 s ⇒ dừng scheduler ngay (không job sau,
        // không heartbeat ⇒ --health hết hạn). Không proc_close: có thể block ngoài giới hạn.
        fwrite(STDERR, "[scheduler] job không reap được sau SIGKILL + 5s; dừng scheduler\n");
        exit(1);
    }
    proc_close($proc);

    return [
        'result' => $timedOut ? 'timeout' : $exit,
        'stdout' => $stdout,
        'ms' => (int) ((hrtime(true) - $t0) / 1_000_000),
    ];
}

/**
 * Ghi heartbeat nguyên tử: <path>.tmp rồi rename.
 *
 * @param array<string, int|string> $results
 */
function schedulerWriteHeartbeat(string $path, array $results): bool
{
    $json = json_encode(
        ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'pid' => getmypid(), 'jobs' => (object) $results],
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $json . "\n") === false) {
        return false;
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Một tick: chạy tuần tự mọi job (job lỗi không chặn job sau), log D7, ghi heartbeat.
 *
 * @param array{interval: int, timeout: int, jobs: array<string, list<string>>} $config
 */
function schedulerTick(array $config, string $repoRoot, string $heartbeat): bool
{
    $results = [];
    $allOk = true;
    foreach ($config['jobs'] as $name => $spec) {
        $run = schedulerRunJob($spec, $repoRoot, $config['timeout']);
        $results[$name] = $run['result'];
        schedulerOut("[scheduler] job={$name} exit={$run['result']} ms={$run['ms']}");
        foreach (preg_split('/\r?\n/', $run['stdout']) ?: [] as $line) {
            if (preg_match(SCHEDULER_COUNTER_LINE, $line) === 1) {
                schedulerOut($line);
            }
        }
        if ($run['result'] !== 0) {
            $allOk = false;
        }
    }
    if (!schedulerWriteHeartbeat($heartbeat, $results)) {
        fwrite(STDERR, "[scheduler] không ghi được heartbeat\n");
        $allOk = false;
    }
    return $allOk;
}

function schedulerHealth(string $path, int $maxAge): int
{
    clearstatcache(true, $path);
    if (!is_file($path)) {
        fwrite(STDERR, "[scheduler] health: heartbeat thiếu\n");
        return 1;
    }
    $mtime = filemtime($path);
    if ($mtime === false || time() - $mtime > $maxAge) {
        fwrite(STDERR, "[scheduler] health: heartbeat cũ\n");
        return 1;
    }
    try {
        $data = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fwrite(STDERR, "[scheduler] health: heartbeat hỏng\n");
        return 1;
    }
    if (!is_array($data) || !is_string($data['at'] ?? null) || !is_int($data['pid'] ?? null)) {
        fwrite(STDERR, "[scheduler] health: heartbeat thiếu at/pid\n");
        return 1;
    }
    return 0;
}

// =============== CLI ===============

$once = false;
$health = false;
$maxAge = 90;
$configPath = $repoRoot . '/config/cinema/scheduler.php';
$heartbeat = getenv('CINEMA_SCHEDULER_HEARTBEAT') ?: '/tmp/cinema-scheduler.heartbeat';

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--once') {
        $once = true;
    } elseif ($arg === '--health') {
        $health = true;
    } elseif (preg_match('/\A--max-age=([1-9][0-9]{0,4})\z/', $arg, $m) === 1) {
        $maxAge = (int) $m[1];
    } elseif (preg_match('/\A--config=(.+)\z/s', $arg, $m) === 1) {
        $configPath = $m[1];
    } elseif (preg_match('/\A--heartbeat=(.+)\z/s', $arg, $m) === 1) {
        $heartbeat = $m[1];
    } else {
        schedulerInvalid('tham số không hợp lệ. Dùng: [--once] [--config=<path>] [--heartbeat=<path>] | --health [--max-age=N] [--heartbeat=<path>]');
    }
}
if ($once && $health) {
    schedulerInvalid('--once và --health không dùng cùng nhau');
}

if ($health) {
    exit(schedulerHealth($heartbeat, $maxAge));
}

$config = schedulerLoadConfig($configPath, $repoRoot);

if ($once) {
    exit(schedulerTick($config, $repoRoot, $heartbeat) ? 0 : 1);
}

while (true) {
    $tickStart = hrtime(true);
    schedulerTick($config, $repoRoot, $heartbeat);
    $sleep = $config['interval'] - (hrtime(true) - $tickStart) / 1e9;
    if ($sleep > 0) {
        usleep((int) ($sleep * 1_000_000));
    }
}
