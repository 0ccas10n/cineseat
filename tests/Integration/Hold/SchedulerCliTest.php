<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Core\Database;
use App\Services\BookingService;
use App\Services\HoldService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\ProcessRunnerTrait;
use PHPUnit\Framework\TestCase;

/**
 * bin/scheduler.php --once với config thật (F1d S4 Step 5): job `expire-holds` thu hồi hold
 * quá hạn mà không cần request nào; hold còn hạn không bị đụng; heartbeat được ghi.
 *
 * Fixture + cleanup theo HoldFixtureTrait (lock, ID sở hữu, so baseline). Scheduler không
 * được xác nhận đã kết thúc (timeout/không reap) ⇒ chặn DELETE fixture vì job con có thể còn chạy.
 *
 * @group integration
 */
final class SchedulerCliTest extends TestCase
{
    use BookingFixtureTrait;
    use ProcessRunnerTrait;

    private HoldService $service;
    private string $heartbeat = '';

    protected function setUp(): void
    {
        $this->heartbeat = sys_get_temp_dir() . '/f1d-schedcli-' . bin2hex(random_bytes(6)) . '.json';
        $this->setUpHoldFixture();
        $this->service = new HoldService(new Database(null, $this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        try {
            $this->tearDownHoldFixture('SchedulerCliTest');
        } finally {
            foreach ([$this->heartbeat, $this->heartbeat . '.tmp'] as $file) {
                if ($file !== '.tmp' && is_file($file)) {
                    unlink($file);
                }
            }
        }
        $this->assertFileDoesNotExist($this->heartbeat, 'heartbeat tạm phải được dọn');
        $this->assertFileDoesNotExist($this->heartbeat . '.tmp', 'heartbeat .tmp phải được dọn');
    }

    public function testSchedulerExpiresHoldWithoutRequest(): void
    {
        $fx = $this->makeFixture();
        $due = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]);
        $live = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][5]]);
        $this->forceExpired($due['publicCode']);

        $run = $this->runSchedulerOnce();

        $this->assertSame(0, $run['exit'], $this->describe($run));
        $this->assertStringContainsString('[scheduler] job=expire-holds exit=0', $run['stdout']);
        $this->assertStringContainsString('expired_holds=1 showtimes=1', $run['stdout']);

        $this->assertSame('expired', $this->holdByCode($due['publicCode'])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
        $this->assertSame('active', $this->holdByCode($live['publicCode'])['status'], 'Hold còn hạn không bị đụng.');
        $this->assertSame('held', $this->seat($fx['showtimeId'], $fx['seats'][5])['status']);

        $this->assertFileExists($this->heartbeat);
        $heartbeat = json_decode((string) file_get_contents($this->heartbeat), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($heartbeat);
        $this->assertSame(['expire-holds' => 0, 'expire-bookings' => 0], $heartbeat['jobs']);
        clearstatcache(true, $this->heartbeat);
        $this->assertLessThanOrEqual(5, time() - (int) filemtime($this->heartbeat));
        $this->assertFileDoesNotExist($this->heartbeat . '.tmp');
    }

    /** B04 mở rộng: đơn quá hạn được thu hồi qua job scheduler mà không cần request nào. */
    public function testSchedulerExpiresBookingWithoutRequest(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $holdCode = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $bookingService = new BookingService(new Database(null, $this->pdo));
        $booking = $bookingService->createFromHold($customer['sessionId'], $customer['userId'], $holdCode);
        $this->forceBookingExpired($booking['code']);

        $run = $this->runSchedulerOnce();

        $this->assertSame(0, $run['exit'], $this->describe($run));
        $this->assertStringContainsString('[scheduler] job=expire-bookings exit=0', $run['stdout']);
        $this->assertStringContainsString('expired_bookings=1 showtimes=1', $run['stdout']);

        $this->assertSame('expired', $this->bookingByCode($booking['code'])['status']);

        $this->assertFileExists($this->heartbeat);
        $heartbeat = json_decode((string) file_get_contents($this->heartbeat), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($heartbeat);
        $this->assertSame(['expire-holds' => 0, 'expire-bookings' => 0], $heartbeat['jobs']);
    }

    /**
     * Một tick scheduler (không chạy loop). Không xác nhận được scheduler đã thoát ⇒ chặn cleanup DB.
     *
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function runSchedulerOnce(): array
    {
        try {
            $run = $this->runProcess([PHP_BINARY, 'bin/scheduler.php', '--once', "--heartbeat={$this->heartbeat}"], [], [], 60);
        } catch (\Throwable $e) {
            $this->cleanupBlocked = 'scheduler subprocess chưa xác nhận kết thúc: ' . $e->getMessage();
            throw $e;
        }
        if ($run['timedOut'] || $run['exit'] === null) {
            $this->cleanupBlocked = 'scheduler timeout/không reap; job con có thể còn chạy';
            $this->fail('scheduler không kết thúc bình thường: ' . $this->describe($run));
        }
        return $run;
    }

    /**
     * @param array{exit: int|null, stdout: string, stderr: string, timedOut: bool} $run
     */
    private function describe(array $run): string
    {
        return 'exit=' . var_export($run['exit'], true) . ' timedOut=' . var_export($run['timedOut'], true)
            . "\nSTDOUT: {$run['stdout']}\nSTDERR: {$run['stderr']}";
    }
}
