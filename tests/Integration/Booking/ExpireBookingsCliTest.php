<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Services\BookingService;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\TestCase;

/**
 * CLI `bin/expire-bookings.php` (Task 6, ca B04 mở rộng): chạy thật như process riêng
 * trên verify DB, khuôn `tests/Integration/Hold/ExpireHoldsCliTest.php` (F1d Task 5).
 *
 * @group integration
 */
final class ExpireBookingsCliTest extends TestCase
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
            'unknown option' => ['--foo'],
        ];
    }

    /**
     * Chạy CLI như process riêng, cùng env verify của container.
     *
     * @param list<string> $args
     * @return array{exit:int,stdout:string,stderr:string}
     */
    private function runCli(array $args = []): array
    {
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/expire-bookings.php', ...$args],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
