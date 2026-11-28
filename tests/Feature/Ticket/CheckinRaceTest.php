<?php

declare(strict_types=1);

namespace App\Tests\Feature\Ticket;

use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Review Focus 1 của P9: nhiều process cùng quét một vé thì đúng một lần check-in. Test giữ khóa hàng vé,
 * đợi MySQL báo mọi worker đang chờ khóa đó rồi mới nhả, nên các lượt quét chắc chắn chồng nhau.
 * Chỉ chạy trên verify stack.
 */
final class CheckinRaceTest extends TestCase
{
    use OutboxFixtureTrait;

    private const WORKERS = 8;

    private ?int $ticketId = null;
    /** Có giá trị khi chưa xác nhận được worker đã đóng connection: dọn fixture lúc đó có thể kẹt khóa. */
    private ?string $cleanupBlocked = null;

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
    }

    protected function tearDown(): void
    {
        if ($this->cleanupBlocked !== null) {
            $this->fail('BLOCKED: ' . $this->cleanupBlocked);
        }
        try {
            if ($this->ticketId !== null) {
                $this->pdo->prepare("DELETE FROM audit_logs WHERE entity_type = 'ticket' AND entity_id = ?
                    AND action = 'ticket.check_in'")->execute([$this->ticketId]);
            }
        } finally {
            $this->tearDownOutboxFixture('CheckinRaceTest');
        }
    }

    public function test_checkin_exactly_once_concurrent(): void
    {
        $fixture = $this->confirmedBooking();
        $ticket = $fixture['payload']['tickets'][0];
        $this->ticketId = (int) $ticket['ticketId'];
        $this->pdo->prepare(
            'UPDATE showtimes SET starts_at = TIMESTAMPADD(MINUTE, 30, UTC_TIMESTAMP(6)),
                ends_at = TIMESTAMPADD(MINUTE, 90, UTC_TIMESTAMP(6)),
                occupied_until = TIMESTAMPADD(MINUTE, 100, UTC_TIMESTAMP(6)),
                sales_open_at = NULL, sales_close_at = NULL WHERE id = ?'
        )->execute([$fixture['booking']['showtime_id']]);
        $staffIds = [];
        for ($index = 0; $index < self::WORKERS; ++$index) {
            $id = $this->seedUserFixture('p9-race-' . bin2hex(random_bytes(8)) . '@example.com', roleCode: 'staff');
            $this->trackUserId($id);
            $staffIds[] = $id;
        }

        $coordinator = $this->secondPdo();
        $observer = $this->secondPdo();
        $workers = [];
        $connectionIds = [];
        $outputs = [];
        $exits = [];
        $untrackedKill = false;
        $this->cleanupBlocked = 'Chưa xác nhận các worker race check-in đã nhả khóa.';
        try {
            $this->assertTrue($coordinator->beginTransaction());
            $lock = $coordinator->prepare('SELECT id FROM tickets WHERE id = ? FOR UPDATE');
            $lock->execute([$this->ticketId]);
            $this->assertSame($this->ticketId, (int) $lock->fetchColumn());

            foreach ($staffIds as $index => $userId) {
                $process = proc_open(
                    [PHP_BINARY, '-d', 'zend.exception_ignore_args=1', 'tests/Support/checkin_worker.php'],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
                    $pipes,
                    dirname(__DIR__, 3)
                );
                $this->assertIsResource($process);
                $workers[$index] = ['process' => $process, 'out' => $pipes[1], 'userId' => $userId];
                fwrite($pipes[0], json_encode(
                    [$ticket['rawToken'], $userId, 'p9-race-' . $index],
                    JSON_THROW_ON_ERROR
                ));
                fclose($pipes[0]);
            }
            foreach ($workers as $index => $worker) {
                stream_set_timeout($worker['out'], 60);
                $ready = fgets($worker['out']);
                $this->assertIsString($ready, "Worker $index chưa báo connection id.");
                $this->assertMatchesRegularExpression('/\A[1-9]\d*\n\z/', $ready);
                $connectionIds[$index] = (int) $ready;
            }
            $this->waitForLockWaiters($observer, $connectionIds);
        } finally {
            // Nhả khóa trước khi đợi worker, kể cả khi assert phía trên thất bại.
            if ($coordinator->inTransaction()) {
                $coordinator->rollBack();
            }
            foreach ($workers as $index => $worker) {
                $deadline = microtime(true) + 30;
                do {
                    $status = proc_get_status($worker['process']);
                    if (!$status['running']) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                if ($status['running']) {
                    proc_terminate($worker['process'], 9);
                }
                $rest = (string) stream_get_contents($worker['out']);
                // Vòng đọc connection id có thể dừng giữa chừng: lấy nốt id còn trong pipe.
                if (!isset($connectionIds[$index]) && preg_match('/\A([1-9]\d*)\n/', $rest, $match) === 1) {
                    $connectionIds[$index] = (int) $match[1];
                    $rest = substr($rest, strlen($match[0]));
                }
                $untrackedKill = $untrackedKill || ($status['running'] && !isset($connectionIds[$index]));
                $outputs[$index] = trim($rest);
                fclose($worker['out']);
                $closed = proc_close($worker['process']);
                $exits[$index] = $status['running'] || $status['exitcode'] === -1 ? $closed : $status['exitcode'];
            }
            // Worker bị kill mà không biết connection id: MySQL có thể còn giữ transaction của nó.
            if (!$untrackedKill) {
                $this->waitForConnectionsClosed($observer, $connectionIds);
            }
        }

        $this->assertSame(array_fill(0, self::WORKERS, 0), array_values($exits), implode(' | ', $outputs));
        $counts = array_count_values($outputs);
        ksort($counts);
        $this->assertSame(['already_checked_in' => self::WORKERS - 1, 'checked_in' => 1], $counts);
        $winner = $workers[array_search('checked_in', $outputs, true)]['userId'];

        $stored = $this->pdo->prepare('SELECT state, checked_in_by FROM tickets WHERE id = ?');
        $stored->execute([$this->ticketId]);
        $this->assertSame(['checked_in', $winner], $stored->fetch(PDO::FETCH_NUM));
        $audit = $this->pdo->prepare("SELECT actor_user_id FROM audit_logs
            WHERE entity_type = 'ticket' AND entity_id = ? AND action = 'ticket.check_in'");
        $audit->execute([$this->ticketId]);
        $this->assertSame([$winner], $audit->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param array<int,int> $connectionIds */
    private function waitForLockWaiters(PDO $observer, array $connectionIds): void
    {
        $waiting = $observer->prepare(
            "SELECT COUNT(DISTINCT r.PROCESSLIST_ID) FROM performance_schema.data_lock_waits w
             JOIN performance_schema.threads r ON r.THREAD_ID = w.REQUESTING_THREAD_ID
             JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
             WHERE l.OBJECT_SCHEMA = DATABASE() AND l.OBJECT_NAME = 'tickets'
               AND r.PROCESSLIST_ID IN (" . implode(',', array_fill(0, count($connectionIds), '?')) . ')'
        );
        $deadline = microtime(true) + 60;
        $count = 0;
        do {
            $waiting->execute(array_values($connectionIds));
            $count = (int) $waiting->fetchColumn();
            if ($count === self::WORKERS) {
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->fail("Chỉ thấy $count/" . self::WORKERS . ' worker chờ khóa vé.');
    }

    /** @param array<int,int> $connectionIds */
    private function waitForConnectionsClosed(PDO $observer, array $connectionIds): void
    {
        if ($connectionIds !== []) {
            $active = $observer->prepare('SELECT COUNT(*) FROM performance_schema.threads WHERE PROCESSLIST_ID IN ('
                . implode(',', array_fill(0, count($connectionIds), '?')) . ')');
            $deadline = microtime(true) + 10;
            do {
                $active->execute(array_values($connectionIds));
                if ((int) $active->fetchColumn() === 0) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            $active->execute(array_values($connectionIds));
            if ((int) $active->fetchColumn() !== 0) {
                return;
            }
        }
        $this->cleanupBlocked = null;
    }
}
