<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Tests\Support\TestDatabase as Database;
use App\Services\BookingService;
use App\Services\HoldService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\ScheduleProcessTrait;
use PHPUnit\Framework\TestCase;

/**
 * Lịch thật (F1d S4 Step 5): job `expire-holds` thu hồi hold quá hạn mà không cần request nào; hold còn hạn
 * không bị đụng.
 *
 * Fixture + cleanup theo HoldFixtureTrait (lock, ID sở hữu, so baseline). Scheduler không được xác nhận đã
 * kết thúc (timeout/không reap) ⇒ chặn DELETE fixture vì job con có thể còn chạy.
 *
 * @group integration
 */
final class SchedulerCliTest extends TestCase
{
    use BookingFixtureTrait;
    use ScheduleProcessTrait;

    private HoldService $service;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->service = new HoldService(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('SchedulerCliTest');
    }

    public function testSchedulerExpiresHoldWithoutRequest(): void
    {
        $fx = $this->makeFixture();
        $due = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]);
        $live = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][5]]);
        $this->forceExpired($due['publicCode']);

        $run = $this->runTick();

        $this->assertAllJobsSucceeded($run);
        $this->assertStringContainsString('expired_holds=1 showtimes=1', $run['stdout']);

        $this->assertSame('expired', $this->holdByCode($due['publicCode'])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
        $this->assertSame('active', $this->holdByCode($live['publicCode'])['status'], 'Hold còn hạn không bị đụng.');
        $this->assertSame('held', $this->seat($fx['showtimeId'], $fx['seats'][5])['status']);
    }

    /** B04 mở rộng: đơn quá hạn được thu hồi qua job scheduler mà không cần request nào. */
    public function testSchedulerExpiresBookingWithoutRequest(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $holdCode = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $bookingService = new BookingService(LaravelConnection::on($this->pdo));
        $booking = $bookingService->createFromHold($customer['sessionId'], $customer['userId'], $holdCode);
        $this->forceBookingExpired($booking['code']);

        $run = $this->runTick();

        $this->assertAllJobsSucceeded($run);
        $this->assertStringContainsString('expired_bookings=1 showtimes=1', $run['stdout']);
        $this->assertSame('expired', $this->bookingByCode($booking['code'])['status']);
    }

    /** Job đối soát thật phải query attempt thuộc fixture, không chỉ exit 0 khi DB không có việc. */
    public function testSchedulerReconcilesOwnedAttemptThroughRealCli(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $database = new Database(null, $this->pdo);
        $booking = (new BookingService(LaravelConnection::on($database->pdo())))->createFromHold($customer['sessionId'], $customer['userId'], $hold);
        $registry = PaymentGatewayRegistry::fromConfig(require dirname(__DIR__, 3) . '/config/cinema/payment.php', 'test');
        $vault = TokenVault::fromKeySpec('k1:' . base64_encode(str_repeat('a', 32)));
        $payment = (new PaymentService(LaravelConnection::on($database->pdo()), $registry, $vault))->startAttempt(
            $booking['code'], 'fake', $customer['userId'], $customer['sessionId']
        );

        $run = $this->runTick();

        $this->assertAllJobsSucceeded($run);
        $this->assertStringContainsString('claimed=1 queried=1 resolved=0 deferred=1 failed=0 skipped=0', $run['stdout']);
        $statement = $this->pdo->prepare('SELECT status,last_queried_at,next_reconcile_at,reconcile_locked_by FROM payment_transactions WHERE public_code=?');
        $statement->execute([$payment['paymentCode']]);
        $row = $statement->fetch();
        $this->assertSame('pending', $row['status']);
        $this->assertNotNull($row['last_queried_at']);
        $this->assertNotNull($row['next_reconcile_at']);
        $this->assertNull($row['reconcile_locked_by']);
    }

    /** `schedule:run` thật: lệnh trong `routes/console.php` chạy được và chỉ bộ đếm ra stdout của job. */
    public function testScheduleRunExpiresHoldAndPrintsCounters(): void
    {
        $fx = $this->makeFixture();
        $due = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]);
        $this->forceExpired($due['publicCode']);

        // `schedule:run` lặp job mỗi 30 giây tới hết phút nên một lượt có thể dài hơn một phút.
        $run = $this->runScheduleProcess([PHP_BINARY, 'artisan', 'schedule:run'], [], 240);

        $this->assertSame(0, $run['exit'], $this->describe($run));
        // Bộ đếm đứng riêng một dòng, không dính vào dòng "Running [...]" của framework.
        $this->assertStringContainsString("\nexpired_holds=1 showtimes=1\n", $run['stdout']);
        foreach (['cinema:expire-holds', 'cinema:expire-bookings', 'cinema:reconcile-payments'] as $command) {
            $this->assertStringContainsString($command, $run['stdout']);
        }
        $this->assertStringNotContainsString('FAIL', $run['stdout']);
        $this->assertSame('expired', $this->holdByCode($due['publicCode'])['status']);
    }

    /** @param array{exit: int|null, stdout: string, stderr: string, timedOut: bool} $run */
    private function assertAllJobsSucceeded(array $run): void
    {
        $this->assertSame(0, $run['exit'], $this->describe($run));
        foreach (['scheduler-heartbeat', 'cinema:expire-holds', 'cinema:expire-bookings', 'cinema:reconcile-payments'] as $name) {
            $this->assertStringContainsString("ran {$name} exit=", $run['stdout']);
        }
        $this->assertStringNotContainsString('skipped ', $run['stdout']);
    }

    /** @param array{exit: int|null, stdout: string, stderr: string, timedOut: bool} $run */
    private function describe(array $run): string
    {
        return 'exit=' . var_export($run['exit'], true) . ' timedOut=' . var_export($run['timedOut'], true)
            . "\nSTDOUT: {$run['stdout']}\nSTDERR: {$run['stderr']}";
    }
}
