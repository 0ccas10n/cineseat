<?php

declare(strict_types=1);

namespace App\Tests\Integration\Checkin;

use App\Services\Audit\AuditActor;
use App\Services\Crypto\TokenVault;
use App\Services\Ticket\TicketCheckinService;
use App\Services\Ticket\TicketQueries;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @group integration */
final class TicketCheckinServiceTest extends TestCase
{
    use OutboxFixtureTrait;

    /** @var list<int> */
    private array $auditTicketIds = [];
    private int $auditBaseline = 0;

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
        $this->auditBaseline = (int) $this->pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
    }

    protected function tearDown(): void
    {
        if ($this->cleanupBlocked !== null) {
            $this->fail('BLOCKED: ' . $this->cleanupBlocked);
        }
        try {
            foreach ($this->auditTicketIds as $id) {
                $this->pdo->prepare("DELETE FROM audit_logs WHERE entity_type = 'ticket' AND entity_id = ?
                    AND action = 'ticket.check_in'")->execute([$id]);
            }
        } finally {
            $this->tearDownOutboxFixture(self::class);
        }
        if (isset($this->pdo)) {
            $this->assertSame($this->auditBaseline, (int) $this->pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn());
        }
    }

    public function testLockForCheckinByHashReturnsDisplayFields(): void
    {
        $fixture = $this->confirmedBooking(seatCount: 2);
        $booking = $fixture['booking'];
        $items = $this->itemsOf((int) $booking['id']);
        $showtime = $this->pdo->prepare(
            'SELECT s.*, r.code AS room_code FROM showtimes s JOIN rooms r ON r.id = s.room_id WHERE s.id = ?'
        );
        $showtime->execute([$booking['showtime_id']]);
        $expected = $showtime->fetch();
        $this->assertIsArray($expected);

        $this->pdo->beginTransaction();
        foreach ($fixture['payload']['tickets'] as $index => $issued) {
            $row = $this->ticketQueries()->lockForCheckinByHash(TokenVault::hashToken($issued['rawToken']));
            $this->assertIsArray($row);
            $this->assertSame($issued['ticketId'], (int) $row['id']);
            $this->assertSame((int) $booking['id'], (int) $row['booking_id']);
            $this->assertSame($booking['public_code'], $row['public_code']);
            $this->assertSame('issued', $row['state']);
            $this->assertNull($row['checked_in_at']);
            $this->assertSame('confirmed', $row['booking_status']);
            $this->assertSame('open', $row['showtime_status']);
            $this->assertSame($items[$index]['seat_code_snapshot'], $row['seat_code_snapshot']);
            foreach (['starts_at', 'ends_at', 'movie_title_snapshot', 'room_code'] as $field) {
                $this->assertSame($expected[$field], $row[$field]);
            }
        }
        $this->assertTrue($this->pdo->rollBack());
    }

    public function testLockForCheckinUnknownHashReturnsNull(): void
    {
        $this->pdo->beginTransaction();
        $this->assertNull($this->ticketQueries()->lockForCheckinByHash(random_bytes(32)));
        $this->assertTrue($this->pdo->rollBack());
    }

    public function testLockRejectsWrongHashLength(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->ticketQueries()->lockForCheckinByHash(random_bytes(31));
    }

    public function testMarkCheckedInOnlyFromIssued(): void
    {
        $fixture = $this->confirmedBooking(seatCount: 2);
        [$issued, $void] = $fixture['payload']['tickets'];
        $userId = $this->makeCustomer()['userId'];
        $now = $this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        $this->pdo->prepare("UPDATE tickets SET state = 'void' WHERE id = ?")->execute([$void['ticketId']]);

        $ticket = $this->ticketQueries();
        $this->assertSame(1, $ticket->markCheckedIn($issued['ticketId'], $userId, $now));
        $this->assertSame(0, $ticket->markCheckedIn($issued['ticketId'], $userId, $now));
        $this->assertSame(0, $ticket->markCheckedIn($void['ticketId'], $userId, $now));
        $stored = $this->pdo->prepare('SELECT state, checked_in_at, checked_in_by, updated_at FROM tickets WHERE id = ?');
        $stored->execute([$issued['ticketId']]);
        $this->assertSame(['checked_in', $now, $userId, $now], $stored->fetch(PDO::FETCH_NUM));
    }

    public function testMarkCheckedInDoesNotOverwriteCheckedInOrVoidTicket(): void
    {
        $fixture = $this->confirmedBooking(seatCount: 2);
        [$used, $void] = $fixture['payload']['tickets'];
        $first = $this->staffActor();
        $second = $this->staffActor();
        $firstTime = '2026-11-20 04:00:00.123456';
        $secondTime = '2026-11-20 04:01:00.654321';
        $model = $this->ticketQueries();
        $this->assertSame(1, $model->markCheckedIn($used['ticketId'], $first->userId, $firstTime));
        $this->pdo->prepare("UPDATE tickets SET state = 'void' WHERE id = ?")->execute([$void['ticketId']]);

        foreach ([$used['ticketId'], $void['ticketId']] as $id) {
            $before = $this->storedTicket($id);
            $changed = $model->markCheckedIn($id, $second->userId, $secondTime);
            $after = $this->storedTicket($id);
            foreach (['state', 'checked_in_at', 'checked_in_by'] as $field) {
                $this->assertSame($before[$field], $after[$field], $field);
            }
            $this->assertSame(0, $changed);
        }
    }

    public function testChecksInWithinWindowAndAudits(): void
    {
        [$ticket, $booking, $actor] = $this->scanFixture();
        $result = $this->service()->checkIn($ticket['rawToken'], $actor->userId, $actor);
        $this->assertSame('checked_in', $result['outcome']);
        $stored = $this->storedTicket($ticket['ticketId']);
        $this->assertSame('checked_in', $stored['state']);
        $this->assertSame($actor->userId, $stored['checked_in_by']);
        $this->assertNotNull($stored['checked_in_at']);
        $this->assertSame(substr($booking['public_code'], 0, 8), $result['ticket']['bookingCodeShort']);

        $audit = $this->ticketAudit($ticket['ticketId']);
        $this->assertCount(1, $audit);
        [$row] = $audit;
        $this->assertSame('ticket.check_in', $row['action']);
        $this->assertSame('ticket', $row['entity_type']);
        $this->assertSame('staff', $row['actor_kind']);
        $this->assertSame($actor->userId, $row['actor_user_id']);
        $this->assertSame($actor->requestId, $row['request_id']);
        $this->assertSame(['state' => 'issued'], json_decode($row['before_safe'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertEquals(
            ['state' => 'checked_in', 'checked_in_at' => $stored['checked_in_at']],
            json_decode($row['after_safe'], true, flags: JSON_THROW_ON_ERROR)
        );
    }

    public function testSecondScanIsAlreadyCheckedIn(): void
    {
        [$ticket, , $actor] = $this->scanFixture();
        $service = $this->service();
        $first = $service->checkIn($ticket['rawToken'], $actor->userId, $actor);
        $stored = $this->storedTicket($ticket['ticketId']);
        $second = $service->checkIn($ticket['rawToken'], $actor->userId, $actor);
        $this->assertSame('checked_in', $first['outcome']);
        $this->assertSame('already_checked_in', $second['outcome']);
        $this->assertMatchesRegularExpression('/\A\d\d\/\d\d\/\d{4} \d\d:\d\d\z/', $second['ticket']['checkedInAtLocal']);
        $this->assertSame($first['ticket']['checkedInAtLocal'], $second['ticket']['checkedInAtLocal']);
        $this->assertSame($stored, $this->storedTicket($ticket['ticketId']));
        $this->assertCount(1, $this->ticketAudit($ticket['ticketId']));
    }

    public function testConcurrentScansCheckInExactlyOnce(): void
    {
        [$ticket, , $actor] = $this->scanFixture();
        $workerActor = $this->staffActor();
        $coordinator = $this->faultPdo();
        $coordinatorId = (int) $coordinator->query('SELECT CONNECTION_ID()')->fetchColumn();
        $observer = $this->secondPdo();
        $process = null;
        $pipes = [];
        $workerId = null;
        $coordinator->afterExecute('/FROM tickets t\b.*FOR UPDATE/is', function () use (
            $ticket,
            $workerActor,
            $coordinatorId,
            $observer,
            &$process,
            &$pipes,
            &$workerId
        ): void {
            // B chỉ bắt đầu sau khi A đã giữ khóa từ câu SELECT của service thật.
            $workerCode = <<<'PHP'
                require 'vendor/autoload.php';
                [$token, $userId, $requestId] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
                $pdo = \App\Tests\Support\TestDatabase::fromConfig(require 'config/cinema/database.php')->pdo();
                $identity = $pdo->query('SELECT DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid')->fetch(\PDO::FETCH_NUM);
                if ($identity !== ['cinema_booking_test', 'cinema_app@%', '8.4.13', getenv('CINEMA_VERIFY_SERVER_UUID')]) {
                    exit(2);
                }
                $pdo->exec('SET SESSION innodb_lock_wait_timeout = 15');
                echo $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(), "\n";
                fflush(STDOUT);
                $actor = new \App\Services\Audit\AuditActor('staff', $userId, $requestId, null);
                $connection = \App\Tests\Support\LaravelConnection::on($pdo);
                $service = new \App\Services\Ticket\TicketCheckinService($connection, 'Asia/Ho_Chi_Minh');
                echo $service->checkIn($token, $userId, $actor)['outcome'], "\n";
                PHP;
            $this->cleanupBlocked = 'Chưa xác nhận các kết nối E03 đã nhả khóa.';
            $process = proc_open(
                [PHP_BINARY, '-d', 'zend.exception_ignore_args=1', '-r', $workerCode],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                dirname(__DIR__, 3)
            );
            $this->assertIsResource($process);
            fwrite($pipes[0], json_encode(
                [$ticket['rawToken'], $workerActor->userId, $workerActor->requestId],
                JSON_THROW_ON_ERROR
            ));
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 5);
            $ready = fgets($pipes[1]);
            $this->assertIsString($ready, 'Worker B chưa báo connection id.');
            $this->assertMatchesRegularExpression('/\A[1-9]\d*\n\z/', $ready);
            $workerId = (int) $ready;
            $waits = $observer->prepare(
                "SELECT COUNT(*) FROM performance_schema.data_lock_waits w
                 JOIN performance_schema.threads r ON r.THREAD_ID = w.REQUESTING_THREAD_ID
                 JOIN performance_schema.threads b ON b.THREAD_ID = w.BLOCKING_THREAD_ID
                 JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                 WHERE r.PROCESSLIST_ID = ? AND b.PROCESSLIST_ID = ?
                   AND l.OBJECT_SCHEMA = DATABASE() AND l.OBJECT_NAME = 'tickets' AND l.LOCK_TYPE = 'RECORD'"
            );
            $deadline = microtime(true) + 5;
            do {
                $waits->execute([$workerId, $coordinatorId]);
                if ((int) $waits->fetchColumn() > 0) {
                    return;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            $this->fail('Không quan sát được worker B chờ khóa vé của A.');
        });

        try {
            $first = $this->service($coordinator)->checkIn($ticket['rawToken'], $actor->userId, $actor);
            $this->assertSame('checked_in', $first['outcome']);
            $this->assertIsResource($pipes[1]);
            $this->assertSame("already_checked_in\n", fgets($pipes[1]));
        } finally {
            try {
                // Nhả khóa A trước khi đợi B, kể cả khi callback thất bại.
                if ($coordinator->inTransaction()) {
                    $this->assertTrue($coordinator->rollBack());
                }
                $this->assertFalse($coordinator->inTransaction());
            } finally {
                if (is_resource($process)) {
                    $deadline = microtime(true) + 2;
                    do {
                        $status = proc_get_status($process);
                        if (!$status['running']) {
                            break;
                        }
                        usleep(10000);
                    } while (microtime(true) < $deadline);
                    if ($status['running']) {
                        proc_terminate($process, 9);
                    }
                    foreach ($pipes as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    $exit = proc_close($process);
                }
            }
            if ($workerId !== null) {
                $active = $observer->prepare('SELECT COUNT(*) FROM performance_schema.threads WHERE PROCESSLIST_ID = ?');
                $deadline = microtime(true) + 2;
                do {
                    $active->execute([$workerId]);
                    $activeCount = $active->fetchColumn();
                    if ($activeCount === 0) {
                        $this->cleanupBlocked = null;
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                $this->assertSame(0, $activeCount, 'Chưa xác nhận kết nối worker E03 đã đóng.');
            }
        }

        $this->assertFalse($status['running']);
        $this->assertSame(0, $status['exitcode'] === -1 ? $exit : $status['exitcode']);
        $stored = $this->storedTicket($ticket['ticketId']);
        $this->assertSame($actor->userId, $stored['checked_in_by']);
        $this->assertCount(1, $this->ticketAudit($ticket['ticketId']));
    }

    public function testWindowUsesDbTimeAfterLock(): void
    {
        [$ticket, $booking, $actor] = $this->scanFixture();
        $showtimeId = (int) $booking['showtime_id'];
        $coordinator = $this->faultPdo();
        $service = $this->service($coordinator);
        $before = $this->storedTicket($ticket['ticketId']);
        $closed = $this->pdo->prepare('SELECT UTC_TIMESTAMP(6) > ends_at FROM showtimes WHERE id = ?');
        $coordinator->afterExecute('/FROM tickets t\b.*FOR UPDATE/is', function () use ($closed, $showtimeId): void {
            // Dừng service khi khóa đã có và đợi đồng hồ DB vượt qua giờ đóng.
            $closed->execute([$showtimeId]);
            $this->assertSame(0, $closed->fetchColumn(), 'Cửa sổ phải còn mở khi lấy khóa.');
            $deadline = hrtime(true) + 10_000_000_000;
            do {
                usleep(10000);
                $closed->execute([$showtimeId]);
                if ($closed->fetchColumn() === 1) {
                    return;
                }
            } while (hrtime(true) < $deadline);
            $this->fail('Đồng hồ DB chưa vượt qua giờ đóng cửa sổ check-in.');
        });

        $this->setShowtimeWindow($showtimeId, -1800, 5);
        $result = $service->checkIn($ticket['rawToken'], $actor->userId, $actor);

        $this->assertSame('not_in_window', $result['outcome']);
        $this->assertSame('issued', $before['state']);
        $this->assertSame($before, $this->storedTicket($ticket['ticketId']));
        $this->assertSame([], $this->ticketAudit($ticket['ticketId']));
    }

    public function testLockOnlyTicketRow(): void
    {
        [$ticket, , $actor] = $this->scanFixture();
        $coordinator = $this->faultPdo();
        $coordinatorId = (int) $coordinator->query('SELECT CONNECTION_ID()')->fetchColumn();
        $observer = $this->secondPdo();
        $recordLocks = [];
        $coordinator->afterExecute('/FROM tickets t\b.*FOR UPDATE/is', function () use (
            $coordinatorId,
            $observer,
            &$recordLocks
        ): void {
            $locks = $observer->prepare(
                'SELECT l.OBJECT_NAME, l.LOCK_MODE
                 FROM performance_schema.data_locks l
                 JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID
                 WHERE t.PROCESSLIST_ID = ? AND l.OBJECT_SCHEMA = DATABASE()
                   AND l.LOCK_TYPE = \'RECORD\' AND l.LOCK_STATUS = \'GRANTED\''
            );
            $locks->execute([$coordinatorId]);
            $recordLocks = $locks->fetchAll(PDO::FETCH_NUM);
        });

        $result = $this->service($coordinator)->checkIn($ticket['rawToken'], $actor->userId, $actor);

        $this->assertSame('checked_in', $result['outcome']);
        $this->assertSame(['tickets'], array_values(array_unique(array_column($recordLocks, 0))));
        $this->assertNotEmpty(
            array_filter($recordLocks, static fn (array $lock): bool => preg_match('/\AX(?:,|\z)/', $lock[1]) === 1),
            'Cần có record X-lock đã được cấp trên vé.'
        );
    }

    public function testOutsideWindowIsNotInWindow(): void
    {
        [$ticket, $booking, $actor] = $this->scanFixture();
        $showtimeId = (int) $booking['showtime_id'];
        $service = $this->service();
        $stored = $this->storedTicket($ticket['ticketId']);
        foreach ([[7200, 10800], [-3660, -60]] as [$start, $end]) {
            $this->setShowtimeWindow($showtimeId, $start, $end);
            $result = $service->checkIn($ticket['rawToken'], $actor->userId, $actor);
            $this->assertSame('not_in_window', $result['outcome']);
            $this->assertArrayHasKey('startsAtLocal', $result['ticket']);
            $this->assertArrayHasKey('windowOpensAtLocal', $result['ticket']);
            $this->assertSame($stored, $this->storedTicket($ticket['ticketId']));
            $this->assertSame([], $this->ticketAudit($ticket['ticketId']));
        }
        $this->setShowtimeWindow($showtimeId, 3599, 7200);
        $this->assertSame('checked_in', $service->checkIn($ticket['rawToken'], $actor->userId, $actor)['outcome']);
    }

    public function testVoidOrUnconfirmedOrCancelledIsTicketVoid(): void
    {
        [$ticket, $booking, $actor] = $this->scanFixture();
        $service = $this->service();
        $void = function () use ($ticket, $actor, $service): void {
            $before = $this->storedTicket($ticket['ticketId']);
            $this->assertSame('ticket_void', $service->checkIn($ticket['rawToken'], $actor->userId, $actor)['outcome']);
            $this->assertSame($before, $this->storedTicket($ticket['ticketId']));
            $this->assertSame([], $this->ticketAudit($ticket['ticketId']));
        };
        $this->pdo->prepare("UPDATE tickets SET state = 'void' WHERE id = ?")->execute([$ticket['ticketId']]);
        $void();
        $this->pdo->prepare("UPDATE tickets SET state = 'issued' WHERE id = ?")->execute([$ticket['ticketId']]);
        $this->pdo->prepare("UPDATE bookings SET status = 'cancelled', confirmed_payment_id = NULL WHERE id = ?")
            ->execute([$booking['id']]);
        $void();
        $this->pdo->prepare("UPDATE bookings SET status = 'confirmed', confirmed_payment_id = ? WHERE id = ?")
            ->execute([$booking['confirmed_payment_id'], $booking['id']]);
        $this->pdo->prepare("UPDATE showtimes SET status = 'cancelled' WHERE id = ?")->execute([$booking['showtime_id']]);
        $void();
        $this->pdo->prepare("UPDATE showtimes SET status = 'draft' WHERE id = ?")->execute([$booking['showtime_id']]);
        $void();
    }

    public function testUnknownOrMalformedTokenIsNotFound(): void
    {
        $pdo = $this->faultPdo();
        $service = $this->service($pdo);
        $actor = $this->staffActor();
        foreach ([str_repeat('x', 42), str_repeat('x', 44), ...array_map(fn ($c) => str_repeat('x', 42) . $c, ['+', '/', '='])] as $token) {
            $this->assertSame(['outcome' => 'ticket_not_found'], $service->checkIn($token, $actor->userId, $actor));
        }
        $this->assertSame(0, $pdo->executeCount('/\btickets\b/i'));
        $unknown = strtr(rtrim(base64_encode(random_bytes(32)), '='), '+/', '-_');
        $this->assertSame(['outcome' => 'ticket_not_found'], $service->checkIn($unknown, $actor->userId, $actor));
        $this->assertSame(1, $pdo->executeCount('/\btickets\b/i'));
        $this->assertFalse($pdo->inTransaction());
    }

    public static function auditRollbacks(): iterable
    {
        yield 'rollback đạt' => [false, 1205];
        // Rollback mất ACK: lỗi rollback nổi ra ngoài (vẫn là PDOException), connection bị bỏ.
        yield 'rollback mất ACK' => [true, 2013];
    }

    #[DataProvider('auditRollbacks')]
    public function testAuditFailureRollsBackCheckIn(bool $rollbackFails, int $driverCode): void
    {
        [$ticket, , $actor] = $this->scanFixture();
        $pdo = $this->faultPdo();
        $pdo->failExecute('/INSERT INTO audit_logs/i', 1, 1205);
        if ($rollbackFails) {
            $pdo->failNextRollback();
        }
        $connection = LaravelConnection::on($pdo);
        $service = new TicketCheckinService($connection, 'Asia/Ho_Chi_Minh');
        $before = $this->storedTicket($ticket['ticketId']);
        try {
            $service->checkIn($ticket['rawToken'], $actor->userId, $actor);
            $this->fail('Check-in phải báo lỗi khi INSERT audit thất bại.');
        } catch (PDOException $failure) {
            $this->assertSame($driverCode, $failure->errorInfo[1]);
        }
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame($before, $this->storedTicket($ticket['ticketId']));
        $this->assertSame([], $this->ticketAudit($ticket['ticketId']));
        // Cùng service, cùng connection: lượt quét sau phải chạy được.
        $this->assertSame('checked_in', $service->checkIn($ticket['rawToken'], $actor->userId, $actor)['outcome']);
        $this->assertCount(1, $this->ticketAudit($ticket['ticketId']));
    }

    public function testRawTokenNeverPersistedOrLogged(): void
    {
        [$ticket, , $actor] = $this->scanFixture();
        $log = tempnam(sys_get_temp_dir(), 'm5c-log-');
        $this->assertIsString($log);
        $previousLog = ini_set('error_log', $log);
        $this->assertIsString($previousLog);
        try {
            $result = $this->service()->checkIn($ticket['rawToken'], $actor->userId, $actor);
            $this->assertSame('checked_in', $result['outcome']);
            $stored = $this->storedTicket($ticket['ticketId']);
            unset($stored['qr_token_hash'], $stored['qr_token_ciphertext']);
            $this->assertCount(1, $this->ticketAudit($ticket['ticketId']));
            $data = json_encode([$stored, $this->ticketAudit($ticket['ticketId']), $result], JSON_THROW_ON_ERROR)
                . file_get_contents($log);
            $raw = $ticket['rawToken'];
            foreach (array_unique([$raw, base64_encode($raw), rawurlencode($raw)]) as $secret) {
                $this->assertFalse(str_contains($data, $secret), 'Có dữ liệu chứa token vé.');
            }
        } finally {
            ini_set('error_log', $previousLog);
            unlink($log);
        }
    }

    public static function callerTransactions(): iterable
    {
        yield 'Laravel' => [true];
        yield 'PDO' => [false];
    }

    #[DataProvider('callerTransactions')]
    public function test_caller_transaction_rejected(bool $throughLaravel): void
    {
        [$ticket, , $actor] = $this->scanFixture();
        $pdo = $this->faultPdo();
        $connection = LaravelConnection::on($pdo);
        $before = $this->storedTicket($ticket['ticketId']);
        $throughLaravel ? $connection->beginTransaction() : $pdo->beginTransaction();
        try {
            (new TicketCheckinService($connection, 'Asia/Ho_Chi_Minh'))
                ->checkIn($ticket['rawToken'], $actor->userId, $actor);
            $this->fail('Service phải từ chối transaction của caller.');
        } catch (LogicException) {
            $this->assertTrue($pdo->inTransaction(), 'Transaction của caller phải còn nguyên.');
            $this->assertSame(0, $pdo->executeCount('/\btickets\b/i'));
        } finally {
            $throughLaravel ? $connection->rollBack() : $pdo->rollBack();
        }
        $this->assertSame($before, $this->storedTicket($ticket['ticketId']));
        $this->assertSame([], $this->ticketAudit($ticket['ticketId']));
    }

    public function test_transaction_runs_read_committed_in_order(): void
    {
        [$ticket, , $actor] = $this->scanFixture();
        $pdo = $this->faultPdo();
        $result = $this->service($pdo)->checkIn($ticket['rawToken'], $actor->userId, $actor);
        $this->assertSame('checked_in', $result['outcome']);

        $patterns = [
            '/\ASET TRANSACTION ISOLATION LEVEL READ COMMITTED\z/',
            '/\ABEGIN\z/',
            '/FROM tickets t\b.*FOR UPDATE OF t/is',
            '/\ASELECT UTC_TIMESTAMP\(6\)/i',
            '/\A\s*UPDATE tickets SET state/i',
            '/INSERT INTO audit_logs/i',
            '/\ACOMMIT\z/',
        ];
        $events = $pdo->events();
        $this->assertCount(count($patterns), $events, implode(' | ', $events));
        foreach ($patterns as $index => $pattern) {
            $this->assertMatchesRegularExpression($pattern, $events[$index]);
        }
    }

    public function test_commit_failure_leaves_ticket_issued_and_drops_connection(): void
    {
        [$ticket, , $actor] = $this->scanFixture();
        $pdo = $this->faultPdo();
        $connection = LaravelConnection::on($pdo);
        $before = $this->storedTicket($ticket['ticketId']);
        $pdo->failNextCommit('throw_keep_open');
        try {
            (new TicketCheckinService($connection, 'Asia/Ho_Chi_Minh'))
                ->checkIn($ticket['rawToken'], $actor->userId, $actor);
            $this->fail('Commit lỗi phải nổi ra ngoài.');
        } catch (PDOException $failure) {
            $this->assertSame(2013, $failure->errorInfo[1]);
        }
        $this->assertFalse($pdo->inTransaction());
        $this->assertNull($connection->getRawPdo());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame($before, $this->storedTicket($ticket['ticketId']));
        $this->assertSame([], $this->ticketAudit($ticket['ticketId']));
    }

    public function test_commit_ack_lost_then_rescan_is_already_checked_in(): void
    {
        [$ticket, , $actor] = $this->scanFixture();
        $pdo = $this->faultPdo();
        $service = $this->service($pdo);
        $pdo->failNextCommit('commit_then_throw');
        try {
            $service->checkIn($ticket['rawToken'], $actor->userId, $actor);
            $this->fail('Mất ACK commit phải nổi ra ngoài.');
        } catch (PDOException $failure) {
            $this->assertSame(2013, $failure->errorInfo[1]);
        }
        // Cùng service: connection đã bỏ được nối lại ở lượt sau.
        $again = $service->checkIn($ticket['rawToken'], $actor->userId, $actor);
        $this->assertSame('already_checked_in', $again['outcome']);
        $this->assertCount(1, $this->ticketAudit($ticket['ticketId']));
    }

    public function test_deadlock_at_lock_is_one_attempt_and_next_scan_works(): void
    {
        [$ticket, , $actor] = $this->scanFixture();
        $pdo = $this->faultPdo();
        $service = $this->service($pdo);
        $before = $this->storedTicket($ticket['ticketId']);
        $pdo->failExecute('/FROM tickets t\b.*FOR UPDATE/is', 1, 1213, serverRollback: true);
        try {
            $service->checkIn($ticket['rawToken'], $actor->userId, $actor);
            $this->fail('Deadlock phải nổi ra ngoài.');
        } catch (PDOException $failure) {
            // Lỗi ra khỏi service là lỗi driver, không phải QueryException mang SQL và binding.
            $this->assertNotInstanceOf(QueryException::class, $failure);
            $this->assertSame($pdo->lastInjected(), $failure);
        }
        $this->assertSame(1, $pdo->executeCount('/FROM tickets t\b.*FOR UPDATE/is'));
        $this->assertSame($before, $this->storedTicket($ticket['ticketId']));
        $this->assertSame([], $this->ticketAudit($ticket['ticketId']));
        $this->assertSame('checked_in', $service->checkIn($ticket['rawToken'], $actor->userId, $actor)['outcome']);
    }

    public function test_window_edges_are_inclusive_to_the_microsecond(): void
    {
        $fixture = $this->confirmedBooking(seatCount: 2);
        [$first, $last] = $fixture['payload']['tickets'];
        $this->auditTicketIds[] = $first['ticketId'];
        $this->auditTicketIds[] = $last['ticketId'];
        $showtimeId = (int) $fixture['booking']['showtime_id'];
        $this->pdo->prepare(
            "UPDATE showtimes SET starts_at = '2030-01-01 12:00:00.500000', ends_at = '2030-01-01 14:00:00.500000',
                occupied_until = '2030-01-01 14:10:00.500000', sales_open_at = NULL, sales_close_at = NULL
             WHERE id = ?"
        )->execute([$showtimeId]);
        $actor = $this->staffActor();
        $pdo = $this->faultPdo();
        $service = $this->service($pdo);
        $scan = function (array $ticket, string $dbNow) use ($pdo, $service, $actor): string {
            $unix = (new DateTimeImmutable($dbNow, new DateTimeZone('UTC')))->format('U.u');
            $pdo->exec('SET SESSION timestamp = ' . $unix);
            // Đối chứng: đồng hồ của phiên DB đúng tới micro giây.
            $this->assertSame($dbNow, $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());

            return $service->checkIn($ticket['rawToken'], $actor->userId, $actor)['outcome'];
        };

        $this->assertSame('not_in_window', $scan($first, '2030-01-01 11:00:00.499999'));
        $this->assertSame('checked_in', $scan($first, '2030-01-01 11:00:00.500000'));
        $this->assertSame('not_in_window', $scan($last, '2030-01-01 14:00:00.500001'));
        $this->assertSame('checked_in', $scan($last, '2030-01-01 14:00:00.500000'));
        // Đã quét được xét trước cửa sổ; suất hủy được xét trước đã quét.
        $this->assertSame('already_checked_in', $scan($first, '2030-01-01 18:00:00.000000'));
        $this->pdo->prepare("UPDATE showtimes SET status = 'cancelled' WHERE id = ?")->execute([$showtimeId]);
        $this->assertSame('ticket_void', $scan($first, '2030-01-01 12:30:00.000000'));
        $this->assertCount(1, $this->ticketAudit($first['ticketId']));
    }

    private function service(?PDO $pdo = null): TicketCheckinService
    {
        return new TicketCheckinService(LaravelConnection::on($pdo ?? $this->pdo), 'Asia/Ho_Chi_Minh');
    }

    private function faultPdo(): FaultInjectingPdo
    {
        $config = require dirname(__DIR__, 3) . '/config/cinema/database.php';
        $pdo = new FaultInjectingPdo(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $config['host'],
                $config['port'],
                $config['name'],
                $config['charset']
            ),
            $config['user'],
            $config['password']
        );
        $identity = $pdo->query('SELECT DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid')->fetch(PDO::FETCH_NUM);
        $this->assertSame(
            ['cinema_booking_test', 'cinema_app@%', '8.4.13', getenv('CINEMA_VERIFY_SERVER_UUID')],
            $identity
        );

        return $pdo;
    }

    private function scanFixture(): array
    {
        $fixture = $this->confirmedBooking();
        $ticket = $fixture['payload']['tickets'][0];
        $this->auditTicketIds[] = $ticket['ticketId'];
        $booking = $fixture['booking'];
        $this->setShowtimeWindow((int) $booking['showtime_id'], 1800, 5400);

        return [$ticket, $booking, $this->staffActor()];
    }

    private function staffActor(): AuditActor
    {
        $userId = $this->seedUserFixture('m5c-' . bin2hex(random_bytes(8)) . '@example.com', roleCode: 'staff');
        $this->trackUserId($userId);

        return new AuditActor('staff', $userId, 'm5c-' . bin2hex(random_bytes(8)), null);
    }

    private function setShowtimeWindow(int $id, int $startOffset, int $endOffset): void
    {
        $this->pdo->prepare(
            'UPDATE showtimes SET starts_at = TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP(6)),
                ends_at = TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP(6)),
                occupied_until = TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP(6)),
                sales_open_at = NULL, sales_close_at = NULL WHERE id = ?'
        )->execute([$startOffset, $endOffset, $endOffset + 600, $id]);
    }

    private function storedTicket(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM tickets WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        $this->assertIsArray($row);

        return $row;
    }

    private function ticketAudit(int $id): array
    {
        $statement = $this->pdo->prepare("SELECT * FROM audit_logs WHERE entity_type = 'ticket' AND entity_id = ?");
        $statement->execute([$id]);

        return $statement->fetchAll();
    }

    private function ticketQueries(): TicketQueries
    {
        return new TicketQueries(LaravelConnection::on($this->pdo));
    }
}
