<?php

declare(strict_types=1);

/**
 * Worker race check-in (P9): một process, một connection, một lần quét.
 *
 * stdin: JSON `[token, staffUserId, requestId]`. stdout: connection id (một dòng, in trước khi quét) rồi
 * outcome, hoặc `worker_error: <class>` (không in message để token không lọt ra output).
 */

use App\Tests\Support\TestDatabase as Database;
use App\Services\Audit\AuditActor;
use App\Services\Ticket\TicketCheckinService;
use App\Tests\Support\LaravelConnection;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    [$token, $userId, $requestId] = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $pdo = Database::fromConfig(require dirname(__DIR__, 2) . '/config/cinema/database.php')->pdo();
    $identity = $pdo->query('SELECT DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid')->fetch(PDO::FETCH_NUM);
    if ($identity !== ['cinema_booking_test', 'cinema_app@%', '8.4.11', getenv('CINEMA_VERIFY_SERVER_UUID')]) {
        fwrite(STDOUT, "worker_error: identity\n");
        exit(2);
    }
    // Đủ dài để mọi worker kịp xếp hàng sau khóa của test trước khi nhả.
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 90');
    fwrite(STDOUT, $pdo->query('SELECT CONNECTION_ID()')->fetchColumn() . "\n");
    fflush(STDOUT);

    $service = new TicketCheckinService(LaravelConnection::on($pdo), 'Asia/Ho_Chi_Minh');
    $actor = new AuditActor('staff', $userId, $requestId, null);
    fwrite(STDOUT, $service->checkIn($token, $userId, $actor)['outcome'] . "\n");
} catch (Throwable $failure) {
    fwrite(STDOUT, 'worker_error: ' . $failure::class . "\n");
    exit(1);
}
