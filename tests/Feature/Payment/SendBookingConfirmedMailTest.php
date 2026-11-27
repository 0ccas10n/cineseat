<?php

declare(strict_types=1);

namespace App\Tests\Feature\Payment;

use App\Exceptions\BookingMailFailed;
use App\Jobs\SendBookingConfirmedMail;
use App\Services\Mail\MailSettings;
use App\Services\Outbox\BookingConfirmedEmail;
use App\Services\Payment\BookingMailQueue;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\BookingMailJobs;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\MailpitClient;
use App\Tests\Support\QueueWorkerEnvironment;
use App\Tests\TestCase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Email;

/**
 * Job email xác nhận: gửi qua Laravel Mail tới Mailpit, mã lý do khi lỗi, giãn cách thử lại và `failed_jobs`
 * qua `queue:work` thật. Chỉ chạy trên verify stack (`--profile mail`).
 */
final class SendBookingConfirmedMailTest extends TestCase
{
    use OutboxFixtureTrait;

    /** @var list<string> */
    private array $recipients = [];
    private ?string $viewDirectory = null;
    /** @var null|array{resource,string} process SMTP giả và file địa chỉ của nó */
    private ?array $fakeSmtp = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOutboxFixture();
        config(['cinema.app.app_keys' => $this->tokenKeySpec]);
        $waiting = (int) $this->pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
        $this->assertSame(0, $waiting, 'queue:work trong test sẽ lấy cả job ngoài fixture.');
    }

    protected function tearDown(): void
    {
        if ($this->fakeSmtp !== null) {
            proc_terminate($this->fakeSmtp[0], 9);
            proc_close($this->fakeSmtp[0]);
            unlink($this->fakeSmtp[1]);
        }
        if ($this->viewDirectory !== null) {
            unlink($this->viewDirectory . '/mail/booking-confirmed-text.blade.php');
            rmdir($this->viewDirectory . '/mail');
            rmdir($this->viewDirectory);
        }
        try {
            $mailpit = new MailpitClient();
            foreach ($this->recipients as $recipient) {
                $mailpit->deleteByRecipient($recipient);
            }
            $this->tearDownOutboxFixture('SendBookingConfirmedMailTest');
        } finally {
            parent::tearDown();
        }
    }

    public function test_job_sends_the_confirmation_through_laravel_mail(): void
    {
        $fixture = $this->confirmedBooking(seatCount: 2, withConcession: true);
        $booking = $fixture['booking'];
        $this->recipients[] = $booking['customer_email'];

        app()->call([$fixture['job']['job'], 'handle']);

        $sent = (new MailpitClient())->search($booking['customer_email']);
        $this->assertCount(1, $sent);
        $expected = app(BookingConfirmedEmail::class)->build((int) $booking['id'], $fixture['payload']);
        $this->assertSame('Xác nhận đặt vé - Cinema Booking', $sent[0]['Subject']);
        $this->assertSame(config('cinema.mail.from_email'), $sent[0]['From']['Address']);
        $this->assertSame('Cinema Booking', $sent[0]['From']['Name']);
        $this->assertCount(1, $sent[0]['To']);
        $this->assertSame($booking['customer_name'], $sent[0]['To'][0]['Name']);
        $this->assertSame($this->lines($expected->htmlBody()), $this->lines($sent[0]['HTML']));
        $this->assertSame($this->lines($expected->textBody()), $this->lines($sent[0]['Text']));
        $this->assertStringContainsString('#token=' . $fixture['payload']['accessToken'], $sent[0]['Text']);
    }

    /** @return array<string,array{string,string}> */
    public static function failures(): array
    {
        return [
            'ciphertext hỏng' => ['corrupt', BookingMailFailed::DECRYPT_FAILED],
            'khóa không còn' => ['unknownKey', BookingMailFailed::DECRYPT_FAILED],
            'không phải JSON' => ['notJson', BookingMailFailed::PAYLOAD_INVALID],
            'JSON không phải object' => ['scalar', BookingMailFailed::PAYLOAD_INVALID],
            'thiếu trường' => ['missingField', BookingMailFailed::PAYLOAD_INVALID],
            'đơn không khớp' => ['otherBooking', BookingMailFailed::BOOKING_MISMATCH],
            'địa chỉ nhận sai' => ['badRecipient', BookingMailFailed::RENDER_FAILED],
            'nội dung rỗng' => ['emptyBody', BookingMailFailed::RENDER_FAILED],
            'thiếu DSN ngoài dev' => ['noDsn', BookingMailFailed::MAIL_CONFIG],
            'khóa cấu hình sai' => ['badKeys', BookingMailFailed::MAIL_CONFIG],
            'máy chủ từ chối kết nối' => ['refused', BookingMailFailed::MAIL_TRANSPORT],
            'người nhận bị từ chối' => ['rejected', BookingMailFailed::MAIL_REJECTED],
        ];
    }

    #[DataProvider('failures')]
    public function test_failures_expose_only_a_reason_code(string $case, string $reason): void
    {
        $fixture = $this->confirmedBooking();
        $booking = $fixture['booking'];
        $job = $fixture['job']['job'];
        switch ($case) {
            case 'corrupt':
                $job = new SendBookingConfirmedMail($job->bookingId, base64_encode(random_bytes(64)), $job->keyId);
                break;
            case 'unknownKey':
                $job = new SendBookingConfirmedMail($job->bookingId, $job->payload, 'k9');
                break;
            case 'notJson':
                $job = $this->jobWith($job->bookingId, 'not json');
                break;
            case 'scalar':
                $job = $this->jobWith($job->bookingId, '"text"');
                break;
            case 'missingField':
                $job = $this->jobWith($job->bookingId, '{"bookingCode":"x"}');
                break;
            case 'otherBooking':
                $job = new SendBookingConfirmedMail(0, $job->payload, $job->keyId);
                break;
            case 'badRecipient':
                $this->pdo->prepare('UPDATE bookings SET customer_email = ? WHERE id = ?')
                    ->execute(['not-an-address', $booking['id']]);
                break;
            case 'emptyBody':
                $this->overrideTextView('');
                break;
            case 'noDsn':
                config(['cinema.mail.dsn' => null, 'cinema.app.app_env' => 'production']);
                break;
            case 'badKeys':
                config(['cinema.app.app_keys' => 'broken']);
                break;
            case 'refused':
                config(['cinema.mail.dsn' => $this->closedPortDsn()]);
                break;
            case 'rejected':
                // Mailpit verify chỉ nhận địa chỉ fixture đã khai báo.
                $this->pdo->prepare('UPDATE bookings SET customer_email = ? WHERE id = ?')
                    ->execute(['blocked-' . bin2hex(random_bytes(8)) . '@example.com', $booking['id']]);
                break;
        }

        $failure = $this->handleFailure($job);

        $this->assertSame($reason, $failure->reason);
        $this->assertSame('booking mail ' . $reason, $failure->getMessage());
        $this->assertNull($failure->getPrevious(), 'Exception gốc có thể chứa email, token hoặc DSN.');
    }

    public function test_silent_mail_server_times_out(): void
    {
        $fixture = $this->confirmedBooking();
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        try {
            config(['cinema.mail.dsn' => 'smtp://' . stream_socket_get_name($server, false), 'cinema.mail.timeout_seconds' => 1]);
            $started = hrtime(true);
            $failure = $this->handleFailure($fixture['job']['job']);

            $this->assertSame(BookingMailFailed::MAIL_TRANSPORT, $failure->reason);
            $this->assertLessThan(3, (hrtime(true) - $started) / 1e9);
        } finally {
            fclose($server);
        }
    }

    /** `queue:work` thật: job hỏng không chặn job sau, giãn cách như outbox cũ, hết lượt thì một `failed_jobs`. */
    public function test_queue_worker_retries_with_backoff_and_records_one_failed_job(): void
    {
        $broken = $this->confirmedBooking();
        $brokenId = (int) $broken['booking']['id'];
        BookingMailJobs::delete($this->pdo, [$brokenId]);
        (new BookingMailQueue(LaravelConnection::on($this->pdo)))->push($brokenId, random_bytes(64), 'k1');
        $good = $this->confirmedBooking();
        $this->recipients[] = $good['booking']['customer_email'];
        // Giãn cách tính từ lúc job được trả lại hàng, tức trong khoảng chạy của lượt worker đó.
        $started = time();
        $output = $this->work();
        $released = [$started, time()];
        $output .= $this->work();

        $this->assertCount(1, (new MailpitClient())->search($good['booking']['customer_email']));
        $this->assertSame([], BookingMailJobs::of($this->pdo, (int) $good['booking']['id']));
        foreach ([60, 300, 900, 3600, 14400] as $index => $delay) {
            $jobs = BookingMailJobs::of($this->pdo, $brokenId);
            $this->assertCount(1, $jobs, 'Job hỏng còn chờ sau lần ' . ($index + 1));
            $this->assertSame($index + 1, (int) $jobs[0]['row']['attempts']);
            $availableAt = (int) $jobs[0]['row']['available_at'];
            $this->assertGreaterThanOrEqual($released[0] + $delay, $availableAt);
            $this->assertLessThanOrEqual($released[1] + $delay, $availableAt);
            $this->pdo->prepare('UPDATE jobs SET available_at = 0 WHERE id = ?')->execute([$jobs[0]['row']['id']]);
            $started = time();
            $output .= $this->work();
            $released = [$started, time()];
        }

        $this->assertSame([], BookingMailJobs::of($this->pdo, $brokenId));
        $failed = BookingMailJobs::of($this->pdo, $brokenId, 'failed_jobs');
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('booking mail decrypt_failed', $failed[0]['row']['exception']);
        $secrets = [$broken['payload']['accessToken'], $broken['payload']['tickets'][0]['rawToken'],
            $broken['booking']['customer_email'], $good['payload']['accessToken'], $good['booking']['customer_email']];
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $failed[0]['row']['exception']);
            $this->assertStringNotContainsString($secret, $failed[0]['row']['payload']);
            $this->assertStringNotContainsString($secret, $output);
        }
    }

    /** @return array<string,array{string}> */
    public static function secretBearingErrors(): array
    {
        return ['người nhận bị từ chối' => ['rejected'], 'đăng nhập SMTP bị từ chối' => ['auth']];
    }

    /** Lượt cuối qua worker thật: lỗi SMTP không đưa địa chỉ, DSN hay token vào `failed_jobs` và log. */
    #[DataProvider('secretBearingErrors')]
    public function test_real_worker_never_records_secrets_from_smtp_errors(string $case): void
    {
        $fixture = $this->confirmedBooking();
        $bookingId = (int) $fixture['booking']['id'];
        $marker = bin2hex(random_bytes(8));
        $dsn = 'smtp://mailpit:1025';
        $recipient = $fixture['booking']['customer_email'];
        if ($case === 'rejected') {
            $recipient = "blocked-{$marker}@example.com";
            $this->pdo->prepare('UPDATE bookings SET customer_email = ? WHERE id = ?')->execute([$recipient, $bookingId]);
        } else {
            $dsn = "smtp://probe-{$marker}:pass-{$marker}@" . $this->startFakeSmtp($marker);
        }
        // Điều kiện của ca đăng nhập: lỗi gốc của Symfony thật sự chứa dấu dò (lỗi 550 của Mailpit không nhắc
        // địa chỉ nhận nên ca kia không có dấu dò trong lỗi gốc).
        if ($case === 'auth') {
            $this->assertStringContainsString($marker, $this->rawTransportError($dsn, $recipient));
        }
        $this->pdo->prepare('UPDATE jobs SET attempts = 5 WHERE id = ?')->execute([$fixture['job']['row']['id']]);

        $output = $this->work(['CINEMA_MAIL_DSN' => $dsn]);

        $failed = BookingMailJobs::of($this->pdo, $bookingId, 'failed_jobs');
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('booking mail ' . BookingMailFailed::MAIL_REJECTED, $failed[0]['row']['exception']);
        $secrets = [$marker, $recipient, $fixture['payload']['accessToken'], $fixture['payload']['tickets'][0]['rawToken'],
            $this->tokenKeySpec];
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $failed[0]['row']['exception']);
            $this->assertStringNotContainsString($secret, $failed[0]['row']['payload']);
            $this->assertStringNotContainsString($secret, $output);
        }
    }

    /** Chạy SMTP giả trong process riêng; trả `host:port`. */
    private function startFakeSmtp(string $marker): string
    {
        $ready = sys_get_temp_dir() . '/fakesmtp-' . bin2hex(random_bytes(8));
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Support/fake_smtp_worker.php', $marker, $ready],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $this->fakeSmtp = [$process, $ready];
        $deadline = microtime(true) + 30.0;
        while (($address = (string) @file_get_contents($ready)) === '') {
            if (microtime(true) > $deadline) {
                $this->fail('SMTP giả không sẵn sàng.');
            }
            usleep(5000);
        }

        return $address;
    }

    /** Thông điệp lỗi thô khi gửi thẳng qua transport của cấu hình. */
    private function rawTransportError(string $dsn, string $recipient): string
    {
        $transport = MailSettings::transport(['dsn' => $dsn] + (array) config('cinema.mail'), 'test');
        try {
            $transport->send((new Email())->from('cinema@example.com')->to($recipient)->subject('probe')->text('probe'));
        } catch (TransportExceptionInterface $e) {
            return $e->getMessage();
        }
        $this->fail('Gửi thử phải lỗi.');
    }

    /** @return array<string,array{bool}> */
    public static function sendPaths(): array
    {
        return ['gửi được' => [true], 'SMTP lỗi' => [false]];
    }

    /** Gửi mail chạy ngoài transaction và không đổi đơn, vé, token hay ghế, kể cả khi lỗi. */
    #[DataProvider('sendPaths')]
    public function test_sending_runs_outside_transactions_and_changes_no_booking_state(bool $delivers): void
    {
        $fixture = $this->confirmedBooking(seatCount: 2);
        $bookingId = (int) $fixture['booking']['id'];
        $this->recipients[] = $fixture['booking']['customer_email'];
        if (!$delivers) {
            config(['cinema.mail.dsn' => $this->closedPortDsn()]);
        }
        $before = $this->bookingState($bookingId);
        $atSend = [];
        Event::listen(MessageSending::class, static function () use (&$atSend): void {
            $atSend[] = [DB::transactionLevel(), DB::connection()->getPdo()->inTransaction()];
        });

        try {
            app()->call([$fixture['job']['job'], 'handle']);
            $this->assertTrue($delivers);
        } catch (BookingMailFailed $failure) {
            $this->assertFalse($delivers);
            $this->assertSame(BookingMailFailed::MAIL_TRANSPORT, $failure->reason);
        }

        $this->assertSame([[0, false]], $atSend);
        $this->assertSame($before, $this->bookingState($bookingId));
    }

    /** @return array<string,list<array<string,mixed>>> */
    private function bookingState(int $bookingId): array
    {
        $state = [];
        foreach (['bookings' => 'id', 'tickets' => 'booking_id', 'booking_access_tokens' => 'booking_id',
            'showtime_seats' => 'booking_id'] as $table => $column) {
            $order = $table === 'showtime_seats' ? 'seat_id' : 'id';
            $rows = $this->pdo->prepare("SELECT * FROM {$table} WHERE {$column} = ? ORDER BY {$order}");
            $rows->execute([$bookingId]);
            $state[$table] = $rows->fetchAll();
            $this->assertNotSame([], $state[$table], $table);
        }

        return $state;
    }

    /** Thay view text bằng nội dung khác trong thư mục tạm, ưu tiên hơn view thật. */
    private function overrideTextView(string $content): void
    {
        $this->viewDirectory = sys_get_temp_dir() . '/mailview-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($this->viewDirectory . '/mail', 0700, true));
        file_put_contents($this->viewDirectory . '/mail/booking-confirmed-text.blade.php', $content);
        $finder = app('view')->getFinder();
        $finder->prependLocation($this->viewDirectory);
        $finder->flush();
    }

    private function jobWith(int $bookingId, string $plaintext): SendBookingConfirmedMail
    {
        $encrypted = $this->tokenVault->encrypt($plaintext);

        return new SendBookingConfirmedMail($bookingId, base64_encode($encrypted['ciphertext']), $encrypted['keyId']);
    }

    private function handleFailure(SendBookingConfirmedMail $job): BookingMailFailed
    {
        try {
            app()->call([$job, 'handle']);
        } catch (BookingMailFailed $failure) {
            return $failure;
        }
        $this->fail('Job phải báo lỗi.');
    }

    private function closedPortDsn(): string
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $address = (string) stream_socket_get_name($server, false);
        fclose($server);

        return 'smtp://' . $address;
    }

    /**
     * Một lượt `php artisan queue:work database --once` trong process riêng; trả toàn bộ output.
     *
     * @param array<string,string> $environment
     */
    private function work(array $environment = []): string
    {
        $process = proc_open(
            [PHP_BINARY, base_path('artisan'), 'queue:work', 'database', '--once', '--sleep=0'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            QueueWorkerEnvironment::with($environment + [
                'CINEMA_APP_KEYS' => $this->tokenKeySpec,
                'CINEMA_MAIL_DSN' => 'smtp://mailpit:1025',
            ])
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $output);

        return $output;
    }

    /** SMTP đổi xuống dòng thành CRLF. */
    private function lines(string $body): string
    {
        return rtrim(str_replace("\r\n", "\n", $body), "\n");
    }
}
