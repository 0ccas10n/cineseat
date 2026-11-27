<?php

declare(strict_types=1);

namespace App\Tests\Feature\Payment;

use App\Services\Payment\BookingMailQueue;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\BookingMailJobs;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\TestCase;
use PDOException;

/**
 * Job email không được biến mất khi chưa gửi: ghi `failed_jobs` lỗi hoặc mất ACK lúc giữ job đều để job ở lại
 * hàng để thử tiếp. Chỉ chạy trên verify stack.
 */
final class MailQueueDurabilityTest extends TestCase
{
    use OutboxFixtureTrait;

    /** @var list<string> */
    private array $blockerUuids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOutboxFixture();
        $waiting = (int) $this->pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
        $this->assertSame(0, $waiting, 'Worker trong test sẽ lấy cả job ngoài fixture.');
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->blockerUuids as $uuid) {
                $this->pdo->prepare('DELETE FROM failed_jobs WHERE uuid = ?')->execute([$uuid]);
            }
            $this->tearDownOutboxFixture('MailQueueDurabilityTest');
        } finally {
            parent::tearDown();
        }
    }

    public function test_job_stays_queued_until_the_failed_jobs_row_is_written(): void
    {
        $bookingId = (int) $this->confirmedBooking()['booking']['id'];
        BookingMailJobs::delete($this->pdo, [$bookingId]);
        (new BookingMailQueue(LaravelConnection::on($this->pdo)))->push($bookingId, random_bytes(64), 'k1');
        $row = BookingMailJobs::of($this->pdo, $bookingId)[0]['row'];
        $uuid = json_decode($row['payload'], true)['uuid'];
        // Lượt cuối cùng; hàng cùng uuid làm lệnh ghi `failed_jobs` lỗi vì khóa duy nhất.
        $this->pdo->prepare('UPDATE jobs SET attempts = 5 WHERE id = ?')->execute([$row['id']]);
        $this->pdo->prepare(
            "INSERT INTO failed_jobs (uuid, connection, queue, payload, exception, failed_at)
             VALUES (?, 'database', 'default', '{}', 'blocker', UTC_TIMESTAMP())"
        )->execute([$uuid]);
        $this->blockerUuids[] = $uuid;

        $this->work();

        $jobs = BookingMailJobs::of($this->pdo, $bookingId);
        $this->assertCount(1, $jobs, 'Chưa ghi được failed_jobs thì job phải còn trong hàng.');
        $this->assertSame(6, (int) $jobs[0]['row']['attempts']);
        $this->assertNotNull($jobs[0]['row']['reserved_at']);

        $this->pdo->prepare('DELETE FROM failed_jobs WHERE uuid = ?')->execute([$uuid]);
        $this->pdo->prepare('UPDATE jobs SET reserved_at = ? WHERE id = ?')
            ->execute([time() - BookingMailQueue::RETRY_AFTER_SECONDS - 1, $jobs[0]['row']['id']]);
        $this->work();

        $this->assertSame([], BookingMailJobs::of($this->pdo, $bookingId));
        $failed = BookingMailJobs::of($this->pdo, $bookingId, 'failed_jobs');
        $this->assertCount(1, $failed);
        $this->assertSame($uuid, $failed[0]['row']['uuid']);
    }

    public function test_lost_commit_ack_while_reserving_keeps_the_job(): void
    {
        $fixture = $this->confirmedBooking();
        $bookingId = (int) $fixture['booking']['id'];
        $fault = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD')
        );
        app('db')->connection()->setPdo($fault);
        $fault->failNextCommit('commit_then_throw');
        $queue = app('queue')->connection('database');
        $caught = null;
        try {
            $queue->pop();
        } catch (PDOException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'Mất ACK phải ném ra worker.');
        $jobs = BookingMailJobs::of($this->pdo, $bookingId);
        $this->assertCount(1, $jobs, 'Job còn lượt thử phải ở lại hàng.');
        $this->assertSame(1, (int) $jobs[0]['row']['attempts']);
        $this->assertSame([], BookingMailJobs::of($this->pdo, $bookingId, 'failed_jobs'));

        $this->pdo->prepare('UPDATE jobs SET reserved_at = ? WHERE id = ?')
            ->execute([time() - BookingMailQueue::RETRY_AFTER_SECONDS - 1, $jobs[0]['row']['id']]);
        $again = $queue->pop();
        $this->assertNotNull($again);
        $this->assertSame(2, $again->attempts());
    }

    private function work(): void
    {
        $process = proc_open(
            [PHP_BINARY, base_path('artisan'), 'queue:work', 'database', '--once', '--sleep=0'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            ['CINEMA_APP_KEYS' => $this->tokenKeySpec, 'CINEMA_MAIL_DSN' => 'smtp://mailpit:1025'] + getenv()
        );
        $this->assertIsResource($process);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);
    }
}
