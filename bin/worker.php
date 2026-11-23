<?php

declare(strict_types=1);

use App\Core\Database;
use App\Services\Crypto\TokenVault;
use App\Services\Mail\SymfonyMailer;
use App\Services\Outbox\BookingConfirmedEmail;
use App\Services\Outbox\OutboxWorker;

// shortcut: trùng logic heartbeat với scheduler, gom vào bin/lib/ khi có CLI thứ ba.
function workerWriteHeartbeat(string $path): bool
{
    $json = json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'pid' => getmypid()], JSON_THROW_ON_ERROR) . "\n";
    $temporary = $path . '.tmp';
    if (@file_put_contents($temporary, $json) !== strlen($json) || !@rename($temporary, $path)) {
        @unlink($temporary);
        return false;
    }

    return true;
}

function workerHealth(string $path, int $maxAge): int
{
    clearstatcache(true, $path);
    $mtime = is_file($path) ? @filemtime($path) : false;
    if ($mtime === false || time() - $mtime > $maxAge) {
        fwrite(STDERR, "[worker] health: heartbeat thiếu hoặc cũ\n");
        return 1;
    }

    try {
        $data = json_decode((string) @file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fwrite(STDERR, "[worker] health: heartbeat hỏng\n");
        return 1;
    }

    if (!is_array($data) || !is_string($data['at'] ?? null) || !is_int($data['pid'] ?? null)) {
        fwrite(STDERR, "[worker] health: heartbeat thiếu at/pid\n");
        return 1;
    }

    return 0;
}

function workerInvalidArguments(): never
{
    fwrite(
        STDERR,
        "[worker] Dùng outbox [--once] [--limit=1..50] [--heartbeat=path]"
        . " hoặc outbox --health [--max-age=N] [--heartbeat=path].\n"
    );
    exit(2);
}

if (($argv[1] ?? null) !== 'outbox') {
    workerInvalidArguments();
}

$options = [];
foreach (array_slice($argv, 2) as $argument) {
    if ($argument === '--once' || $argument === '--health') {
        $name = substr($argument, 2);
        $value = true;
    } elseif (preg_match('/\A--(limit|max-age)=([1-9][0-9]{0,4})\z/', $argument, $matches) === 1) {
        $name = $matches[1];
        $value = (int) $matches[2];
    } elseif (preg_match('/\A--(heartbeat)=([^\x00\r\n]+)\z/', $argument, $matches) === 1) {
        $name = $matches[1];
        $value = $matches[2];
    } else {
        workerInvalidArguments();
    }

    if (isset($options[$name])) {
        workerInvalidArguments();
    }
    $options[$name] = $value;
}

$heartbeat = $options['heartbeat'] ?? (getenv('CINEMA_WORKER_HEARTBEAT') ?: '/tmp/cinema-worker.heartbeat');
if (isset($options['health'])) {
    if (isset($options['once']) || isset($options['limit'])) {
        workerInvalidArguments();
    }
    exit(workerHealth($heartbeat, $options['max-age'] ?? 90));
}

$limit = $options['limit'] ?? 20;
if ($limit > 50 || isset($options['max-age'])) {
    workerInvalidArguments();
}

require __DIR__ . '/../vendor/autoload.php';

try {
    $config = require __DIR__ . '/../config/cinema/app.php';
    $mailConfig = require __DIR__ . '/../config/cinema/mail.php';
    $mailer = SymfonyMailer::fromConfig($mailConfig, $config['app_env'], $mailConfig['from_name']);
    $vault = TokenVault::fromKeySpec($config['app_keys']);
} catch (Throwable) {
    fwrite(STDERR, "[worker] cấu hình mail/keys không hợp lệ\n");
    exit(2);
}

try {
    $database = new Database(require __DIR__ . '/../config/cinema/database.php');
    $email = new BookingConfirmedEmail($database, $config['app_url'], $config['app_name'], $config['timezone']);
    $worker = new OutboxWorker($database, $vault, $mailer, $email);
    while (true) {
        $counts = ['claimed' => 0, 'sent' => 0, 'retried' => 0, 'dead' => 0, 'lost' => 0];
        for ($index = 0; $index < $limit; $index++) {
            $result = $worker->runOnce(1);
            foreach ($result as $outcome => $count) {
                $counts[$outcome] += $count;
            }
            if (!workerWriteHeartbeat($heartbeat)) {
                fwrite(STDERR, "[worker] không ghi được heartbeat\n");
                exit(1);
            }
            if ($result['claimed'] === 0) {
                break;
            }
        }
        if ($counts['claimed'] > 0) {
            fwrite(
                STDOUT,
                "[worker] claimed={$counts['claimed']} sent={$counts['sent']} retried={$counts['retried']}"
                . " dead={$counts['dead']} lost={$counts['lost']}\n"
            );
        }
        if (isset($options['once'])) {
            exit(0);
        }
        if ($counts['claimed'] === 0) {
            sleep(5);
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, '[worker] lỗi outbox: ' . get_class($error) . "\n");
    exit(1);
}
