<?php

declare(strict_types=1);

namespace App\Tests\Integration\Outbox;

use App\Jobs\SendBookingConfirmedMail;
use App\Queue\DurableDatabaseQueue;
use App\Services\Payment\BookingMailQueue;
use App\Tests\Support\BookingMailJobs;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\MailpitClient;
use App\Tests\Support\QueueWorkerEnvironment;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Worker thật `php artisan queue:work database` (service `worker` của compose): gửi mail, giãn cách khi SMTP
 * lỗi, dừng khi cấu hình sai, heartbeat cho healthcheck và hành vi hai worker. Chỉ chạy trên verify stack
 * (`--profile mail`). `--once` bỏ qua sự kiện khởi động và vòng lặp nên ca dùng chế độ daemon có giới hạn.
 */
#[Group('integration')]
final class QueueWorkerCliTest extends TestCase
{
    use OutboxFixtureTrait;

    private const MAILPIT_DSN = 'smtp://mailpit:1025';

    private ?string $directory = null;
    private string $heartbeat;
    /** @var list<string> */
    private array $recipients = [];
    /** @var list<array{proc:resource,pipes:array<int,resource>}> */
    private array $workers = [];

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
        $waiting = (int) $this->pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
        $this->assertSame(0, $waiting, 'Worker trong test sẽ lấy cả job ngoài fixture.');
        $directory = sys_get_temp_dir() . '/cinema-queue-' . bin2hex(random_bytes(16));
        $this->assertTrue(mkdir($directory, 0700));
        $this->directory = $directory;
        $this->heartbeat = $directory . '/heartbeat';
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->workers as $worker) {
                if (is_resource($worker['proc'])) {
                    if (proc_get_status($worker['proc'])['running']) {
                        proc_terminate($worker['proc'], 9);
                    }
                    array_map('fclose', $worker['pipes']);
                    proc_close($worker['proc']);
                }
            }
            if ($this->directory !== null) {
                // Heartbeat của ca ghi lỗi là thư mục.
                if (is_dir($this->heartbeat)) {
                    rmdir($this->heartbeat);
                }
                array_map('unlink', glob($this->directory . '/*') ?: []);
                rmdir($this->directory);
            }
            $mailpit = new MailpitClient();
            foreach ($this->recipients as $recipient) {
                $mailpit->deleteByRecipient($recipient);
            }
        } finally {
            $this->tearDownOutboxFixture('QueueWorkerCliTest');
        }
    }

    public function testWorkerSendsQueuedMailAndRefreshesHeartbeat(): void
    {
        $fixture = $this->confirmedBooking();
        $recipient = $this->recipient($fixture);
        $this->assertTrue(touch($this->heartbeat, time() - 600));
        $started = time();

        $run = $this->finish($this->start(['--stop-when-empty'], self::MAILPIT_DSN));

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(1, (new MailpitClient())->search($recipient));
        $this->assertSame([], BookingMailJobs::of($this->pdo, (int) $fixture['booking']['id']));
        clearstatcache(true, $this->heartbeat);
        $this->assertGreaterThanOrEqual($started, filemtime($this->heartbeat));
        $this->assertOutputOmitsSecrets($run['output'], $fixture, self::MAILPIT_DSN);
    }

    public function testSmtpRefusalReleasesTheJobWithBackoff(): void
    {
        $fixture = $this->confirmedBooking();
        $bookingId = (int) $fixture['booking']['id'];
        // Cổng loopback đã đóng: không có SMTP server nhận kết nối.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $dsn = 'smtp://worker-user:worker-secret@' . stream_socket_get_name($server, false);
        fclose($server);
        $started = time();

        $run = $this->finish($this->start(['--max-jobs=1'], $dsn));

        $finished = time();
        $this->assertSame(0, $run['exit'], $run['output']);
        $jobs = BookingMailJobs::of($this->pdo, $bookingId);
        $this->assertCount(1, $jobs);
        $this->assertSame([1, null], [(int) $jobs[0]['row']['attempts'], $jobs[0]['row']['reserved_at']]);
        $this->assertGreaterThanOrEqual($started + 60, (int) $jobs[0]['row']['available_at']);
        $this->assertLessThanOrEqual($finished + 60, (int) $jobs[0]['row']['available_at']);
        $this->assertSame([], BookingMailJobs::of($this->pdo, $bookingId, 'failed_jobs'));
        $this->assertSame($fixture['booking'], $this->bookingByCode($fixture['booking']['public_code']));
        $this->assertStringContainsString('booking mail mail_transport', $run['output']);
        $this->assertOutputOmitsSecrets($run['output'], $fixture, $dsn);
        $this->assertStringNotContainsString('worker-secret', $run['output']);
    }

    /** @return array<string,array{array<string,string>}> */
    public static function invalidConfigurations(): array
    {
        return [
            'thiếu DSN ngoài dev' => [['CINEMA_APP_ENV' => 'production', 'CINEMA_MAIL_DSN' => '']],
            'DSN không phải SMTP' => [['CINEMA_MAIL_DSN' => 'sendmail://default']],
            'thiếu khóa' => [['CINEMA_APP_KEYS' => '']],
            'khóa sai' => [['CINEMA_APP_KEYS' => 'k1:short']],
        ];
    }

    /** @param array<string,string> $environment */
    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationExitsTwoBeforeTakingAJob(array $environment): void
    {
        $fixture = $this->confirmedBooking();

        $run = $this->finish($this->start(['--stop-when-empty'], self::MAILPIT_DSN, $environment));

        $this->assertSame(2, $run['exit'], $run['output']);
        $this->assertStringContainsString('[worker] cấu hình mail/keys không hợp lệ', $run['output']);
        $this->assertStringNotContainsString('sendmail', $run['output']);
        $this->assertStringNotContainsString('smtp', $run['output']);
        $jobs = BookingMailJobs::of($this->pdo, (int) $fixture['booking']['id']);
        $this->assertSame(0, (int) $jobs[0]['row']['attempts']);
    }

    /** @return array<string,array{bool}> */
    public static function unwritableHeartbeats(): array
    {
        // `touch` một thư mục vẫn thành công; thư mục cha không có thì chính `touch` lỗi.
        return ['là thư mục' => [true], 'thư mục cha không có' => [false]];
    }

    #[DataProvider('unwritableHeartbeats')]
    public function testUnwritableHeartbeatStopsTheWorkerBeforeTakingAJob(bool $isDirectory): void
    {
        $fixture = $this->confirmedBooking();
        // Bản lỗi vẫn gửi mail: dọn thư đó.
        $this->recipient($fixture);
        $overrides = [];
        if ($isDirectory) {
            $this->assertTrue(mkdir($this->heartbeat, 0700));
        } else {
            $overrides['CINEMA_WORKER_HEARTBEAT'] = $this->directory . '/missing/heartbeat';
        }

        $run = $this->finish($this->start(['--stop-when-empty'], self::MAILPIT_DSN, $overrides));

        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString('[worker] không ghi được heartbeat', $run['output']);
        $jobs = BookingMailJobs::of($this->pdo, (int) $fixture['booking']['id']);
        $this->assertSame(0, (int) $jobs[0]['row']['attempts']);
    }

    public function testIdleDaemonRefreshesTheHeartbeatEveryLoop(): void
    {
        $this->start(['--sleep=1'], self::MAILPIT_DSN);

        foreach ([1, 2] as $round) {
            $this->awaitFreshHeartbeat("vòng {$round}");
            $this->assertTrue(touch($this->heartbeat, time() - 600));
        }
        $this->awaitFreshHeartbeat('sau khi làm cũ lần hai');
    }

    /** Chạy đúng lệnh healthcheck khai trong compose.yaml trên file thiếu, cũ và mới. */
    public function testComposeHealthcheckReadsTheHeartbeatAge(): void
    {
        $compose = (string) file_get_contents(dirname(__DIR__, 3) . '/compose.yaml');
        $this->assertSame(1, preg_match("/^\s+- '(f=\/tmp\/cinema-worker\.heartbeat;.*)'$/m", $compose, $matches));
        $command = str_replace(['$$', '/tmp/cinema-worker.heartbeat'], ['$', $this->heartbeat], $matches[1]);
        $probe = static function () use ($command): int {
            exec('sh -c ' . escapeshellarg($command) . ' 2>/dev/null', $output, $exit);

            return $exit;
        };

        $this->assertSame(1, $probe(), 'thiếu file');
        $this->assertTrue(touch($this->heartbeat, time() - 151));
        $this->assertSame(1, $probe(), 'file cũ');
        $this->assertTrue(touch($this->heartbeat, time() - 100));
        clearstatcache(true, $this->heartbeat);
        $this->assertSame(0, $probe(), 'file mới');
    }

    public function testSecondWorkerLeavesAJobThatIsBeingSent(): void
    {
        $bookingId = (int) $this->confirmedBooking()['booking']['id'];
        $release = $this->directory . '/release';
        $deliveries = $this->directory . '/deliveries';
        $dsn = 'smtp://' . $this->startHoldingSmtp($release, $deliveries);

        $first = $this->start(['--stop-when-empty'], $dsn);
        $this->awaitCondition('worker đầu gửi tới SMTP', static fn (): bool => is_file($deliveries));
        // Mọi quan sát phải xong khi hạn giữ còn hiệu lực; quá mốc này là máy chậm, không phải worker sai.
        $observeBy = (float) ((int) BookingMailJobs::of($this->pdo, $bookingId)[0]['row']['reserved_at']
            + BookingMailQueue::RETRY_AFTER_SECONDS - 30);
        $second = $this->directory . '/second';
        $this->start(['--sleep=1'], $dsn, ['CINEMA_WORKER_HEARTBEAT' => $second]);
        // Heartbeat ghi trước mỗi lần lấy job: hai lần làm mới nghĩa là worker sau đã lấy trọn ít nhất một lượt.
        foreach (['lượt đầu', 'lượt hai'] as $round) {
            $this->awaitFreshHeartbeat($round, $second, $observeBy);
            $this->assertTrue(touch($second, time() - 600));
        }
        $this->awaitFreshHeartbeat('lượt ba', $second, $observeBy);
        $held = BookingMailJobs::of($this->pdo, $bookingId);
        $this->assertCount(1, $held);
        $this->assertSame(1, (int) $held[0]['row']['attempts'], 'Worker sau không được lấy job đang giữ.');
        $this->assertNotNull($held[0]['row']['reserved_at']);
        // `pop()` lỗi thì worker vẫn lặp nhưng ghi lỗi ra output: im lặng nghĩa là mỗi lượt đã lấy được kết quả rỗng.
        $this->assertSame('', trim((string) file_get_contents($this->directory . '/worker-2.log')));
        $this->assertLessThan($observeBy, microtime(true), 'Quan sát vượt hạn giữ job.');

        $this->assertTrue(touch($release));
        $run = $this->finish($first);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame([], BookingMailJobs::of($this->pdo, $bookingId));
        $this->assertSame([], BookingMailJobs::of($this->pdo, $bookingId, 'failed_jobs'));
        $this->assertSame(['delivery'], file($deliveries, FILE_IGNORE_NEW_LINES));
    }

    /** H07 (M8a): worker bị SIGKILL khi SMTP đang giữ thư; hết `retry_after` thì worker mới gửi và xóa job. */
    public function testKilledWorkerLeavesTheJobForTheNextWorkerAfterRetryAfter(): void
    {
        $fixture = $this->confirmedBooking();
        $bookingId = (int) $fixture['booking']['id'];
        $recipient = $this->recipient($fixture);
        $deliveries = $this->directory . '/deliveries';
        $dsn = 'smtp://' . $this->startHoldingSmtp($this->directory . '/release', $deliveries);
        $first = $this->start(['--stop-when-empty'], $dsn);
        $this->awaitCondition('worker gửi tới SMTP', static fn (): bool => is_file($deliveries));

        $this->assertTrue(proc_terminate($this->workers[$first]['proc'], 9));
        $this->awaitCondition('worker đã chết', fn (): bool => !proc_get_status($this->workers[$first]['proc'])['running']);

        $held = BookingMailJobs::of($this->pdo, $bookingId);
        $this->assertCount(1, $held);
        $this->assertSame(1, (int) $held[0]['row']['attempts']);
        $this->assertNotNull($held[0]['row']['reserved_at'], 'Job của worker chết vẫn đang bị giữ.');
        $this->assertSame($fixture['booking'], $this->bookingByCode($fixture['booking']['public_code']));
        $this->pdo->prepare('UPDATE jobs SET reserved_at = ? WHERE id = ?')
            ->execute([time() - BookingMailQueue::RETRY_AFTER_SECONDS - 1, $held[0]['row']['id']]);

        $run = $this->finish($this->start(['--stop-when-empty'], self::MAILPIT_DSN));

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(1, (new MailpitClient())->search($recipient));
        $this->assertSame([], BookingMailJobs::of($this->pdo, $bookingId));
        $this->assertSame([], BookingMailJobs::of($this->pdo, $bookingId, 'failed_jobs'));
    }

    /**
     * Lệch đã ghi so với outbox cũ (plan r2 A12/B9): hàng đợi `database` không có fence. Worker giữ job quá
     * `retry_after` mà trả lại muộn sẽ xóa hàng worker mới đang giữ và chèn hàng mới, nên mail có thể gửi lại.
     */
    public function testLateReleaseByAStaleWorkerRequeuesTheJob(): void
    {
        $bookingId = (int) $this->confirmedBooking()['booking']['id'];
        $queue = new DurableDatabaseQueue(LaravelConnection::on($this->pdo), 'jobs', 'default', BookingMailQueue::RETRY_AFTER_SECONDS);
        $queue->setContainer(new Container());
        $queue->setConnectionName('database');

        $stale = $queue->pop();
        $this->assertNotNull($stale);
        $this->assertNull($queue->pop(), 'Job đang giữ trong hạn không giao cho worker khác.');
        $this->pdo->prepare('UPDATE jobs SET reserved_at = ? WHERE id = ?')
            ->execute([time() - BookingMailQueue::RETRY_AFTER_SECONDS - 1, $stale->getJobId()]);
        $current = $queue->pop();
        $this->assertNotNull($current);
        $this->assertSame([$stale->getJobId(), 2], [$current->getJobId(), $current->attempts()]);

        $stale->release(60);
        $current->delete();

        $jobs = BookingMailJobs::of($this->pdo, $bookingId);
        $this->assertCount(1, $jobs);
        $this->assertNotSame((int) $stale->getJobId(), (int) $jobs[0]['row']['id']);
        $this->assertInstanceOf(SendBookingConfirmedMail::class, $jobs[0]['job']);
    }

    /** SMTP giả giữ thư tới khi có file release; tiến trình được dọn như một worker. Trả `host:port`. */
    private function startHoldingSmtp(string $release, string $deliveries): string
    {
        $ready = $this->directory . '/smtp';
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Support/fake_smtp_worker.php', 'hold', $ready, $release, $deliveries],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $this->workers[] = ['proc' => $process, 'pipes' => $pipes];
        $this->awaitCondition('SMTP giả sẵn sàng', static fn (): bool => (string) @file_get_contents($ready) !== '');

        return (string) file_get_contents($ready);
    }

    private function awaitCondition(string $label, callable $condition): void
    {
        $deadline = microtime(true) + 60.0;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                $this->fail('Quá hạn chờ: ' . $label);
            }
            usleep(20000);
            clearstatcache();
        }
    }

    private function awaitFreshHeartbeat(string $label, ?string $path = null, ?float $deadline = null): void
    {
        $path ??= $this->heartbeat;
        $deadline ??= microtime(true) + 60.0;
        do {
            clearstatcache(true, $path);
            if (is_file($path) && filemtime($path) >= time() - 5) {
                return;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        $this->fail('Heartbeat không được làm mới: ' . $label);
    }

    /** @param array<string,mixed> $fixture */
    private function recipient(array $fixture): string
    {
        return $this->recipients[] = $fixture['booking']['customer_email'];
    }

    /**
     * @param list<string> $options
     * @param array<string,string> $overrides
     */
    private function start(array $options, string $dsn, array $overrides = []): int
    {
        $environment = QueueWorkerEnvironment::with($overrides + [
            'CINEMA_APP_ENV' => 'test',
            'CINEMA_APP_KEYS' => $this->tokenKeySpec,
            'CINEMA_MAIL_DSN' => $dsn,
            'CINEMA_MAIL_FROM' => 'cinema@example.com',
            'CINEMA_WORKER_HEARTBEAT' => $this->heartbeat,
        ]);
        $log = $this->directory . '/worker-' . count($this->workers) . '.log';
        $process = proc_open(
            [PHP_BINARY, 'artisan', 'queue:work', 'database', '--sleep=0', ...$options],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            dirname(__DIR__, 3),
            $environment
        );
        $this->assertIsResource($process);
        $this->workers[] = ['proc' => $process, 'pipes' => $pipes];

        return count($this->workers) - 1;
    }

    /** @return array{exit:int,output:string} */
    private function finish(int $index): array
    {
        $process = $this->workers[$index]['proc'];
        $deadline = microtime(true) + 60.0;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $deadline) {
                $this->fail('Worker không tự dừng trong 60 giây.');
            }
            usleep(20000);
        }
        proc_close($process);

        return [
            'exit' => $status['exitcode'],
            'output' => (string) file_get_contents($this->directory . "/worker-{$index}.log"),
        ];
    }

    /** @param array<string,mixed> $fixture */
    private function assertOutputOmitsSecrets(string $output, array $fixture, string $dsn): void
    {
        $secrets = [
            'email khách' => $fixture['booking']['customer_email'],
            'access token' => $fixture['payload']['accessToken'],
            'ticket token' => $fixture['payload']['tickets'][0]['rawToken'],
            'DSN' => $dsn,
            'khóa TokenVault' => $this->tokenKeySpec,
        ];
        foreach ($secrets as $label => $value) {
            $this->assertNotSame('', (string) $value);
            $this->assertStringNotContainsString((string) $value, $output, 'Log chứa ' . $label);
        }
    }
}
