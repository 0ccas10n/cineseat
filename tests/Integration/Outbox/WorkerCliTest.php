<?php

declare(strict_types=1);

namespace App\Tests\Integration\Outbox;

use App\Core\Database;
use App\Legacy\Models\OutboxMessage;
use App\Tests\Support\MailpitClient;
use App\Tests\Support\ProcessRunnerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

#[Group('integration')]
final class WorkerCliTest extends TestCase
{
    use OutboxFixtureTrait;
    use ProcessRunnerTrait;

    private const MAILPIT_DSN = 'smtp://mailpit:1025';
    private ?string $heartbeat = null;

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
        $directory = sys_get_temp_dir() . '/cinema-worker-' . bin2hex(random_bytes(16));
        self::assertTrue(mkdir($directory, 0700));
        $this->heartbeat = $directory . '/heartbeat';
    }

    protected function tearDown(): void
    {
        if ($this->cleanupBlocked !== null) {
            $this->tearDownHoldFixture('WorkerCliTest');
            return;
        }

        try {
            if ($this->heartbeat !== null) {
                foreach ([$this->heartbeat, $this->heartbeat . '.tmp'] as $path) {
                    if (is_file($path)) {
                        self::assertTrue(unlink($path));
                    }
                }
                self::assertTrue(rmdir(dirname($this->heartbeat)));
            }
        } finally {
            $this->tearDownOutboxFixture('WorkerCliTest');
        }
    }

    /** @return array<string, array{list<string>}> */
    public static function invalidArguments(): array
    {
        return [
            'thiếu subcommand' => [[]],
            'subcommand lạ' => [['other']],
            'limit thấp' => [['outbox', '--limit=0']],
            'limit cao' => [['outbox', '--limit=51']],
            'once và health' => [['outbox', '--once', '--health']],
        ];
    }

    /** @param list<string> $arguments */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsExitTwo(array $arguments): void
    {
        $run = $this->runWorker($arguments, self::MAILPIT_DSN);
        self::assertSame(2, $run['exit'], 'Worker phải từ chối tham số trước khi chạy outbox.');
    }

    public function testWorkerExitsOnMissingProductionDsn(): void
    {
        $run = $this->runWorker(['outbox', '--once'], '', 'production');
        self::assertSame(2, $run['exit'], 'Worker production phải từ chối DSN rỗng.');
        self::assertFalse(str_contains(strtolower($run['stderr']), 'smtp'), 'Log cấu hình chứa SMTP.');
        self::assertTrue(
            trim($run['stderr']) === '[worker] cấu hình mail/keys không hợp lệ',
            'Log cấu hình phải dùng thông báo chung.'
        );
    }

    public function testWorkerOnceSendsFixtureMessageToMailpit(): void
    {
        $this->sendFixtureThroughMailpit();
    }

    public function testWorkerOnceRetriesWhenSmtpRefuses(): void
    {
        $this->retryFixtureAfterRefusal();
    }

    public function testWorkerOutputHasNoSecretsOrRecipients(): void
    {
        $sent = $this->sendFixtureThroughMailpit();
        $retried = $this->retryFixtureAfterRefusal();
        $output = $sent['output'] . $retried['output'];
        $this->assertOutputOmitsFixture($output, $sent);
        $this->assertOutputOmitsFixture($output, $retried);
    }

    public function testHealthReflectsHeartbeat(): void
    {
        $health = ['outbox', '--health', '--max-age=60'];
        self::assertSame(1, $this->runWorker($health, '')['exit']);

        $run = $this->runWorker(['outbox', '--once', '--limit=1'], self::MAILPIT_DSN);
        self::assertSame(0, $run['exit'], 'Worker phải kết thúc tick rỗng thành công.');
        self::assertTrue($run['stdout'] === '', 'Tick rỗng không ghi stdout.');
        self::assertSame(0, $this->runWorker($health, '')['exit']);

        self::assertTrue(touch($this->heartbeat, time() - 120));
        self::assertSame(1, $this->runWorker($health, '')['exit']);
    }

    public function testWorkerWritesHeartbeatBetweenClaims(): void
    {
        $first = $this->insertTestMessage('other', 0, '{}', 0);
        $second = $this->insertTestMessage('other', 0, '{}', 1);
        $third = $this->insertTestMessage('other', 0, '{}', 2);
        $arguments = ['outbox', '--once', '--limit=2'];
        $messages = new OutboxMessage(new Database(null, $this->pdo));

        // Chặn lần ghi heartbeat đầu tiên để quan sát worker dừng trước claim thứ hai.
        self::assertTrue(mkdir($this->heartbeat, 0700));
        try {
            $run = $this->runWorker($arguments, self::MAILPIT_DSN);
            self::assertSame(1, $run['exit']);
            self::assertSame("[worker] không ghi được heartbeat\n", $run['stderr']);
            self::assertSame(1, $messages->findById($first)['attempts'] ?? null);
            self::assertSame(0, $messages->findById($second)['attempts'] ?? null);
        } finally {
            self::assertTrue(rmdir($this->heartbeat));
        }

        $run = $this->runWorker($arguments, self::MAILPIT_DSN);
        self::assertSame(0, $run['exit']);
        self::assertSame("[worker] claimed=2 sent=0 retried=2 dead=0 lost=0\n", $run['stdout']);
        self::assertSame(1, $messages->findById($second)['attempts'] ?? null);
        self::assertSame(1, $messages->findById($third)['attempts'] ?? null);
        self::assertSame(0, $this->runWorker(['outbox', '--health', '--max-age=150'], '')['exit']);
    }

    /** @return array{output: string, dsn: string, fixture: array<string, mixed>} */
    private function sendFixtureThroughMailpit(): array
    {
        $fixture = $this->confirmedBooking();
        $recipient = $fixture['booking']['customer_email'];
        $mailpit = new MailpitClient();
        self::assertCount(0, $mailpit->search($recipient));

        try {
            $run = $this->runWorker(['outbox', '--once', '--limit=1'], self::MAILPIT_DSN);
            self::assertSame(0, $run['exit'], 'Worker phải gửi qua Mailpit trong một tick.');
            self::assertTrue(
                $run['stdout'] === "[worker] claimed=1 sent=1 retried=0 dead=0 lost=0\n",
                'Worker chưa in đúng bộ đếm gửi.'
            );
            self::assertSame('sent', $this->outboxRow($fixture)['status']);
            self::assertCount(1, $mailpit->search($recipient));

            return [
                'output' => $run['stdout'] . $run['stderr'],
                'dsn' => self::MAILPIT_DSN,
                'fixture' => $fixture,
            ];
        } finally {
            if ($this->cleanupBlocked === null) {
                $mailpit->deleteByRecipient($recipient);
            }
        }
    }

    /** @return array{output: string, dsn: string, fixture: array<string, mixed>} */
    private function retryFixtureAfterRefusal(): array
    {
        $fixture = $this->confirmedBooking();
        // Giữ cổng loopback đã bind và không listen để không có SMTP server nhận kết nối.
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
        self::assertIsResource($socket);
        try {
            $address = stream_socket_get_name($socket, false);
            self::assertIsString($address);
            $dsn = 'smtp://' . $address;
            $run = $this->runWorker(['outbox', '--once', '--limit=1'], $dsn);
        } finally {
            fclose($socket);
        }

        self::assertSame(0, $run['exit'], 'Worker phải xử lý lỗi SMTP bằng retry.');
        self::assertTrue(
            $run['stdout'] === "[worker] claimed=1 sent=0 retried=1 dead=0 lost=0\n",
            'Worker chưa in đúng bộ đếm retry.'
        );
        $row = $this->outboxRow($fixture);
        self::assertSame('pending', $row['status']);
        self::assertSame('mail_transport', $row['last_error']);
        self::assertTrue(
            $fixture['booking'] === $this->bookingByCode($fixture['booking']['public_code']),
            'Lỗi SMTP đã thay đổi booking.'
        );

        return ['output' => $run['stdout'] . $run['stderr'], 'dsn' => $dsn, 'fixture' => $fixture];
    }

    /** @param array{output: string, dsn: string, fixture: array<string, mixed>} $result */
    private function assertOutputOmitsFixture(string $output, array $result): void
    {
        $payload = $result['fixture']['payload'];
        $sensitive = [
            'email khách' => $result['fixture']['booking']['customer_email'],
            'mã booking' => $payload['bookingCode'],
            'access token' => $payload['accessToken'],
            'ticket token' => $payload['tickets'][0]['rawToken'],
            'DSN' => $result['dsn'],
            'khóa TokenVault' => $this->tokenKeySpec,
        ];

        foreach ($sensitive as $label => $value) {
            self::assertTrue(is_string($value) && $value !== '', 'Thiếu giá trị fixture cho ' . $label);
            self::assertFalse(str_contains($output, $value), 'Log chứa ' . $label);
        }
    }

    /**
     * @param array<string, mixed> $fixture
     * @return array<string, mixed>
     */
    private function outboxRow(array $fixture): array
    {
        $row = (new OutboxMessage(new Database(null, $this->pdo)))->findById((int) $fixture['message']['id']);
        self::assertNotNull($row);

        return $row;
    }

    /**
     * @param list<string> $arguments
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function runWorker(array $arguments, string $dsn, string $appEnv = 'test'): array
    {
        $this->assertNoForeignDueOutbox();
        $environment = [
            'CINEMA_VERIFY_STACK' => '1',
            'CINEMA_DB_HOST' => getenv('CINEMA_DB_HOST') ?: 'db',
            'CINEMA_DB_PORT' => getenv('CINEMA_DB_PORT') ?: '3306',
            'CINEMA_DB_NAME' => 'cinema_booking_test',
            'CINEMA_DB_USER' => (string) getenv('CINEMA_DB_USER'),
            'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
            'CINEMA_APP_ENV' => $appEnv,
            'CINEMA_APP_KEYS' => $this->tokenKeySpec,
            'CINEMA_MAIL_DSN' => $dsn,
            'CINEMA_MAIL_FROM' => 'cinema@example.com',
            'CINEMA_APP_URL' => 'http://localhost:8080',
            'CINEMA_WORKER_HEARTBEAT' => $this->heartbeat,
        ];

        try {
            $run = $this->runProcess([PHP_BINARY, 'bin/worker.php', ...$arguments], $environment, [], 45);
        } catch (Throwable $error) {
            $this->cleanupBlocked = 'Chưa xác nhận worker subprocess đã thoát.';
            throw $error;
        }

        if ($run['timedOut'] || $run['exit'] === null) {
            $this->cleanupBlocked = 'Worker subprocess timeout hoặc chưa xác nhận được exit.';
            self::fail($this->cleanupBlocked);
        }

        return $run;
    }
}
