<?php

declare(strict_types=1);

namespace App\Tests\Feature\Payment;

use App\Services\Payment\BookingMailQueue;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\BookingMailJobs;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\QueueWorkerEnvironment;
use App\Tests\TestCase;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Event;
use PDOException;
use RuntimeException;
use Throwable;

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
        $this->block($uuid);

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
        $fault = $this->useFaultPdo();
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

    public function test_deadlock_while_deleting_writes_no_failed_row(): void
    {
        $bookingId = (int) $this->confirmedBooking()['booking']['id'];
        $fault = $this->useFaultPdo();
        $job = $this->popWithFailedJobLog();
        // InnoDB rollback cả transaction rồi mới trả lỗi; thông điệp thật để Laravel nhận ra deadlock.
        $fault->failExecute('/delete from `jobs`/', 1, 1213, true, 'Deadlock found when trying to get lock');
        $caught = null;
        try {
            $job->fail(new RuntimeException('hết lượt'));
        } catch (Throwable $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught);
        $this->assertSame([], BookingMailJobs::of($this->pdo, $bookingId, 'failed_jobs'));
        $this->assertCount(1, BookingMailJobs::of($this->pdo, $bookingId));
        $this->assertSame(0, app('db')->connection()->transactionLevel());
    }

    public function test_timeout_with_open_transaction_keeps_the_job_when_failed_write_fails(): void
    {
        $bookingId = (int) $this->confirmedBooking()['booking']['id'];
        $this->useFaultPdo();
        $job = $this->popWithFailedJobLog();
        $this->block(json_decode($job->getRawBody(), true)['uuid']);
        // Job quá giờ còn bỏ dở transaction của nó.
        app('db')->connection()->beginTransaction();
        $caught = null;
        try {
            $job->fail(new TimeoutExceededException('quá giờ'));
        } catch (Throwable $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught);
        $this->assertCount(1, BookingMailJobs::of($this->pdo, $bookingId));
        $this->assertSame(0, app('db')->connection()->transactionLevel());
    }

    /**
     * Lượt thử tính lúc giữ job: mất ACK đúng lượt giữ cuối thì job vào `failed_jobs` mà chưa gửi lượt đó
     * (không mất, gửi lại được bằng `queue:retry`).
     */
    public function test_lost_commit_ack_on_the_last_reservation_ends_in_failed_jobs(): void
    {
        $fixture = $this->confirmedBooking();
        $bookingId = (int) $fixture['booking']['id'];
        $this->pdo->prepare('UPDATE jobs SET attempts = 5 WHERE id = ?')->execute([$fixture['job']['row']['id']]);
        $this->useFaultPdo()->failNextCommit('commit_then_throw');
        try {
            app('queue')->connection('database')->pop();
            $this->fail('Mất ACK phải ném ra worker.');
        } catch (PDOException) {
        }
        $jobs = BookingMailJobs::of($this->pdo, $bookingId);
        $this->assertSame(6, (int) $jobs[0]['row']['attempts']);
        $this->pdo->prepare('UPDATE jobs SET reserved_at = ? WHERE id = ?')
            ->execute([time() - BookingMailQueue::RETRY_AFTER_SECONDS - 1, $jobs[0]['row']['id']]);

        $this->work();

        $this->assertSame([], BookingMailJobs::of($this->pdo, $bookingId));
        $failed = BookingMailJobs::of($this->pdo, $bookingId, 'failed_jobs');
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('MaxAttemptsExceededException', $failed[0]['row']['exception']);
    }

    private function useFaultPdo(): FaultInjectingPdo
    {
        $fault = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD')
        );
        app('db')->connection()->setPdo($fault);

        return $fault;
    }

    /** Giữ job như worker, kèm listener ghi `failed_jobs` giống `queue:work`. */
    private function popWithFailedJobLog(): Job
    {
        Event::listen(JobFailed::class, static function (JobFailed $event): void {
            app('queue.failer')->log($event->connectionName, $event->job->getQueue(), $event->job->getRawBody(), $event->exception);
        });
        $job = app('queue')->connection('database')->pop();
        $this->assertNotNull($job);

        return $job;
    }

    /** Hàng `failed_jobs` cùng uuid làm lần ghi sau lỗi vì khóa duy nhất. */
    private function block(string $uuid): void
    {
        $this->pdo->prepare(
            "INSERT INTO failed_jobs (uuid, connection, queue, payload, exception, failed_at)
             VALUES (?, 'database', 'default', '{}', 'blocker', UTC_TIMESTAMP())"
        )->execute([$uuid]);
        $this->blockerUuids[] = $uuid;
    }

    private function work(): void
    {
        $process = proc_open(
            [PHP_BINARY, base_path('artisan'), 'queue:work', 'database', '--once', '--sleep=0'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            QueueWorkerEnvironment::with([
                'CINEMA_APP_KEYS' => $this->tokenKeySpec,
                'CINEMA_MAIL_DSN' => 'smtp://mailpit:1025',
            ])
        );
        $this->assertIsResource($process);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);
    }
}
