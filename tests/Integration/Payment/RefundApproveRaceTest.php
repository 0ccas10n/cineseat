<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use PHPUnit\Framework\TestCase;

/**
 * R02: hai admin duyệt cùng lúc hai yêu cầu trên một khoản thu. Coordinator giữ khóa suất cho tới khi cả hai
 * process cùng chờ ở đó, nên chắc chắn chúng chạy chồng nhau.
 *
 * @group integration
 */
final class RefundApproveRaceTest extends TestCase
{
    use RefundFixtureTrait;

    protected function setUp(): void
    {
        $this->setUpRefundFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownRefundFixture('RefundApproveRaceTest');
    }

    public function testConcurrentApproveKeepsSumWithinCapture(): void
    {
        $fx = $this->lateCapture();
        $this->pdo->prepare("INSERT INTO payment_reviews (transaction_id, reason, status, created_at, updated_at)
            VALUES (?, 'duplicate_capture', 'open', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))")->execute([$fx['id']]);
        $second = $this->forceRequested($fx['id'], 75000, (int) $this->pdo->lastInsertId());
        $admins = [$this->actor->userId, $this->makeCustomer()['userId']];

        $outcomes = $this->race($fx['showtimeId'], [$fx['refund'], $second], $admins);

        sort($outcomes);
        $this->assertSame(['approved', 'over_limit'], $outcomes);
        $statuses = array_column($this->refundsOf($fx['id']), 'status');
        sort($statuses);
        $this->assertSame(['approved', 'requested'], $statuses);
    }

    /**
     * @param list<int> $refundIds
     * @param list<int> $actorIds người duyệt của từng process
     * @return list<string>
     */
    private function race(int $showtimeId, array $refundIds, array $actorIds): array
    {
        $dir = sys_get_temp_dir() . '/refundrace-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $barrier = $dir . '/barrier';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT'));
        $workers = [];
        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare('SELECT id FROM showtimes WHERE id = ? FOR UPDATE')->execute([$showtimeId]);
            foreach ($refundIds as $i => $refundId) {
                $ready = "{$dir}/ready{$i}";
                $result = "{$dir}/result{$i}";
                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, dirname(__DIR__, 2) . '/Support/refund_worker.php', $dsn, (string) getenv('CINEMA_DB_USER'),
                        (string) $refundId, (string) $actorIds[$i], $barrier, $ready, $result],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    null,
                    [
                        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                        'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
                    ]
                );
                $this->assertIsResource($proc);
                $workers[] = compact('proc', 'pipes', 'ready', 'result');
            }
            $ids = [];
            $this->waitUntil(function () use ($workers, &$ids): bool {
                $ids = [];
                foreach ($workers as $worker) {
                    $ready = is_file($worker['ready']) ? json_decode((string) file_get_contents($worker['ready']), true) : null;
                    if (is_array($ready)) {
                        $ids[] = (int) $ready['connection_id'];
                    }
                }

                return count($ids) === count($workers);
            }, 'Worker không báo sẵn sàng.');
            file_put_contents($barrier, 'go');
            $waiting = $this->pdo->prepare(
                'SELECT COUNT(DISTINCT t.PROCESSLIST_ID) FROM performance_schema.data_lock_waits w
                 JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                 JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID
                 WHERE l.OBJECT_SCHEMA = DATABASE() AND l.OBJECT_NAME = \'showtimes\'
                   AND t.PROCESSLIST_ID IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')'
            );
            $this->waitUntil(function () use ($waiting, $ids): bool {
                $waiting->execute($ids);

                return (int) $waiting->fetchColumn() === count($ids);
            }, 'Chưa thấy đủ worker chờ khóa suất.');
            $this->pdo->commit();

            return array_map(function (array $worker): string {
                $this->waitUntil(static fn (): bool => !proc_get_status($worker['proc'])['running'], 'Worker timeout.');
                $outcome = json_decode((string) @file_get_contents($worker['result']), true);
                $this->assertIsArray($outcome);

                return (string) $outcome['outcome'];
            }, $workers);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach ($workers as $worker) {
                if (proc_get_status($worker['proc'])['running']) {
                    proc_terminate($worker['proc'], 9);
                }
                foreach ($worker['pipes'] as $pipe) {
                    fclose($pipe);
                }
                proc_close($worker['proc']);
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    private function waitUntil(callable $done, string $message): void
    {
        $deadline = microtime(true) + 30.0;
        while (!$done()) {
            if (microtime(true) > $deadline) {
                $this->fail($message);
            }
            usleep(5000);
        }
    }
}
