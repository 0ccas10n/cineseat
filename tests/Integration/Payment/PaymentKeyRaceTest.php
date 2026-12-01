<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\DispatchesHttp;
use PHPUnit\Framework\TestCase;

/** Hai `POST /api/bookings/pay` song song cùng Idempotency-Key, mỗi request một process và một connection thật. */
final class PaymentKeyRaceTest extends TestCase
{
    use BookingFixtureTrait;
    use DispatchesHttp;

    /** @var list<array{proc:resource,pipes:array<int,resource>}> */
    private array $workers = [];
    private string $tmpDir = '';
    private string|false $previousKeys = false;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
        // Process con kế thừa env: pay cần khóa mã hóa.
        $this->previousKeys = getenv('CINEMA_APP_KEYS');
        putenv('CINEMA_APP_KEYS=k1:' . base64_encode(random_bytes(32)));
    }

    protected function tearDown(): void
    {
        putenv($this->previousKeys === false ? 'CINEMA_APP_KEYS' : 'CINEMA_APP_KEYS=' . $this->previousKeys);
        putenv('CINEMA_TEST_COUNT_GATEWAY');
        // Nhả mutex trước, rồi chờ worker tự thoát (ghi kết quả xong chúng còn lưu phiên).
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $deadline = microtime(true) + 60.0;
        foreach ($this->workers as $worker) {
            while (proc_get_status($worker['proc'])['running'] && microtime(true) < $deadline) {
                usleep(5000);
            }
            if (proc_get_status($worker['proc'])['running']) {
                proc_terminate($worker['proc'], 9);
                $this->cleanupBlocked = "worker chưa tự thoát; giữ {$this->tmpDir}";
            }
            array_map('fclose', $worker['pipes']);
            proc_close($worker['proc']);
        }
        $this->workers = [];
        putenv('CINEMA_TEST_CACHE_PREFIX');
        if ($this->tmpDir !== '' && $this->cleanupBlocked === null) {
            array_map('unlink', glob($this->tmpDir . '/*') ?: []);
            rmdir($this->tmpDir);
        }
        $this->tearDownHoldFixture('PaymentKeyRaceTest');
    }

    /** Request đầu dừng sau khi claim key ⇒ request sau nhận 409; gửi lại sau đó là replay, chỉ một attempt. */
    public function testConcurrentPaysWithSameKeyCreateOneAttempt(): void
    {
        $fx = $this->makeFixture();
        $started = $this->json($this->dispatchLegacy(Request::forTest(
            'GET',
            '/api/holds/current',
            ['showtime_id' => (string) $fx['showtimeId'], 'start' => '1']
        ), $this->pdo), 200);
        $cookie = (string) $this->lastKernelSessionCookie();
        $this->trackSessionBySecret($cookie);
        $token = (string) $started['csrf_token'];
        $post = fn (string $path, array $fields): array => $this->json($this->dispatchLegacy(Request::forTest(
            'POST',
            $path,
            post: $fields,
            server: ['HTTP_X_CSRF_TOKEN' => $token],
            cookies: ['cinema_session' => $cookie]
        ), $this->pdo), 201);
        $hold = $post('/api/holds', ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][0]]])['hold']['code'];
        $code = $post('/api/bookings', ['hold_code' => $hold, 'contact' => ['name' => 'Khách race', 'email' => 'race@example.com']])['booking']['code'];
        $key = 'pay-race-' . bin2hex(random_bytes(6));
        $this->tmpDir = sys_get_temp_dir() . '/paykey-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0700, true);

        putenv('CINEMA_TEST_COUNT_GATEWAY=1');

        // Coordinator giữ mutex suất để request đầu dừng sau khi đã claim key.
        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT id FROM showtimes WHERE id = ? FOR UPDATE')->execute([$fx['showtimeId']]);
        $coordinator = (int) $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

        $first = $this->spawn('a', $cookie, $token, $key, $code);
        $this->assertTrue($this->waitsOnCoordinator($first, $coordinator), 'Request đầu phải đang chờ khóa suất.');
        $this->spawn('b', $cookie, $token, $key, $code);
        $second = $this->workerResult('b');
        $this->assertTrue($this->pdo->commit());
        $winner = $this->workerResult('a');

        $this->assertSame([409, 'request_in_progress'], [$second['status'], $second['body']['error'] ?? null], json_encode($second));
        $this->assertSame(201, $winner['status'], json_encode($winner));
        $this->spawn('c', $cookie, $token, $key, $code);
        $replay = $this->workerResult('c');
        $this->assertSame([200, 'true'], [$replay['status'], $replay['replayed']], json_encode($replay));
        $this->assertSame($winner['body']['payment'], $replay['body']['payment']);

        $count = $this->pdo->prepare('SELECT COUNT(*) FROM payment_transactions p JOIN bookings b ON b.id = p.booking_id WHERE b.public_code = ?');
        $count->execute([$code]);
        $this->assertSame(1, (int) $count->fetchColumn());
        // Chỉ request thắng gọi cổng, đúng một lần.
        $this->assertSame([1, 0, 0], [$winner['gateway_calls'], $second['gateway_calls'], $replay['gateway_calls']]);
    }

    /** @return int connection id của worker */
    private function spawn(string $role, string $cookie, string $token, string $key, string $code): int
    {
        $ready = "{$this->tmpDir}/ready_{$role}.json";
        $pipes = [];
        // Worker kế thừa env: dùng cache prefix của ca, `cleanupLegacyHttpRows()` dọn sau khi worker đã thoát.
        $this->assertNotNull($this->legacyCachePrefix);
        putenv('CINEMA_TEST_CACHE_PREFIX=' . $this->legacyCachePrefix);
        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Support/booking_http_worker.php', $cookie, $token, $key, '',
                $ready, "{$this->tmpDir}/result_{$role}.json", '/api/bookings/pay',
                json_encode(['booking_code' => $code, 'provider' => 'fake'], JSON_THROW_ON_ERROR)],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        $this->workers[] = ['proc' => $proc, 'pipes' => $pipes];
        $deadline = microtime(true) + 60.0;
        while (!is_array($decoded = json_decode((string) @file_get_contents($ready), true))) {
            if (microtime(true) > $deadline) {
                $this->fail("Worker {$role} không sẵn sàng.");
            }
            usleep(2000);
        }

        return (int) $decoded['connection_id'];
    }

    /** @return array<string,mixed> */
    private function workerResult(string $role): array
    {
        $file = "{$this->tmpDir}/result_{$role}.json";
        $deadline = microtime(true) + 60.0;
        while (!is_array($decoded = json_decode((string) @file_get_contents($file), true))) {
            if (microtime(true) > $deadline) {
                $this->fail("Worker {$role} không trả kết quả.");
            }
            usleep(5000);
        }

        return $decoded;
    }

    private function waitsOnCoordinator(int $worker, int $coordinator): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM performance_schema.data_lock_waits waits
             JOIN performance_schema.threads requester ON requester.THREAD_ID = waits.REQUESTING_THREAD_ID
             JOIN performance_schema.threads blocker ON blocker.THREAD_ID = waits.BLOCKING_THREAD_ID
             WHERE requester.PROCESSLIST_ID = ? AND blocker.PROCESSLIST_ID = ?'
        );
        $deadline = microtime(true) + 30.0;
        while (microtime(true) < $deadline) {
            $statement->execute([$worker, $coordinator]);
            if ((int) $statement->fetchColumn() > 0) {
                return true;
            }
            usleep(5000);
        }

        return false;
    }

    /** @return array<string,mixed> */
    private function json(Response $response, int $status): array
    {
        $this->assertSame($status, $response->getStatus(), $response->getBody());

        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
