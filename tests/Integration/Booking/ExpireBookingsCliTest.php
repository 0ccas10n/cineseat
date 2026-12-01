<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Tests\Support\ArtisanProcessTrait;
use App\Tests\Support\ForeignCandidateGuard;
use App\Tests\Support\KilledArtisanTrait;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\TestCase;

/**
 * Lệnh `cinema:expire-bookings` (Task 6, ca B04 mở rộng): chạy thật như process riêng
 * trên verify DB, khuôn `tests/Integration/Hold/ExpireHoldsCliTest.php` (F1d Task 5).
 *
 * @group integration
 */
final class ExpireBookingsCliTest extends TestCase
{
    use BookingFixtureTrait;
    use ArtisanProcessTrait;
    use ForeignCandidateGuard;
    use KilledArtisanTrait;

    private BookingService $service;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->service = new BookingService(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('ExpireBookingsCliTest');
    }

    /** B04: đơn quá hạn của một khách được thu hồi; đơn còn hạn của khách khác không bị đụng. */
    public function testExpiresDueBookingsOnly(): void
    {
        $fx = $this->makeFixture();
        $customerA = $this->makeCustomer();
        $customerB = $this->makeCustomer();
        $holdA = $this->holdFor($customerA['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $holdB = $this->holdFor($customerB['sessionId'], $fx['showtimeId'], [$fx['seats'][1]]);
        $bookingA = $this->service->createFromHold($customerA['sessionId'], $customerA['userId'], $holdA);
        $bookingB = $this->service->createFromHold($customerB['sessionId'], $customerB['userId'], $holdB);
        $this->forceBookingExpired($bookingA['code']);

        $run = $this->runCli();

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertStringContainsString('expired_bookings=1 showtimes=1', $run['stdout']);

        $rowA = $this->bookingByCode($bookingA['code']);
        $this->assertSame('expired', $rowA['status']);
        $this->assertSame(2, (int) $rowA['version']);
        $seatA = $this->seat($fx['showtimeId'], $fx['seats'][0]);
        $this->assertSame('available', $seatA['status']);
        $this->assertNull($seatA['hold_id']);
        $this->assertNull($seatA['booking_id']);
        $this->assertNull($seatA['expires_at']);

        $rowB = $this->bookingByCode($bookingB['code']);
        $this->assertSame('pending_payment', $rowB['status']);
        $this->assertSame(1, (int) $rowB['version']);
        $seatB = $this->seat($fx['showtimeId'], $fx['seats'][1]);
        $this->assertSame('pending_payment', $seatB['status']);
    }

    /**
     * H07 (M8a): lệnh bị SIGKILL sau khi đã đóng attempt và thả ghế, trước khi đổi đơn. Transaction chưa
     * commit nên đơn, ghế, attempt giữ nguyên; chạy lại thu hồi đúng một lần.
     */
    public function testKilledMidTransactionLeavesBookingIntactAndRestartExpiresOnce(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $booking = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $hold);
        (new PaymentService(
            LaravelConnection::on($this->pdo),
            PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['fake'], 'fake' => ['secret' => 'h07']], 'test'),
            TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)))
        ))->startAttempt($booking['code'], 'fake', $customer['userId'], $customer['sessionId']);
        $this->forceBookingExpired($booking['code']);
        $bookingId = (int) $this->bookingByCode($booking['code'])['id'];
        $this->assertSame(['pending'], $this->attemptStatuses($bookingId));
        $before = $this->databaseState();

        try {
            $this->createSleepTrigger('bookings', $bookingId, 'expired');
            $this->assertNoForeignCandidate();
            $this->killArtisanInsideTransaction(['cinema:expire-bookings']);
        } finally {
            $this->dropSleepTrigger();
        }

        $this->assertSame($before, $this->databaseState(), 'Transaction bị giết không được để lại ghi nào.');

        $restart = $this->runCli();

        $this->assertSame(0, $restart['exit'], $restart['stderr']);
        $this->assertStringContainsString('expired_bookings=1 showtimes=1', $restart['stdout']);
        $this->assertSame('expired', $this->bookingByCode($booking['code'])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
        $this->assertSame(['expired'], $this->attemptStatuses($bookingId));
        $again = $this->runCli();
        $this->assertStringContainsString('expired_bookings=0 showtimes=0', $again['stdout']);
    }

    /** @return list<string> */
    private function attemptStatuses(int $bookingId): array
    {
        $statement = $this->pdo->prepare('SELECT status FROM payment_transactions WHERE booking_id = ? ORDER BY id');
        $statement->execute([$bookingId]);

        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testRejectsUnknownOption(): void
    {
        $before = $this->databaseState();
        $run = $this->runCli(['--foo']);

        $this->assertSame(1, $run['exit']);
        $this->assertStringContainsString('--foo', $run['stdout'] . $run['stderr']);
        $this->assertSame($before, $this->databaseState(), 'Option lạ không được chạm DB.');
    }

    /** @param list<string> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('badLimitProvider')]
    public function testRejectsBadArguments(string $arg): void
    {
        $before = $this->databaseState();
        $run = $this->runCli([$arg]);

        $this->assertSame(2, $run['exit']);
        $this->assertStringContainsString('[expire-bookings]', $run['stderr']);
        $this->assertSame($before, $this->databaseState(), 'Sai tham số không được chạm DB.');
    }

    /** @return array<string,array{0:string}> */
    public static function badLimitProvider(): array
    {
        return [
            'zero' => ['--limit=0'],
            'too large' => ['--limit=1001'],
            'not a number' => ['--limit=abc'],
            'leading zero' => ['--limit=05'],
        ];
    }

    /**
     * Chạy lệnh artisan như process riêng, cùng env verify của container.
     *
     * @param list<string> $args
     * @return array{exit:int|null,stdout:string,stderr:string}
     */
    private function runCli(array $args = []): array
    {
        $this->assertNoForeignCandidate();

        return $this->runArtisan(['cinema:expire-bookings', ...$args]);
    }
}
