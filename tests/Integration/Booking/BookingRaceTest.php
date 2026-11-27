<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Services\BookingException;
use App\Services\BookingService;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Race test BookingService trên nhiều connection MySQL thật (Task 5, ca B01/B04).
 *
 * Điều phối worker chép từ tests/Integration/Hold/HoldRaceTest::runRace (F1d Task 4):
 * coordinator khóa hàng `showtimes` của suất, mở barrier cho worker
 * (`tests/Support/booking_worker.php`), rồi đọc `performance_schema` để thấy ĐỦ mọi worker
 * đang chờ đúng record khóa đó trước khi nhả — vì `BookingService` khóa `showtimes` trước
 * tiên giống `HoldService`. Cần quyền SELECT trên `performance_schema.data_locks`,
 * `data_lock_waits`, `threads` cho `cinema_app`.
 *
 * @group integration
 */
final class BookingRaceTest extends TestCase
{
    use BookingFixtureTrait;

    private BookingService $service;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->service = new BookingService(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('BookingRaceTest');
    }

    /** B01: 2 worker tạo đơn từ cùng hold cùng lúc ⇒ đúng một booking. */
    public function testConcurrentCreateFromSameHoldMakesOneBooking(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $holdCode = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);

        $outcomes = $this->runRace($fx['showtimeId'], [
            ['role' => 'w1', 'op' => 'create', 'session' => $customer['sessionId'], 'user' => $customer['userId'], 'code' => $holdCode],
            ['role' => 'w2', 'op' => 'create', 'session' => $customer['sessionId'], 'user' => $customer['userId'], 'code' => $holdCode],
        ]);

        $created = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === 'created'));
        $existing = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === 'existing'));
        $this->assertCount(1, $created, 'Đúng một worker tạo booking: ' . json_encode($outcomes));
        $this->assertCount(1, $existing, 'Worker còn lại phải thấy existing: ' . json_encode($outcomes));
        $this->assertSame($created[0]['code'], $existing[0]['code']);
        $bookingCode = $created[0]['code'];

        // Đọc DB, không chỉ tin kết quả worker.
        $booking = $this->bookingByCode($bookingCode);
        $this->assertSame('pending_payment', $booking['status']);
        $this->assertSame((string) $fx['showtimeId'], (string) $booking['showtime_id']);
        $items = $this->itemsOf((int) $booking['id']);
        $this->assertCount(2, $items);
        $hold = $this->holdByCode($holdCode);
        $this->assertSame('consumed', $hold['status']);
        foreach ([$fx['seats'][0], $fx['seats'][1]] as $seatId) {
            $row = $this->seat($fx['showtimeId'], $seatId);
            $this->assertSame('pending_payment', $row['status']);
            $this->assertSame((string) $booking['id'], (string) $row['booking_id']);
        }
    }

    /** Tạo đơn từ hold vừa hết hạn đua với phiên khác giữ đúng ghế đó ⇒ không có đơn, phiên mới giữ được ghế. */
    public function testCreateFromExpiredHoldRacingNewHold(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $seat = $fx['seats'][0];
        $expired = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$seat]);
        $this->forceExpired($expired);
        $other = $this->makeSession();

        $outcomes = $this->runRace($fx['showtimeId'], [
            ['role' => 'book', 'op' => 'create', 'session' => $customer['sessionId'], 'user' => $customer['userId'], 'code' => $expired],
            ['role' => 'hold', 'op' => 'hold', 'session' => $other, 'user' => 0, 'code' => (string) $seat],
        ]);

        $this->assertSame(BookingException::HOLD_EXPIRED, $outcomes['book']['reason'] ?? null, json_encode($outcomes));
        $this->assertSame('created', $outcomes['hold']['outcome'], json_encode($outcomes));
        $this->assertSame('expired', $this->holdByCode($expired)['status']);
        $newHold = $this->holdByCode($outcomes['hold']['code']);
        $this->assertSame('active', $newHold['status']);
        $row = $this->seat($fx['showtimeId'], $seat);
        $this->assertSame(['held', (string) $newHold['id'], null], [$row['status'], (string) $row['hold_id'], $row['booking_id']]);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM bookings WHERE showtime_id = ?');
        $count->execute([$fx['showtimeId']]);
        $this->assertSame(0, (int) $count->fetchColumn());
    }

    /** B04: hủy và thu hồi quá hạn đua cùng lúc ⇒ đơn chỉ chuyển expired đúng một lần. */
    public function testCancelRacingExpiryEndsExpiredOnce(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $holdCode = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        $created = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $holdCode);
        $bookingCode = $created['code'];
        $this->forceBookingExpired($bookingCode);

        $outcomes = $this->runRace($fx['showtimeId'], [
            ['role' => 'cancel', 'op' => 'cancel', 'session' => $customer['sessionId'], 'user' => $customer['userId'], 'code' => $bookingCode],
            ['role' => 'expire', 'op' => 'expire', 'session' => $customer['sessionId'], 'user' => $customer['userId'], 'code' => $bookingCode],
        ]);

        $this->assertSame('exception', $outcomes['cancel']['outcome'], json_encode($outcomes));
        $this->assertSame(BookingException::BOOKING_EXPIRED, $outcomes['cancel']['reason'], json_encode($outcomes));
        $this->assertContains($outcomes['expire']['count'], [0, 1], json_encode($outcomes));

        $booking = $this->bookingByCode($bookingCode);
        $this->assertSame('expired', $booking['status']);
        $this->assertSame(2, (int) $booking['version'], 'Đúng một lần chuyển trạng thái dù hai nhánh cùng chạy.');
        foreach ([$fx['seats'][0], $fx['seats'][1]] as $seatId) {
            $row = $this->seat($fx['showtimeId'], $seatId);
            $this->assertSame('available', $row['status']);
            $this->assertNull($row['hold_id']);
            $this->assertNull($row['booking_id']);
            $this->assertNull($row['expires_at']);
        }
        $hold = $this->holdByCode($holdCode);
        $this->assertSame('consumed', $hold['status']);
    }

    // ==============================================================
    // Điều phối worker — chép từ HoldRaceTest::runRace (F1d Task 4),
    // đổi tham số worker cho đúng chữ ký booking_worker.php.
    // ==============================================================

    /**
     * @param list<array{role:string,op:string,session:int,user:int,code:string}> $specs
     * @return array<string,array<string,mixed>> kết quả theo role
     */
    private function runRace(int $showtimeId, array $specs): array
    {
        $script = dirname(__DIR__, 2) . '/Support/booking_worker.php';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT'));
        $tmpDir = sys_get_temp_dir() . '/bookingrace-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $barrier = $tmpDir . '/barrier';
        $procs = [];
        $primary = null;
        $outcomes = [];

        try {
            // Coordinator giữ đúng mutex mà BookingService khóa đầu tiên.
            $this->pdo->beginTransaction();
            $this->pdo->prepare('SELECT id FROM showtimes WHERE id = ? FOR UPDATE')->execute([$showtimeId]);
            $coordinator = (int) $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

            foreach ($specs as $spec) {
                $ready = "{$tmpDir}/ready_{$spec['role']}.json";
                $result = "{$tmpDir}/result_{$spec['role']}.json";
                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, $script, $dsn, (string) getenv('CINEMA_DB_USER'), $spec['role'], $spec['op'],
                        (string) $spec['session'], (string) $spec['user'], (string) $showtimeId, $spec['code'],
                        $barrier, $ready, $result],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    null,
                    [
                        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                        'HOME' => getenv('HOME') ?: '/tmp',
                        'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
                    ]
                );
                $this->assertIsResource($proc, "Không fork được worker {$spec['role']}.");
                $procs[] = ['proc' => $proc, 'pipes' => $pipes, 'ready' => $ready, 'result' => $result, 'role' => $spec['role']];
            }

            $connectionIds = $this->waitForReady($procs);
            file_put_contents($barrier, 'go');
            $this->assertTrue(
                $this->waitForShowtimeWaits($connectionIds, $coordinator, $showtimeId),
                'Chưa thấy đủ ' . count($connectionIds) . ' worker chờ khóa hàng showtimes; không suy diễn race khi chưa có tranh chấp thật.'
            );
            if ($this->pdo->commit() !== true) {
                throw new RuntimeException('Coordinator commit() trả về false.');
            }

            $outcomes = $this->collect($procs);
        } catch (Throwable $e) {
            $primary = $e;
        }

        $exited = $this->stopWorkers($procs);
        if (!$exited) {
            $this->cleanupBlocked = "worker chưa xác nhận thoát; giữ thư mục {$tmpDir}";
        } else {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach (glob($tmpDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($tmpDir);
        }

        if ($primary !== null) {
            throw $primary;
        }
        if ($this->cleanupBlocked !== null) {
            throw new RuntimeException($this->cleanupBlocked);
        }
        return $outcomes;
    }

    /** @param list<array<string,mixed>> $procs @return list<int> */
    private function waitForReady(array $procs): array
    {
        $deadline = microtime(true) + 60.0;
        while (true) {
            $ids = [];
            foreach ($procs as $entry) {
                $decoded = is_file($entry['ready']) ? json_decode((string) file_get_contents($entry['ready']), true) : null;
                if (!is_array($decoded)) {
                    break;
                }
                $ids[] = (int) $decoded['connection_id'];
            }
            if (count($ids) === count($procs)) {
                return $ids;
            }
            if (microtime(true) > $deadline) {
                $this->fail('Barrier timeout: không đủ worker báo connection id.');
            }
            usleep(2000);
        }
    }

    /** @param list<int> $workerIds */
    private function waitForShowtimeWaits(array $workerIds, int $coordinator, int $showtimeId): bool
    {
        $in = implode(', ', array_fill(0, count($workerIds), '?'));
        $statement = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT requester_thread.PROCESSLIST_ID)
             FROM performance_schema.data_lock_waits waits
             JOIN performance_schema.data_locks requested ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
             JOIN performance_schema.threads requester_thread ON requester_thread.THREAD_ID = requested.THREAD_ID
             JOIN performance_schema.data_locks blocking ON blocking.ENGINE_LOCK_ID = waits.BLOCKING_ENGINE_LOCK_ID
             JOIN performance_schema.threads blocker_thread ON blocker_thread.THREAD_ID = blocking.THREAD_ID
             WHERE requested.OBJECT_SCHEMA = DATABASE()
               AND requested.OBJECT_NAME = 'showtimes'
               AND requested.INDEX_NAME = 'PRIMARY'
               AND requested.LOCK_TYPE = 'RECORD'
               AND requested.LOCK_DATA = ?
               AND requester_thread.PROCESSLIST_ID IN ({$in})
               AND blocker_thread.PROCESSLIST_ID = ?"
        );
        $deadline = microtime(true) + 30.0;
        while (true) {
            $statement->execute([(string) $showtimeId, ...$workerIds, $coordinator]);
            if ((int) $statement->fetchColumn() === count($workerIds)) {
                return true;
            }
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(5000);
        }
    }

    /** @param list<array<string,mixed>> $procs @return array<string,array<string,mixed>> */
    private function collect(array $procs): array
    {
        $deadline = microtime(true) + 90.0;
        foreach ($procs as $entry) {
            while (proc_get_status($entry['proc'])['running']) {
                if (microtime(true) > $deadline) {
                    $this->fail('Worker timeout.');
                }
                usleep(2000);
            }
        }

        $outcomes = [];
        foreach ($procs as $entry) {
            $decoded = json_decode((string) @file_get_contents($entry['result']), true);
            $this->assertIsArray($decoded, "Worker {$entry['role']} phải ghi JSON hợp lệ.");
            $this->assertNotSame('worker_error', $decoded['outcome'], json_encode($decoded));
            $outcomes[$entry['role']] = $decoded;
        }
        return $outcomes;
    }

    /** Dừng mọi worker còn chạy (TERM rồi KILL), đóng pipe; true khi mọi process đã thoát. */
    private function stopWorkers(array $procs): bool
    {
        foreach ([15, 9] as $signal) {
            foreach ($procs as $entry) {
                if (proc_get_status($entry['proc'])['running']) {
                    proc_terminate($entry['proc'], $signal);
                }
            }
            $deadline = microtime(true) + 5.0;
            do {
                $running = array_filter($procs, static fn (array $e): bool => proc_get_status($e['proc'])['running']);
                if ($running === []) {
                    break 2;
                }
                usleep(5000);
            } while (microtime(true) < $deadline);
        }

        $allExited = true;
        foreach ($procs as $entry) {
            foreach ($entry['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (proc_get_status($entry['proc'])['running']) {
                $allExited = false;
            } else {
                proc_close($entry['proc']);
            }
        }
        return $allExited;
    }
}
