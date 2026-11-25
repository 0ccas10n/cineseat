<?php

declare(strict_types=1);

namespace App\Tests\Integration\Outbox;

use App\Contracts\Mail\MailMessage;
use App\Core\Database;
use App\Legacy\Models\OutboxMessage;
use App\Services\Outbox\BookingConfirmedEmail;
use App\Services\Outbox\OutboxWorker;
use App\Tests\Support\FakeMailer;
use App\Tests\Support\FaultInjectingPdo;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @group integration */
final class OutboxWorkerTest extends TestCase
{
    use OutboxFixtureTrait;

    private OutboxMessage $messages;
    private FakeMailer $mailer;
    private OutboxWorker $worker;

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
        $this->messages = new OutboxMessage(new Database(null, $this->pdo));
        $this->mailer = new FakeMailer();
        $this->worker = $this->makeWorker($this->pdo, $this->mailer);
    }

    protected function tearDown(): void
    {
        $this->tearDownOutboxFixture(self::class);
    }

    public function testSendsBookingConfirmedOnceAndMarksSent(): void
    {
        ['booking' => $booking, 'message' => $message] = $this->confirmedBooking();
        $id = (int) $message['id'];
        $this->assertSame(
            ['claimed' => 1, 'sent' => 1, 'retried' => 0, 'dead' => 0, 'lost' => 0],
            $this->runOwnedBatch($this->worker)
        );
        $this->assertCount(1, $this->mailer->sent);
        $this->assertSame($booking['customer_email'], $this->mailer->sent[0]->toEmail);

        $row = $this->messages->findById($id);
        $this->assertSame('sent', $row['status']);
        $this->assertNotNull($row['sent_at']);
        $this->assertSame('fake-1', $row['provider_message_id']);
        $this->assertNull($row['locked_by']);
        $this->assertNull($row['locked_until']);
        $this->assertNull($row['last_error']);
        $this->assertSame(1, (int) $row['attempts']);
        $this->assertSame(0, $this->runOwnedBatch($this->worker)['claimed']);
        $this->assertCount(1, $this->mailer->sent);
    }

    public function testWorkerDoesNotIssueTokens(): void
    {
        ['booking' => $booking] = $this->confirmedBooking(seatCount: 2);
        $bookingId = (int) $booking['id'];
        $before = $this->bookingState($bookingId);
        $outboxCount = $this->bookingOutboxCount($bookingId);

        $this->assertSame(1, $this->runOwnedBatch($this->worker)['sent']);
        $this->assertSame($before, $this->bookingState($bookingId));
        $this->assertSame($outboxCount, $this->bookingOutboxCount($bookingId));
    }

    public function testClaimCommitReturningFalsePropagatesAndSkipsMailer(): void
    {
        ['message' => $message] = $this->confirmedBooking();
        $id = (int) $message['id'];
        $pdo = $this->faultPdo();
        $worker = $this->makeWorker($pdo, $this->mailer);
        $pdo->failNextCommit('rollback_then_false');
        $this->assertNoForeignDueOutbox();

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('PDO::commit() returned false.');
        try {
            $worker->runOnce(1);
        } finally {
            $this->assertSame([], $this->mailer->sent);
            $row = $this->messages->findById($id);
            $this->assertSame('pending', $row['status']);
            $this->assertSame(0, (int) $row['attempts']);
            $this->assertNull($row['locked_by']);
        }
    }

    public function testClaimRollbackReturningFalsePropagates(): void
    {
        $pdo = $this->faultPdo();
        $worker = $this->makeWorker($pdo, $this->mailer);
        $pdo->failNextRollback(true);
        $this->assertNoForeignDueOutbox();

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('PDO::rollBack() returned false.');
        try {
            $worker->runOnce(1);
        } finally {
            $this->assertSame([], $this->mailer->sent);
        }
    }

    public function testSendHappensOutsideTransaction(): void
    {
        $this->confirmedBooking();
        $called = false;
        $this->mailer->onSend(function (MailMessage $message) use (&$called): void {
            $called = true;
            $this->assertFalse($this->pdo->inTransaction());
        });

        $this->runOwnedBatch($this->worker);
        $this->assertTrue($called, 'Worker phải gọi mailer để kiểm tra transaction tại thời điểm gửi.');
    }

    public function testMailerFailureBacksOffWithoutTouchingBooking(): void
    {
        ['booking' => $booking, 'message' => $message] = $this->confirmedBooking();
        $id = (int) $message['id'];
        $bookingId = (int) $booking['id'];
        $this->mailer->failNext(1, 'timeout');
        $before = $this->bookingState($bookingId);
        $earliest = $this->at($this->dbNow()->modify('+60 seconds'));

        $counts = $this->runOwnedBatch($this->worker);

        $latest = $this->at($this->dbNow()->modify('+60 seconds'));
        $row = $this->messages->findById($id);
        $this->assertSame('mail_timeout', $row['last_error']);
        $this->assertSame('pending', $row['status']);
        $this->assertSame(1, (int) $row['attempts']);
        $this->assertSame(['claimed' => 1, 'sent' => 0, 'retried' => 1, 'dead' => 0, 'lost' => 0], $counts);
        $this->assertNull($row['locked_by']);
        $this->assertNull($row['locked_until']);
        $this->assertGreaterThanOrEqual($earliest, $row['available_at']);
        $this->assertLessThanOrEqual($latest, $row['available_at']);
        $this->assertSame($before, $this->bookingState($bookingId));
    }

    public function testBackoffSequenceThenDead(): void
    {
        ['message' => $message] = $this->confirmedBooking();
        $id = (int) $message['id'];
        $this->mailer->failNext(6, 'transport');
        $makeDue = $this->pdo->prepare(
            "UPDATE outbox_messages SET available_at = '2000-01-01 00:00:00.000000' WHERE id = ?"
        );

        foreach ([60, 300, 900, 3600, 14400] as $index => $seconds) {
            $makeDue->execute([$id]);
            $earliest = $this->at($this->dbNow()->modify("+{$seconds} seconds"));
            $counts = $this->runOwnedBatch($this->worker);
            $latest = $this->at($this->dbNow()->modify("+{$seconds} seconds"));
            $row = $this->messages->findById($id);

            $this->assertSame(1, $counts['retried']);
            $this->assertSame('pending', $row['status']);
            $this->assertSame($index + 1, (int) $row['attempts']);
            $this->assertSame('mail_transport', $row['last_error']);
            $this->assertGreaterThanOrEqual($earliest, $row['available_at']);
            $this->assertLessThanOrEqual($latest, $row['available_at']);
        }
        $makeDue->execute([$id]);
        $this->assertSame(1, $this->runOwnedBatch($this->worker)['dead']);
        $row = $this->messages->findById($id);
        $this->assertSame('dead', $row['status']);
        $this->assertSame(6, (int) $row['attempts']);
        $this->assertSame('mail_transport', $row['last_error']);
        $this->assertSame(0, $this->runOwnedBatch($this->worker)['claimed']);
    }

    public function testStaleWorkerCannotOverwriteAfterTakeover(): void
    {
        ['message' => $message] = $this->confirmedBooking();
        $id = (int) $message['id'];
        $otherMailer = new FakeMailer();
        // Tách ID nhà cung cấp của A và B để phát hiện A ghi đè kết quả của B.
        $this->mailer->send(new MailMessage('fixture@example.com', 'Fixture', 'Fixture', '<p>Fixture</p>', 'Fixture'));
        $this->mailer->sent = [];
        $otherWorker = $this->makeWorker($this->secondPdo(), $otherMailer);
        $this->mailer->onSend(function (MailMessage $message) use ($id, $otherWorker): void {
            $this->pdo->prepare(
                'UPDATE outbox_messages SET locked_until = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE id = ?'
            )->execute([$id]);
            $this->assertSame(
                ['claimed' => 1, 'sent' => 1, 'retried' => 0, 'dead' => 0, 'lost' => 0],
                $this->runOwnedBatch($otherWorker)
            );
        });

        $this->assertSame(
            ['claimed' => 1, 'sent' => 0, 'retried' => 0, 'dead' => 0, 'lost' => 1],
            $this->runOwnedBatch($this->worker)
        );
        $row = $this->messages->findById($id);
        $this->assertSame('sent', $row['status']);
        $this->assertSame(2, (int) $row['attempts']);
        $this->assertSame('fake-1', $row['provider_message_id']);
        $this->assertSame(
            2,
            count($this->mailer->sent) + count($otherMailer->sent),
            'At-least-once: cả A và B đều gửi.'
        );
    }

    public function testUndecryptableMessageDoesNotBlockNextMessage(): void
    {
        $bad = $this->confirmedBooking();
        $good = $this->confirmedBooking(availableOffsetSeconds: 1);
        $badId = (int) $bad['message']['id'];
        $this->pdo->prepare("UPDATE outbox_messages SET key_id = 'kx' WHERE id = ?")->execute([$badId]);

        $this->assertSame(
            ['claimed' => 2, 'sent' => 1, 'retried' => 1, 'dead' => 0, 'lost' => 0],
            $this->runOwnedBatch($this->worker)
        );
        $row = $this->messages->findById($badId);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('decrypt_failed', $row['last_error']);
        $sensitive = [
            $bad['booking']['customer_email'],
            $bad['payload']['accessToken'],
            $bad['payload']['tickets'][0]['rawToken'],
            bin2hex($bad['message']['payload_ciphertext']),
        ];
        foreach ($sensitive as $value) {
            $this->assertFalse(str_contains($row['last_error'], $value), 'last_error chứa dữ liệu fixture nhạy cảm.');
        }
        $this->assertSame('sent', $this->messages->findById((int) $good['message']['id'])['status']);
        $this->assertCount(1, $this->mailer->sent);
        $this->assertSame($good['booking']['customer_email'], $this->mailer->sent[0]->toEmail);
    }

    public function testUnsupportedEventIsRetriedThenDead(): void
    {
        $id = $this->insertTestMessage('other', 0, '{}', 0);
        $this->assertSame(1, $this->runOwnedBatch($this->worker)['retried']);
        $row = $this->messages->findById($id);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('unsupported_event', $row['last_error']);
        $this->pdo->prepare(
            "UPDATE outbox_messages SET attempts = 5, available_at = '2000-01-01 00:00:00.000000' WHERE id = ?"
        )->execute([$id]);

        $this->assertSame(1, $this->runOwnedBatch($this->worker)['dead']);
        $row = $this->messages->findById($id);
        $this->assertSame('dead', $row['status']);
        $this->assertSame('unsupported_event', $row['last_error']);
        $this->assertSame([], $this->mailer->sent);
    }

    #[DataProvider('badLimits')]
    public function testRunOnceRejectsBadLimit(int $limit): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->worker->runOnce($limit);
    }

    /** @return list<array{int}> */
    public static function badLimits(): array
    {
        return [[0], [51]];
    }

    private function faultPdo(): FaultInjectingPdo
    {
        $pdo = new FaultInjectingPdo(
            sprintf(
                'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
                getenv('CINEMA_DB_HOST') ?: 'db',
                getenv('CINEMA_DB_PORT') ?: '3306'
            ),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $identity = $pdo->query('SELECT DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid')->fetch(PDO::FETCH_NUM);
        $this->assertSame(
            ['cinema_booking_test', 'cinema_app@%', '8.4.11', getenv('CINEMA_VERIFY_SERVER_UUID')],
            $identity
        );

        return $pdo;
    }

    private function makeWorker(PDO $pdo, FakeMailer $mailer): OutboxWorker
    {
        $database = new Database(null, $pdo);
        $config = require dirname(__DIR__, 3) . '/config/cinema/app.php';

        return new OutboxWorker(
            $database,
            $this->tokenVault,
            $mailer,
            new BookingConfirmedEmail($database, $config['app_url'], $config['app_name'], $config['timezone'])
        );
    }

    /** @return array{claimed:int,sent:int,retried:int,dead:int,lost:int} */
    private function runOwnedBatch(OutboxWorker $worker): array
    {
        $this->assertNoForeignDueOutbox();
        $before = $this->pdo->query('SELECT id, attempts FROM outbox_messages')->fetchAll(PDO::FETCH_KEY_PAIR);
        $counts = $worker->runOnce(count($this->outboxIds));
        $after = $this->pdo->query('SELECT id, attempts FROM outbox_messages')->fetchAll(PDO::FETCH_KEY_PAIR);
        $claimedIds = array_keys(array_diff_assoc($after, $before));
        $this->assertSame([], array_values(array_diff($claimedIds, $this->outboxIds)), 'Worker claim ngoài fixture.');

        return $counts;
    }

    /** @return array<string,mixed> */
    private function bookingState(int $bookingId): array
    {
        $state = [];
        $keys = ['bookings' => 'id', 'tickets' => 'booking_id', 'booking_access_tokens' => 'booking_id'];
        foreach ($keys as $table => $key) {
            $statement = $this->pdo->prepare("SELECT * FROM {$table} WHERE {$key} = ? ORDER BY id");
            $statement->execute([$bookingId]);
            $state[$table] = $statement->fetchAll();
        }

        return $state;
    }

    private function bookingOutboxCount(int $bookingId): int
    {
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) FROM outbox_messages WHERE aggregate_type = 'booking' AND aggregate_id = ?"
        );
        $statement->execute([$bookingId]);

        return (int) $statement->fetchColumn();
    }
}
