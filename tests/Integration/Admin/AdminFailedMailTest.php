<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Exceptions\BookingMailFailed;
use App\Jobs\SendBookingConfirmedMail;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\BookingMailJobs;
use App\Tests\Support\RoleGuardFailingPdo;
use ArrayObject;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mail lỗi (M7 D16): liệt kê không lộ payload; gửi lại chuyển đúng job về hàng với token cũ, đúng một lần.
 *
 * @group integration
 */
final class AdminFailedMailTest extends TestCase
{
    use AdminApiFixtureTrait;
    use OutboxFixtureTrait;

    private const PATH = '/api/admin/failed-mails';
    private const RETRY = '/api/admin/failed-mails/retry';
    private const HANDLER = 'Illuminate\\Queue\\CallQueuedHandler@call';

    /** @var list<string> */
    private array $uuids = [];

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
    }

    protected function tearDown(): void
    {
        if (!$this->pdo->inTransaction()) {
            foreach ($this->uuids as $uuid) {
                $this->pdo->prepare('DELETE FROM failed_jobs WHERE uuid = ?')->execute([$uuid]);
            }
        }
        // Job của đơn fixture trong cả hai bảng do dọn chung xóa.
        $this->tearDownOutboxFixture('AdminFailedMailTest');
    }

    public function testListShowsBookingTimeAndReasonOnly(): void
    {
        $first = $this->failedMail((string) new BookingMailFailed(BookingMailFailed::MAIL_TRANSPORT));
        $second = $this->failedMail("Illuminate\\Queue\\MaxAttemptsExceededException: x has been attempted too many times.");
        $third = $this->failedMail('RuntimeException: SMTP password hunter2 for a@example.com in /var/www');

        $response = $this->get(self::PATH, ['per_page' => '3']);
        $items = $this->ok($response)['items'];

        $this->assertSame([$third['uuid'], $second['uuid'], $first['uuid']], array_column($items, 'uuid'));
        $this->assertSame(['unknown', 'max_attempts', 'mail_transport'], array_column($items, 'reason'));
        $this->assertSame([$third['code'], $second['code'], $first['code']], array_column($items, 'booking_code'));
        $this->assertSame(['uuid', 'booking_code', 'reason', 'retryable', 'failed_at'], array_keys($items[0]));
        $this->assertSame([true, true, true], array_column($items, 'retryable'));
        foreach (['payload', 'hunter2', '@', $first['ciphertext'], 'command', 'exception', 'k1'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getBody(), $secret);
        }
    }

    #[DataProvider('unreadablePayloads')]
    public function testUnreadablePayloadListedButNotRetryable(string $payload): void
    {
        $uuid = $this->insertFailed($payload, (string) new BookingMailFailed(BookingMailFailed::MAIL_REJECTED));
        $jobs = $this->countJobs();

        [$item] = $this->ok($this->get(self::PATH, ['per_page' => '1']))['items'];

        $this->assertSame([$uuid, null, 'unreadable', false],
            [$item['uuid'], $item['booking_code'], $item['reason'], $item['retryable']]);
        $this->assertError(409, 'failed_mail_unreadable', $this->post(self::RETRY, ['uuid' => $uuid]));
        $this->assertSame($jobs, $this->countJobs());
        $this->assertSame(1, $this->countFailed($uuid));
    }

    public static function unreadablePayloads(): array
    {
        $payload = static fn (string $name, string $command, string $handler = self::HANDLER): string => json_encode(
            ['job' => $handler, 'data' => ['commandName' => $name, 'command' => $command]]
        );
        $mail = 'App\\Jobs\\SendBookingConfirmedMail';
        $good = serialize(new SendBookingConfirmedMail(5, 'eA==', 'k1'));
        // Thuộc tính không khai báo: job dựng lại bỏ nó, nhưng worker vẫn dựng đối tượng bên trong.
        $hidden = preg_replace_callback('/\A(O:33:"[^"]+":)(\d+):\{(.*)\}\z/s', static fn (array $part): string
            => $part[1] . ($part[2] + 1) . ':{' . $part[3] . 's:5:"extra";O:8:"stdClass":0:{}}', $good);

        return [
            'không phải JSON' => ['not json'],
            'JSON rỗng' => ['{}'],
            'lệnh khác' => [$payload(ArrayObject::class, serialize(new ArrayObject([1])))],
            'tên đúng nhưng lệnh là lớp khác' => [$payload($mail, serialize(new ArrayObject([1])))],
            'chuỗi serialize hỏng' => [$payload($mail, 'O:33:"App\\Jobs\\SendBookingConfirmedMail":1:{')],
            'kiểu thuộc tính sai' => [$payload($mail,
                'O:33:"App\\Jobs\\SendBookingConfirmedMail":1:{s:9:"bookingId";s:3:"abc";}')],
            'đối tượng rỗng' => [$payload($mail, 'O:33:"App\\Jobs\\SendBookingConfirmedMail":0:{}')],
            'thiếu nội dung mail' => [$payload($mail,
                'O:33:"App\\Jobs\\SendBookingConfirmedMail":1:{s:9:"bookingId";i:5;}')],
            'đối tượng lạ lồng trong job' => [$payload($mail, self::jobWith('middleware', [new ArrayObject([1])]))],
            'đối tượng trong thuộc tính lạ' => [$payload($mail, $hidden)],
            'handler khác' => [$payload($mail, $good, 'App\\Other@call')],
            'middleware ghi bằng tên lớp' => [$payload($mail, self::jobWith('middleware', ['App\\Other']))],
            'middleware là chuỗi' => [$payload($mail, self::jobWith('middleware', 'App\\Other'))],
            'callback chuỗi khi chuỗi job lỗi' => [$payload($mail, self::jobWith('chainCatchCallbacks', 'phpinfo'))],
            'số lần thử bị đổi' => [$payload($mail, self::jobWith('tries', 100))],
        ];
    }

    /** Worker chạy middleware, callback và cấu hình ghi trong job: job lệch mặc định không đưa lại. */
    private static function jobWith(string $property, mixed $value): string
    {
        $job = new SendBookingConfirmedMail(5, 'eA==', 'k1');
        $job->{$property} = $value;

        return serialize($job);
    }

    /** API vận hành của M7 giữ JSON `no-store` cả khi bị chặn trước controller. */
    public function testOperationApisStayNoStoreWhenBlocked(): void
    {
        $staff = $this->account('staff');
        foreach (['bookings', 'bookings/detail', 'dashboard', 'price-rules', 'concessions', 'audit-logs',
            'failed-mails'] as $api) {
            $this->assertError(403, 'forbidden', $this->get('/api/admin/' . $api, [], $staff));
            $this->assertError(401, 'unauthenticated', $this->guest('/api/admin/' . $api));
        }
        foreach ([self::RETRY, '/api/admin/price-rules', '/api/admin/price-rules/deactivate',
            '/api/admin/concessions', '/api/admin/concessions/update'] as $path) {
            $this->assertError(403, 'forbidden', $this->post($path, [], $staff));
        }
    }

    /** Lỗi bảng phiên sau khi đã xếp hàng vẫn là JSON báo chưa rõ kết quả. */
    #[DataProvider('sessionFaults')]
    public function testSessionStorageFailureStaysJson(string $fault, int $queued): void
    {
        $mail = $this->failedMail((string) new BookingMailFailed(BookingMailFailed::MAIL_TRANSPORT));
        $admin = $this->account('admin');
        $pdo = new RoleGuardFailingPdo(sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT')), $fault);
        $log = (string) tempnam(sys_get_temp_dir(), 'mail-');
        $previous = ini_set('error_log', $log);
        try {
            $response = $this->post(self::RETRY, ['uuid' => $mail['uuid']], $admin, pdo: $pdo);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertError(503, 'commit_unknown', $response);
        $this->assertCount($queued, BookingMailJobs::of($this->pdo, $mail['bookingId']));
    }

    public static function sessionFaults(): array
    {
        return [
            'đọc phiên' => [RoleGuardFailingPdo::SESSION_STORE, 0],
            'tra quyền' => [RoleGuardFailingPdo::ROLE_LOOKUP, 0],
            'lưu phiên sau khi ghi' => [RoleGuardFailingPdo::SESSION_SAVE, 1],
        ];
    }

    /** Lớp ngoài danh sách cho phép không được dựng lại: `__wakeup` của nó không chạy. */
    public function testForeignClassInPayloadNeverInstantiated(): void
    {
        $probe = serialize(new FailedMailProbe());
        FailedMailProbe::$woken = false;
        $this->insertFailed(json_encode(['data' => [
            'commandName' => 'App\\Jobs\\SendBookingConfirmedMail', 'command' => $probe,
        ]]), 'x');

        $this->ok($this->get(self::PATH, ['per_page' => '1']));

        $this->assertFalse(FailedMailProbe::$woken);
    }

    public function testRetryMovesOnlyThatJobKeepingItsPayload(): void
    {
        $chosen = $this->failedMail((string) new BookingMailFailed(BookingMailFailed::MAIL_TRANSPORT));
        $other = $this->failedMail((string) new BookingMailFailed(BookingMailFailed::MAIL_TRANSPORT));

        $this->assertSame('retried', $this->ok($this->post(self::RETRY, ['uuid' => $chosen['uuid']]))['outcome']);

        $jobs = BookingMailJobs::of($this->pdo, $chosen['bookingId']);
        $this->assertCount(1, $jobs);
        $this->assertSame($chosen['payload'], $jobs[0]['row']['payload'], 'Giữ nguyên token cũ.');
        $this->assertSame([0, null, 'default'], [(int) $jobs[0]['row']['attempts'], $jobs[0]['row']['reserved_at'],
            $jobs[0]['row']['queue']]);
        $this->assertSame([0, 1], [$this->countFailed($chosen['uuid']), $this->countFailed($other['uuid'])]);
        $this->assertSame([], BookingMailJobs::of($this->pdo, $other['bookingId']));
        $this->assertError(404, 'failed_mail_not_found', $this->post(self::RETRY, ['uuid' => $chosen['uuid']]));
        $this->assertCount(1, BookingMailJobs::of($this->pdo, $chosen['bookingId']));
    }

    public function testUnknownOrMalformedUuidRejected(): void
    {
        $this->assertError(404, 'failed_mail_not_found', $this->post(self::RETRY, ['uuid' => 'khong-co']));
        foreach (['', 'a b', str_repeat('a', 65), "x'--"] as $uuid) {
            $this->assertError(400, 'invalid_request', $this->post(self::RETRY, ['uuid' => $uuid]));
        }
        $this->assertError(400, 'invalid_request', $this->post(self::RETRY, []));
    }

    public function testOnlyAdminWithCsrfCanRetry(): void
    {
        $mail = $this->failedMail('x');
        $staff = $this->account('staff');

        $this->assertSame(403, $this->post(self::RETRY, ['uuid' => $mail['uuid']], $staff)->getStatus());
        $this->assertSame(403, $this->get(self::PATH, [], $staff)->getStatus());
        $this->assertSame(403, $this->get('/admin/failed-mails', [], $staff)->getStatus());
        $this->assertSame(403, $this->post(self::RETRY, ['uuid' => $mail['uuid']], null, null)->getStatus());
        $this->assertSame(401, $this->guest(self::PATH)->getStatus());
        $this->assertSame(1, $this->countFailed($mail['uuid']));
    }

    public function testConcurrentRetryQueuesOneJob(): void
    {
        $mail = $this->failedMail((string) new BookingMailFailed(BookingMailFailed::MAIL_TRANSPORT));

        $outcomes = $this->race($mail['uuid']);

        sort($outcomes);
        $this->assertSame(['failed_mail_not_found', 'retried'], $outcomes);
        $this->assertCount(1, BookingMailJobs::of($this->pdo, $mail['bookingId']));
        $this->assertSame(0, $this->countFailed($mail['uuid']));
    }

    public function testPageShell(): void
    {
        $response = $this->get('/admin/failed-mails');

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $root = $xpath->query('//*[@id="admin-failed-mails"]')->item(0);
        $this->assertNotNull($root);
        $this->assertSame('/api/admin/failed-mails', $root->getAttribute('data-api'));
        $this->assertNotSame('', $root->getAttribute('data-csrf-token'));
        $this->assertSame(1, $xpath->query('//script[@src="/assets/js/admin-failed-mails.js"]')->length);
    }

    /**
     * Job email thật của một đơn đã xác nhận, chuyển sang `failed_jobs` như worker làm khi hết lượt.
     *
     * @return array{uuid:string,code:string,bookingId:int,payload:string,ciphertext:string}
     */
    private function failedMail(string $exception): array
    {
        $fx = $this->confirmedBooking();
        $row = $fx['job']['row'];
        $uuid = $this->insertFailed((string) $row['payload'], $exception,
            (string) json_decode($row['payload'], true)['uuid']);
        $this->pdo->prepare('DELETE FROM jobs WHERE id = ?')->execute([$row['id']]);

        return ['uuid' => $uuid, 'code' => (string) $fx['booking']['public_code'], 'bookingId' => (int) $fx['booking']['id'],
            'payload' => (string) $row['payload'], 'ciphertext' => $fx['job']['job']->payload];
    }

    private function insertFailed(string $payload, string $exception, ?string $uuid = null): string
    {
        $uuid ??= 'm7-' . bin2hex(random_bytes(12));
        $this->uuids[] = $uuid;
        $this->pdo->prepare("INSERT INTO failed_jobs (uuid, connection, queue, payload, exception, failed_at)
            VALUES (?, 'database', 'default', ?, ?, UTC_TIMESTAMP())")->execute([$uuid, $payload, $exception]);

        return $uuid;
    }

    private function countJobs(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
    }

    private function countFailed(string $uuid): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM failed_jobs WHERE uuid = ?');
        $statement->execute([$uuid]);

        return (int) $statement->fetchColumn();
    }

    /**
     * Test giữ khóa dòng `failed_jobs` cho tới khi cả hai process cùng chờ ở đó.
     *
     * @return list<string>
     */
    private function race(string $uuid): array
    {
        $dir = sys_get_temp_dir() . '/mailrace-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $barrier = $dir . '/barrier';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT'));
        $workers = [];
        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare('SELECT id FROM failed_jobs WHERE uuid = ? FOR UPDATE')->execute([$uuid]);
            foreach ([0, 1] as $i) {
                $ready = "{$dir}/ready{$i}";
                $result = "{$dir}/result{$i}";
                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, dirname(__DIR__, 2) . '/Support/failed_mail_retry_worker.php', $dsn,
                        (string) getenv('CINEMA_DB_USER'), $uuid, $barrier, $ready, $result],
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
                    $ready = is_file($worker['ready'])
                        ? json_decode((string) file_get_contents($worker['ready']), true) : null;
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
                 WHERE l.OBJECT_SCHEMA = DATABASE() AND l.OBJECT_NAME = \'failed_jobs\'
                   AND t.PROCESSLIST_ID IN (?, ?)'
            );
            $this->waitUntil(function () use ($waiting, $ids): bool {
                $waiting->execute($ids);

                return (int) $waiting->fetchColumn() === 2;
            }, 'Chưa thấy đủ worker chờ khóa dòng mail lỗi.');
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

/** Lớp lạ trong payload: nếu bị dựng lại thì cờ bật. */
final class FailedMailProbe
{
    public static bool $woken = false;

    public function __wakeup(): void
    {
        self::$woken = true;
    }
}
