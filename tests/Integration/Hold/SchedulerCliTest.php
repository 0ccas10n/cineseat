<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Core\Database;
use App\Services\BookingService;
use App\Services\HoldService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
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
        $this->service = new HoldService(LaravelConnection::on($this->pdo));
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
        $this->assertSame(['expire-holds' => 0, 'expire-bookings' => 0, 'reconcile-payments' => 0], $heartbeat['jobs']);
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
        $bookingService = new BookingService(LaravelConnection::on($this->pdo));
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
        $this->assertSame(['expire-holds' => 0, 'expire-bookings' => 0, 'reconcile-payments' => 0], $heartbeat['jobs']);
    }

    public function testReconcileCliRejectsArgumentsBeforeOpeningDatabase(): void
    {
        $run = $this->runProcess([PHP_BINARY, 'bin/reconcile-payments.php', '--limit=21'],
            ['CINEMA_DB_HOST' => 'invalid.invalid', 'CINEMA_DB_PASSWORD' => ''], [], 10);
        $this->assertSame(2, $run['exit'], $this->describe($run));
    }

    public function testSchedulerRunsReconcilePaymentsAndReportsThreeJobs(): void
    {
        $run = $this->runSchedulerOnce();
        $this->assertSame(0, $run['exit'], $this->describe($run));
        $this->assertStringContainsString('[scheduler] job=reconcile-payments exit=0', $run['stdout']);
        $this->assertSame(['expire-holds' => 0, 'expire-bookings' => 0, 'reconcile-payments' => 0],
            json_decode((string) file_get_contents($this->heartbeat), true)['jobs']);
    }

    /** Job CLI thật phải query attempt thuộc fixture, không chỉ exit0 khi DB không có việc. */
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
        $run = $this->runSchedulerOnce();
        $this->assertSame(0, $run['exit'], $this->describe($run));
        $this->assertStringContainsString('claimed=1 queried=1 resolved=0 deferred=1 failed=0', $run['stdout']);
        $statement = $this->pdo->prepare('SELECT status,last_queried_at,next_reconcile_at,reconcile_locked_by FROM payment_transactions WHERE public_code=?');
        $statement->execute([$payment['paymentCode']]);
        $row = $statement->fetch();
        $this->assertSame('pending', $row['status']);
        $this->assertNotNull($row['last_queried_at']);
        $this->assertNotNull($row['next_reconcile_at']);
        $this->assertNull($row['reconcile_locked_by']);
        $heartbeat = json_decode((string) file_get_contents($this->heartbeat), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['expire-holds' => 0, 'expire-bookings' => 0, 'reconcile-payments' => 0], $heartbeat['jobs']);
    }

    /**
     * Một tick scheduler (không chạy loop). Không xác nhận được scheduler đã thoát ⇒ chặn cleanup DB.
     *
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function runSchedulerOnce(): array
    {
        $owned = array_values($this->ids['showtimes'] ?? []);
        $paymentSql = 'SELECT COUNT(*) FROM payment_transactions p JOIN bookings b ON b.id=p.booking_id';
        if ($owned !== []) {
            $paymentSql .= ' WHERE b.showtime_id NOT IN (' . implode(',', array_fill(0, count($owned), '?')) . ')';
        }
        $payments = $this->pdo->prepare($paymentSql);
        $payments->execute($owned);
        $this->assertSame(0, (int) $payments->fetchColumn(), 'Fail-closed: scheduler có payment candidate ngoài fixture.');
        foreach (['seat_holds' => 'active', 'bookings' => 'pending_payment'] as $table => $status) {
            $sql = "SELECT COUNT(*) FROM {$table} WHERE status=? AND expires_at<=UTC_TIMESTAMP(6)";
            if ($owned !== []) {
                $sql .= ' AND showtime_id NOT IN (' . implode(',', array_fill(0, count($owned), '?')) . ')';
            }
            $check = $this->pdo->prepare($sql);
            $check->execute([$status, ...$owned]);
            $this->assertSame(0, (int) $check->fetchColumn(), 'Fail-closed: job expiry có candidate không thuộc fixture.');
        }
        try {
            $run = $this->runProcess([PHP_BINARY, 'bin/scheduler.php', '--once', "--heartbeat={$this->heartbeat}"],
                ['CINEMA_APP_KEYS' => 'k1:' . base64_encode(str_repeat('a', 32))], [], 60);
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
