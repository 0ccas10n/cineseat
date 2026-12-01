<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use App\Tests\Support\DispatchesHttp;
use PHPUnit\Framework\TestCase;

/**
 * Hai `POST /api/bookings` cùng Idempotency-Key chạy ở hai process thật (P7 T7).
 *
 * @group integration
 */
final class BookingKeyRaceTest extends TestCase
{
    use BookingFixtureTrait;
    use DispatchesHttp;

    /** @var list<array{proc:resource,pipes:array<int,resource>}> */
    private array $workers = [];
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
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
        $this->tearDownHoldFixture('BookingKeyRaceTest');
    }

    /** Request đầu đang ở giữa business tx ⇒ request sau cùng key nhận 409; gửi lại sau đó là replay. */
    public function testConcurrentPostsWithSameKeyCreateOneBooking(): void
    {
        $fx = $this->makeFixture();
        $started = $this->json($this->dispatchLegacy(Request::forTest(
            'GET',
            '/api/holds/current',
            ['showtime_id' => (string) $fx['showtimeId'], 'start' => '1']
        ), $this->pdo), 200);
        $response = $this->legacyLastKernelResponse;
        $this->assertNotNull($response);
        $cookie = (string) $this->lastKernelSessionCookie();
        $this->trackSessionBySecret($cookie);
        $token = (string) $started['csrf_token'];
        $hold = $this->json($this->dispatchLegacy(Request::forTest('POST', '/api/holds', post: [
            'showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => [(string) $fx['seats'][0]],
        ], server: ['HTTP_X_CSRF_TOKEN' => $token], cookies: ['cinema_session' => $cookie]), $this->pdo), 201)['hold']['code'];
        $key = 'race-key-' . bin2hex(random_bytes(6));
        $this->tmpDir = sys_get_temp_dir() . '/bookingkey-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0700, true);

        // Coordinator giữ mutex suất để request đầu dừng sau khi đã claim key.
        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT id FROM showtimes WHERE id = ? FOR UPDATE')->execute([$fx['showtimeId']]);
        $coordinator = (int) $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

        $first = $this->spawn('a', $cookie, $token, $key, $hold);
        $this->assertTrue($this->waitsOnCoordinator($first, $coordinator), 'Request đầu phải đang chờ khóa suất.');
        $this->spawn('b', $cookie, $token, $key, $hold);
        $second = $this->workerResult('b');
        $this->assertTrue($this->pdo->commit());
        $winner = $this->workerResult('a');

        $this->assertSame([409, 'request_in_progress'], [$second['status'], $second['body']['error'] ?? null], json_encode($second));
        $this->assertSame(201, $winner['status'], json_encode($winner));
        $this->spawn('c', $cookie, $token, $key, $hold);
        $replay = $this->workerResult('c');
        $this->assertSame([200, 'true'], [$replay['status'], $replay['replayed']], json_encode($replay));
        $this->assertSame($winner['body']['booking'], $replay['body']['booking']);

        $count = $this->pdo->prepare('SELECT COUNT(*) FROM bookings WHERE showtime_id = ?');
        $count->execute([$fx['showtimeId']]);
        $this->assertSame(1, (int) $count->fetchColumn());
    }

    /** @return int connection id của worker */
    private function spawn(string $role, string $cookie, string $token, string $key, string $hold): int
    {
        $ready = "{$this->tmpDir}/ready_{$role}.json";
        $pipes = [];
        // Worker kế thừa env: dùng cache prefix của ca, `cleanupLegacyHttpRows()` dọn sau khi worker đã thoát.
        $this->assertNotNull($this->legacyCachePrefix);
        putenv('CINEMA_TEST_CACHE_PREFIX=' . $this->legacyCachePrefix);
        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Support/booking_http_worker.php', $cookie, $token, $key, $hold,
                $ready, "{$this->tmpDir}/result_{$role}.json"],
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
