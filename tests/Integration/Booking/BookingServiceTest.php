<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Core\Database;
use App\Models\User;
use App\Services\BookingException;
use App\Services\BookingService;
use App\Services\HoldService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tạo booking qua service thật; quan sát cả allocation và snapshot giá để tránh đơn ghi dở.
 *
 * @group integration
 */
final class BookingServiceTest extends TestCase
{
    use BookingFixtureTrait;

    private BookingService $service;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->service = new BookingService(new Database(null, $this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('BookingServiceTest');
    }

    public function testCreatesPendingBookingFromActiveHold(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $this->pdo->prepare('UPDATE showtime_seats SET price_vnd = 120000 WHERE showtime_id = ? AND seat_id = ?')
            ->execute([$fx['showtimeId'], $fx['seats'][1]]);
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][1], $fx['seats'][0]]);
        $hold = $this->holdByCode($code);
        $user = (new User(new Database(null, $this->pdo)))->findById($customer['userId']);
        $before = $this->dbNow();

        $view = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);

        $this->assertSame('created', $view['outcome']);
        $this->assertSame('pending_payment', $view['status']);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{48}\z/D', $view['code']);
        $this->assertSame(195000, $view['subtotalVnd']);
        $this->assertSame(0, $view['discountVnd']);
        $this->assertSame(195000, $view['totalVnd']);
        $this->assertSame([
            ['seatCode' => 'A1', 'seatType' => 'Ghế hold test', 'priceVnd' => 75000],
            ['seatCode' => 'A2', 'seatType' => 'Ghế hold test', 'priceVnd' => 120000],
        ], $view['items']);
        $booking = $this->bookingByCode($view['code']);
        $this->assertSame(1, $this->bookingCount($fx['showtimeId']));
        $this->assertSame($customer['userId'], (int) $booking['user_id']);
        $this->assertSame($customer['sessionId'], (int) $booking['session_id']);
        $this->assertSame((int) $hold['id'], (int) $booking['hold_id']);
        $this->assertSame($fx['showtimeId'], (int) $booking['showtime_id']);
        $this->assertNotNull($user);
        $this->assertSame($user['full_name'], $booking['customer_name']);
        $this->assertSame($user['email'], $booking['customer_email']);
        $this->assertSame($user['phone'], $booking['customer_phone']);
        $this->assertSame('pending_payment', $booking['status']);
        $this->assertSame(195000, (int) $booking['subtotal_vnd']);
        $this->assertSame(0, (int) $booking['discount_vnd']);
        $this->assertSame(195000, (int) $booking['total_vnd']);
        $this->assertSame($view['expiresAt'], $booking['expires_at']);
        $delta = (float) $this->utc($booking['expires_at'])->format('U.u')
            - (float) $before->modify('+600 seconds')->format('U.u');
        $this->assertGreaterThanOrEqual(0.0, $delta);
        $this->assertLessThanOrEqual(5.0, $delta);
        $this->assertSame($this->at($this->utc($view['serverNow'])->modify('+600 seconds')), $view['expiresAt']);
        $items = $this->itemsOf((int) $booking['id']);
        $this->assertCount(2, $items);
        foreach ([$fx['seats'][0], $fx['seats'][1]] as $index => $seatId) {
            $price = $index === 0 ? 75000 : 120000;
            $this->assertSame($seatId, (int) $items[$index]['seat_id']);
            $this->assertSame($fx['showtimeId'], (int) $items[$index]['showtime_id']);
            $this->assertSame('A' . ($index + 1), $items[$index]['seat_code_snapshot']);
            $this->assertSame('Ghế hold test', $items[$index]['seat_type_snapshot']);
            $this->assertSame($price, (int) $items[$index]['unit_price_vnd']);
            $this->assertSame(0, (int) $items[$index]['discount_vnd']);
            $this->assertSame($price, (int) $items[$index]['final_price_vnd']);
            $seat = $this->seat($fx['showtimeId'], $seatId);
            $this->assertSame('pending_payment', $seat['status']);
            $this->assertSame((int) $booking['id'], (int) $seat['booking_id']);
            $this->assertSame((int) $hold['id'], (int) $seat['hold_id']);
            $this->assertSame($booking['expires_at'], $seat['expires_at']);
        }
        $this->assertSame('consumed', $this->holdByCode($code)['status']);
    }

    #[DataProvider('expiryCapProvider')]
    public function testExpiresAtIsCapped(string $cap): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $limit = $this->at($this->dbNow()->modify('+120 seconds'));
        if ($cap === 'hard') {
            // Cập nhật cùng statement để không vi phạm expires_at <= hard_expires_at.
            $this->pdo->prepare('UPDATE seat_holds SET expires_at = ?, hard_expires_at = ? WHERE public_code = ?')
                ->execute([$limit, $limit, $code]);
            $this->pdo->prepare('UPDATE showtime_seats SET expires_at = ? WHERE hold_id = ?')
                ->execute([$limit, $this->holdByCode($code)['id']]);
        } else {
            $this->pdo->prepare('UPDATE showtimes SET sales_close_at = ? WHERE id = ?')->execute([$limit, $fx['showtimeId']]);
        }

        $view = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);

        $this->assertSame('created', $view['outcome']);
        $this->assertSame($limit, $view['expiresAt']);
        $booking = $this->bookingByCode($view['code']);
        $this->assertSame($limit, $booking['expires_at']);
        $this->assertSame($limit, $this->seat($fx['showtimeId'], $fx['seats'][0])['expires_at']);
    }

    /** @return array<string,array{0:string}> */
    public static function expiryCapProvider(): array
    {
        return ['hard' => ['hard'], 'sales_close' => ['sales_close']];
    }

    public function testSecondCreateFromSameHoldReturnsSameBooking(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], array_slice($fx['seats'], 0, 2));
        $first = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);
        $before = $this->databaseState();

        $second = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);

        $this->assertSame('existing', $second['outcome']);
        $this->assertSame($first['code'], $second['code']);
        $this->assertSame($first['expiresAt'], $second['expiresAt']);
        $this->assertSame(1, $this->bookingCount($fx['showtimeId']));
        $this->assertCount(2, $this->itemsOf((int) $this->bookingByCode($first['code'])['id']));
        $this->assertSame($before, $this->databaseState());
    }

    public function testExpiredHoldCreatesNothing(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], array_slice($fx['seats'], 0, 2));
        $this->forceExpired($code);

        $error = $this->rejected(fn () => $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code));

        $this->assertSame(BookingException::HOLD_EXPIRED, $error->reason());
        $this->assertSame(0, $this->bookingCount($fx['showtimeId']));
        $this->assertSame('expired', $this->holdByCode($code)['status']);
        foreach (array_slice($fx['seats'], 0, 2) as $seatId) {
            $seat = $this->seat($fx['showtimeId'], $seatId);
            $this->assertSame('available', $seat['status']);
            $this->assertNull($seat['hold_id']);
            $this->assertNull($seat['booking_id']);
            $this->assertNull($seat['expires_at']);
        }
    }

    public function testReleasedHoldIsNotActive(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        (new HoldService(new Database(null, $this->pdo)))->release($customer['sessionId'], $code);
        $before = $this->databaseState();

        $error = $this->rejected(fn () => $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code));

        $this->assertSame(BookingException::HOLD_NOT_ACTIVE, $error->reason());
        $this->assertSame($before, $this->databaseState());
    }

    public function testForeignOrMalformedHoldIsNotFound(): void
    {
        $fx = $this->makeFixture();
        $owner = $this->makeCustomer();
        $intruder = $this->makeCustomer();
        $foreign = $this->holdFor($owner['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        foreach ([$foreign, 'zz', str_repeat('0', 48)] as $code) {
            $before = $this->databaseState();

            $error = $this->rejected(fn () => $this->service->createFromHold($intruder['sessionId'], $intruder['userId'], $code));

            $this->assertSame(BookingException::HOLD_NOT_FOUND, $error->reason());
            $this->assertSame($before, $this->databaseState());
        }
    }

    public function testShowtimeNotOnSaleCreatesNothing(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $this->pdo->prepare('UPDATE showtimes SET sales_close_at = ? WHERE id = ?')
            ->execute([$this->at($this->dbNow()->modify('-1 second')), $fx['showtimeId']]);
        $before = $this->databaseState();

        $error = $this->rejected(fn () => $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code));

        $this->assertSame(BookingException::SHOWTIME_NOT_ON_SALE, $error->reason());
        $this->assertSame(0, $this->bookingCount($fx['showtimeId']));
        $this->assertSame($before, $this->databaseState());
    }

    public function testExpiredPendingBookingSeatsCanBeHeldAgain(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $seatIds = array_slice($fx['seats'], 0, 2);
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], $seatIds);
        $booking = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);
        $this->forceBookingExpired($booking['code']);
        $sessionB = $this->makeSession();

        $newHold = (new HoldService(new Database(null, $this->pdo)))->create($sessionB, $fx['showtimeId'], $seatIds);

        $this->assertSame('created', $newHold['outcome']);
        $expired = $this->bookingByCode($booking['code']);
        $this->assertSame('expired', $expired['status']);
        $this->assertSame(2, (int) $expired['version']);
        $holdId = (int) $this->holdByCode($newHold['publicCode'])['id'];
        foreach ($seatIds as $seatId) {
            $seat = $this->seat($fx['showtimeId'], $seatId);
            $this->assertSame('held', $seat['status']);
            $this->assertSame($holdId, (int) $seat['hold_id']);
            $this->assertNull($seat['booking_id']);
        }
        $this->assertSame('consumed', $this->holdByCode($code)['status']);
    }

    public function testStaleExpiryDoesNotFreeNewOwnerSeats(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $seatIds = array_slice($fx['seats'], 0, 2);
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], $seatIds);
        $booking = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);
        $this->forceBookingExpired($booking['code']);
        $holds = new HoldService(new Database(null, $this->pdo));
        $newHold = $holds->create($this->makeSession(), $fx['showtimeId'], $seatIds);
        $holdId = (int) $this->holdByCode($newHold['publicCode'])['id'];
        $before = array_map(fn (int $id): array => $this->seat($fx['showtimeId'], $id), $seatIds);

        $third = $holds->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][2]]);

        $this->assertSame('created', $third['outcome']);
        foreach ($seatIds as $index => $seatId) {
            $seat = $this->seat($fx['showtimeId'], $seatId);
            $this->assertSame('held', $seat['status']);
            $this->assertSame($holdId, (int) $seat['hold_id']);
            $this->assertSame($before[$index], $seat);
        }
        $expired = $this->bookingByCode($booking['code']);
        $this->assertSame('expired', $expired['status']);
        $this->assertSame(2, (int) $expired['version']);
    }

    public function testCreateFromHoldReclaimsOtherExpiredBookings(): void
    {
        $fx = $this->makeFixture();
        $customerA = $this->makeCustomer();
        $codeA = $this->holdFor($customerA['sessionId'], $fx['showtimeId'], array_slice($fx['seats'], 0, 2));
        $bookingA = $this->service->createFromHold($customerA['sessionId'], $customerA['userId'], $codeA);
        $customerB = $this->makeCustomer();
        // Tạo hold B trước khi lùi hạn A để chỉ lời gọi BookingService dưới đây có thể thu hồi A.
        $codeB = $this->holdFor($customerB['sessionId'], $fx['showtimeId'], [$fx['seats'][2]]);
        $this->forceBookingExpired($bookingA['code']);

        $bookingB = $this->service->createFromHold($customerB['sessionId'], $customerB['userId'], $codeB);

        $this->assertSame('created', $bookingB['outcome']);
        $expired = $this->bookingByCode($bookingA['code']);
        $this->assertSame('expired', $expired['status']);
        $this->assertSame(2, (int) $expired['version']);
        foreach (array_slice($fx['seats'], 0, 2) as $seatId) {
            $seat = $this->seat($fx['showtimeId'], $seatId);
            $this->assertSame('available', $seat['status']);
            $this->assertNull($seat['hold_id']);
            $this->assertNull($seat['booking_id']);
            $this->assertNull($seat['expires_at']);
        }
        $pending = $this->bookingByCode($bookingB['code']);
        $seatB = $this->seat($fx['showtimeId'], $fx['seats'][2]);
        $this->assertSame('pending_payment', $seatB['status']);
        $this->assertSame((int) $pending['id'], (int) $seatB['booking_id']);
    }

    public function testCancelPendingFreesSeats(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], array_slice($fx['seats'], 0, 2));
        $booking = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);

        $cancelled = $this->service->cancelPending($customer['userId'], $booking['code']);

        $this->assertSame([
            'outcome' => BookingService::CANCELLED, 'code' => $booking['code'], 'status' => 'cancelled',
        ], $cancelled);
        $row = $this->bookingByCode($booking['code']);
        $this->assertSame('cancelled', $row['status']);
        $this->assertSame(2, (int) $row['version']);
        foreach (array_slice($fx['seats'], 0, 2) as $seatId) {
            $seat = $this->seat($fx['showtimeId'], $seatId);
            $this->assertSame('available', $seat['status']);
            $this->assertNull($seat['hold_id']);
            $this->assertNull($seat['booking_id']);
            $this->assertNull($seat['expires_at']);
        }
        $this->assertSame('consumed', $this->holdByCode($code)['status']);
        $before = $this->databaseState();

        $again = $this->service->cancelPending($customer['userId'], $booking['code']);

        $this->assertSame([
            'outcome' => BookingService::ALREADY_CLOSED, 'code' => $booking['code'], 'status' => 'cancelled',
        ], $again);
        $this->assertSame(2, (int) $this->bookingByCode($booking['code'])['version']);
        $this->assertSame($before, $this->databaseState());
    }

    public function testCancelExpiredBookingReturnsExpired(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], array_slice($fx['seats'], 0, 2));
        $booking = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);
        $this->forceBookingExpired($booking['code']);

        $error = $this->rejected(fn () => $this->service->cancelPending($customer['userId'], $booking['code']));

        $this->assertSame(BookingException::BOOKING_EXPIRED, $error->reason());
        $row = $this->bookingByCode($booking['code']);
        $this->assertSame('expired', $row['status']);
        $this->assertSame(2, (int) $row['version']);
        foreach (array_slice($fx['seats'], 0, 2) as $seatId) {
            $seat = $this->seat($fx['showtimeId'], $seatId);
            $this->assertSame('available', $seat['status']);
            $this->assertNull($seat['hold_id']);
            $this->assertNull($seat['booking_id']);
            $this->assertNull($seat['expires_at']);
        }
        $this->assertSame('consumed', $this->holdByCode($code)['status']);
    }

    public function testOtherUsersBookingIsNotFound(): void
    {
        $fx = $this->makeFixture();
        $owner = $this->makeCustomer();
        $other = $this->makeCustomer();
        $code = $this->holdFor($owner['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $booking = $this->service->createFromHold($owner['sessionId'], $owner['userId'], $code);
        foreach ([$booking['code'], 'zz', str_repeat('0', 48)] as $bookingCode) {
            foreach (['current', 'cancelPending'] as $method) {
                $before = $this->databaseState();

                $error = $this->rejected(fn () => $this->service->$method($other['userId'], $bookingCode));

                $this->assertSame(BookingException::BOOKING_NOT_FOUND, $error->reason());
                $this->assertSame($before, $this->databaseState());
            }
        }
    }

    public function testCurrentReportsEffectiveExpiryWithoutWriting(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], array_slice($fx['seats'], 0, 2));
        $booking = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);
        $this->forceBookingExpired($booking['code']);
        $before = $this->databaseState();

        $view = $this->service->current($customer['userId'], $booking['code']);

        $this->assertSame('expired', $view['status']);
        $this->assertSame($booking['code'], $view['code']);
        $this->assertSame(150000, $view['totalVnd']);
        $this->assertSame([
            ['seatCode' => 'A1', 'seatType' => 'Ghế hold test', 'priceVnd' => 75000],
            ['seatCode' => 'A2', 'seatType' => 'Ghế hold test', 'priceVnd' => 75000],
        ], $view['items']);
        $this->assertSame($before, $this->databaseState());
        $row = $this->bookingByCode($booking['code']);
        $this->assertSame('pending_payment', $row['status']);
        $this->assertSame(1, (int) $row['version']);
    }

    public function testReplayAfterCancelReturnsExistingCancelled(): void
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $code = $this->holdFor($customer['sessionId'], $fx['showtimeId'], array_slice($fx['seats'], 0, 2));
        $first = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);
        $cancelled = $this->service->cancelPending($customer['userId'], $first['code']);
        $this->assertSame(BookingService::CANCELLED, $cancelled['outcome']);
        $before = $this->databaseState();

        $replay = $this->service->createFromHold($customer['sessionId'], $customer['userId'], $code);

        $this->assertSame(BookingService::EXISTING, $replay['outcome']);
        $this->assertSame($first['code'], $replay['code']);
        $this->assertSame('cancelled', $replay['status']);
        $this->assertSame(1, $this->bookingCount($fx['showtimeId']));
        $this->assertCount(2, $this->itemsOf((int) $this->bookingByCode($first['code'])['id']));
        $this->assertSame('consumed', $this->holdByCode($code)['status']);
        $this->assertSame($before, $this->databaseState());
    }

    /** @param callable():mixed $call */
    private function rejected(callable $call): BookingException
    {
        try {
            $call();
        } catch (BookingException $e) {
            return $e;
        }
        $this->fail('Kỳ vọng BookingException.');
    }

    private function bookingCount(int $showtimeId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM bookings WHERE showtime_id = ?');
        $statement->execute([$showtimeId]);
        return (int) $statement->fetchColumn();
    }
}
