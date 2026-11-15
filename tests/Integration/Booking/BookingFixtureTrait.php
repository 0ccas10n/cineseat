<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Core\Database;
use App\Services\HoldService;
use App\Tests\Integration\Hold\HoldFixtureTrait;

/**
 * Dùng chung ownership, guard và cleanup của hold để booking không để lại FK tới fixture.
 *
 * @group integration
 */
trait BookingFixtureTrait
{
    use HoldFixtureTrait;

    /** @return array{userId:int,sessionId:int} */
    private function makeCustomer(): array
    {
        $userId = $this->seedUserFixture(
            'holdtest-' . bin2hex(random_bytes(8)) . '@example.com',
            fullName: 'Khách booking test',
            phone: '0900000000'
        );
        $this->trackUserId($userId);
        $sessionId = $this->makeSession();
        $this->pdo->prepare('UPDATE user_sessions SET user_id = ? WHERE id = ?')->execute([$userId, $sessionId]);

        return ['userId' => $userId, 'sessionId' => $sessionId];
    }

    /** @param list<int> $seatIds */
    private function holdFor(int $sessionId, int $showtimeId, array $seatIds): string
    {
        $view = (new HoldService(new Database(null, $this->pdo)))->create($sessionId, $showtimeId, $seatIds);
        return $view['publicCode'];
    }

    /** @return array<string,mixed> */
    private function bookingByCode(string $code): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM bookings WHERE public_code = ?');
        $statement->execute([$code]);
        $row = $statement->fetch();
        $this->assertIsArray($row, 'Không thấy booking của test.');
        return $row;
    }

    /** @return list<array<string,mixed>> */
    private function itemsOf(int $bookingId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM booking_items WHERE booking_id = ? ORDER BY seat_id');
        $statement->execute([$bookingId]);
        return $statement->fetchAll();
    }

    /** Cùng mốc DB cho đơn và ghế, để expiry được kích hoạt mà không phải chờ đồng hồ thật. */
    private function forceBookingExpired(string $code): void
    {
        $booking = $this->bookingByCode($code);
        $past = $this->at($this->dbNow()->modify('-1 second'));
        $this->pdo->prepare('UPDATE bookings SET expires_at = ? WHERE id = ?')->execute([$past, $booking['id']]);
        $this->pdo->prepare("UPDATE showtime_seats SET expires_at = ? WHERE booking_id = ? AND status = 'pending_payment'")
            ->execute([$past, $booking['id']]);
    }
}
