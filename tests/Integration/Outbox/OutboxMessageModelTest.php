<?php

declare(strict_types=1);

namespace App\Tests\Integration\Outbox;

use App\Core\Database;
use App\Legacy\Models\OutboxMessage;
use PHPUnit\Framework\TestCase;

/** @group integration */
final class OutboxMessageModelTest extends TestCase
{
    use OutboxFixtureTrait;

    private OutboxMessage $model;

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
        $this->model = new OutboxMessage(new Database(null, $this->pdo));
    }

    protected function tearDown(): void
    {
        $this->tearDownOutboxFixture(self::class);
    }

    public function testLockNextDueSkipsRowLockedByOtherConnection(): void
    {
        $first = $this->insertTestMessage('booking_confirmed', 0, '{}', 0);
        $second = $this->insertTestMessage('booking_confirmed', 0, '{}', 1);
        $otherPdo = $this->secondPdo();
        $otherPdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $otherModel = new OutboxMessage(new Database(null, $otherPdo));
        $now = $this->at($this->dbNow());

        $this->pdo->beginTransaction();
        try {
            $this->assertSame($first, $this->model->lockNextDue($now)['id'] ?? null);
            $otherPdo->beginTransaction();
            try {
                $started = hrtime(true);
                $row = $otherModel->lockNextDue($now);
                $this->assertSame($second, $row['id'] ?? null);
                $this->assertLessThan(1_000_000_000, hrtime(true) - $started);
            } finally {
                $otherPdo->rollBack();
            }
        } finally {
            $this->pdo->rollBack();
        }
    }

    public function testLockNextDueSelectsDueAndExpiredLeaseOnly(): void
    {
        $future = $this->insertTestMessage('booking_confirmed', 0, '{}', 0);
        $live = $this->insertTestMessage('booking_confirmed', 0, '{}', 1);
        $sent = $this->insertTestMessage('booking_confirmed', 0, '{}', 2);
        $dead = $this->insertTestMessage('booking_confirmed', 0, '{}', 3);
        $expired = $this->insertTestMessage('booking_confirmed', 0, '{}', 4);
        $this->pdo->prepare('UPDATE outbox_messages SET available_at = UTC_TIMESTAMP(6) + INTERVAL 1 HOUR WHERE id = ?')
            ->execute([$future]);
        $this->pdo->prepare(
            "UPDATE outbox_messages SET status = 'processing', locked_by = 'fixture',
                    locked_until = UTC_TIMESTAMP(6) + INTERVAL 1 HOUR WHERE id = ?"
        )->execute([$live]);
        $this->pdo->prepare(
            "UPDATE outbox_messages SET status = 'processing', locked_by = 'fixture',
                    locked_until = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE id = ?"
        )->execute([$expired]);
        $setStatus = $this->pdo->prepare('UPDATE outbox_messages SET status = ? WHERE id = ?');
        $setStatus->execute(['sent', $sent]);
        $setStatus->execute(['dead', $dead]);

        $dbNow = $this->dbNow();
        $now = $this->at($dbNow);
        $this->pdo->beginTransaction();
        try {
            $this->assertSame($expired, $this->model->lockNextDue($now)['id'] ?? null);
            $this->assertSame(1, $this->model->markClaimed($expired, 'owner-test', $this->at($dbNow->modify('+1 hour'))));
            $this->assertNull($this->model->lockNextDue($now));
        } finally {
            $this->pdo->rollBack();
        }
    }

    public function testMarkClaimedIncrementsAttemptsAndSetsLease(): void
    {
        $id = $this->insertTestMessage('booking_confirmed', 0, '{}', 0);
        $owner = bin2hex(random_bytes(16));
        $now = $this->dbNow();
        $leaseUntil = $this->at($now->modify('+120 seconds'));

        $this->pdo->beginTransaction();
        try {
            $this->assertSame($id, $this->model->lockNextDue($this->at($now))['id'] ?? null);
            $this->assertSame(1, $this->model->markClaimed($id, $owner, $leaseUntil));
            $row = $this->model->findById($id);
            $this->assertSame('processing', $row['status']);
            $this->assertSame(1, (int) $row['attempts']);
            $this->assertSame($owner, $row['locked_by']);
            $this->assertSame($leaseUntil, $row['locked_until']);
        } finally {
            $this->pdo->rollBack();
        }
    }

    public function testFencedUpdatesRejectStaleOwnerOrAttempts(): void
    {
        $now = $this->dbNow();
        $nowSql = $this->at($now);
        $lease = $this->at($now->modify('+120 seconds'));
        $heartbeat = $this->at($now->modify('+121 seconds'));
        $retry = $this->at($now->modify('+60 seconds'));
        $updates = [
            'extendLease' => fn (int $id, string $owner, int $attempts): int =>
                $this->model->extendLease($id, $owner, $attempts, $nowSql, $heartbeat),
            'markSent' => fn (int $id, string $owner, int $attempts): int =>
                $this->model->markSent($id, $owner, $attempts, 'provider-id', $nowSql),
            'markRetry' => fn (int $id, string $owner, int $attempts): int =>
                $this->model->markRetry($id, $owner, $attempts, $retry, 'mail_timeout'),
            'markDead' => fn (int $id, string $owner, int $attempts): int =>
                $this->model->markDead($id, $owner, $attempts, 'mail_timeout'),
        ];

        foreach ($updates as $operation => $update) {
            $id = $this->insertTestMessage('booking_confirmed', 0, '{}', 0);
            $this->pdo->beginTransaction();
            try {
                $this->assertSame($id, $this->model->lockNextDue($nowSql)['id'] ?? null);
                $this->assertSame(1, $this->model->markClaimed($id, 'worker-a', $nowSql));
                $this->assertSame($id, $this->model->lockNextDue($nowSql)['id'] ?? null);
                $this->assertSame(1, $this->model->markClaimed($id, 'worker-b', $lease));
                $before = $this->model->findById($id);
                foreach ([['worker-a', 1], ['worker-a', 2], ['worker-b', 1]] as [$owner, $attempts]) {
                    $this->assertSame(0, $update($id, $owner, $attempts), $operation);
                    $this->assertSame($before, $this->model->findById($id), $operation);
                }
                $this->assertSame(1, $update($id, 'worker-b', 2), $operation);
            } finally {
                $this->pdo->rollBack();
                $this->pdo->prepare("UPDATE outbox_messages SET status = 'dead' WHERE id = ?")->execute([$id]);
            }
        }
    }

    public function testExtendLeaseFailsWhenLeaseExpired(): void
    {
        $id = $this->insertTestMessage('booking_confirmed', 0, '{}', 0);
        $now = $this->dbNow();
        $nowSql = $this->at($now);
        $newLease = $this->at($now->modify('+120 seconds'));

        $this->pdo->beginTransaction();
        try {
            $this->assertSame($id, $this->model->lockNextDue($nowSql)['id'] ?? null);
            $this->assertSame(1, $this->model->markClaimed($id, 'worker-a', $nowSql));
            $this->assertSame($id, $this->model->lockNextDue($nowSql)['id'] ?? null);
            $this->assertSame(1, $this->model->markClaimed($id, 'worker-b', $nowSql));
            $this->assertSame(0, $this->model->extendLease($id, 'worker-b', 2, $nowSql, $newLease));
        } finally {
            $this->pdo->rollBack();
        }
    }
}
