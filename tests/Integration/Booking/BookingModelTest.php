<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Core\Database;
use App\Legacy\Models\BookingItem;
use App\Services\BookingQueries;
use App\Tests\Support\LaravelConnection;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm round-trip và constraint schema 003; ghi model nằm trong transaction được rollback ở tearDown.
 *
 * @group integration
 */
final class BookingModelTest extends TestCase
{
    use BookingFixtureTrait;

    private BookingQueries $bookings;
    private BookingItem $items;
    /** @var array{showtimeId:int,roomId:int,seats:list<int>} */
    private array $fixture;
    /** @var array<string,mixed> */
    private array $pending;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $database = new Database(null, $this->pdo);
        $this->bookings = new BookingQueries(LaravelConnection::on($this->pdo));
        $this->items = new BookingItem($database);
        $this->lockAndSnapshot();
        $this->fixture = $this->makeFixture();
        $customer = $this->makeCustomer();
        // HoldService tự sở hữu transaction; tạo hold trước transaction riêng của model.
        $code = $this->holdFor($customer['sessionId'], $this->fixture['showtimeId'], array_slice($this->fixture['seats'], 0, 2));
        $hold = $this->holdByCode($code);
        $now = $this->dbNow();
        $this->pending = [
            'publicCode' => bin2hex(random_bytes(24)),
            'userId' => $customer['userId'],
            'sessionId' => $customer['sessionId'],
            'showtimeId' => $this->fixture['showtimeId'],
            'holdId' => (int) $hold['id'],
            'customerName' => 'Khách booking test',
            'customerEmail' => 'holdtest-model@example.com',
            'customerPhone' => '0900000000',
            'subtotalVnd' => 195000,
            'expiresAt' => $this->at($now->modify('+600 seconds')),
            'now' => $this->at($now),
        ];
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('BookingModelTest');
    }

    public function testInsertPendingAndItemsRoundTrip(): void
    {
        $id = $this->bookings->insertPending($this->pending);
        // Đảo thứ tự input để kiểm findByBooking sắp theo seat_id, không theo thứ tự INSERT.
        $rows = [
            ['seat_id' => $this->fixture['seats'][1], 'seat_code' => 'A2', 'seat_type' => 'Ghế hold test', 'price_vnd' => 120000],
            ['seat_id' => $this->fixture['seats'][0], 'seat_code' => 'A1', 'seat_type' => 'Ghế hold test', 'price_vnd' => 75000],
        ];
        $this->assertSame(2, $this->bookings->insertItems($id, $this->fixture['showtimeId'], $rows, $this->pending['now']));
        $this->assertSame([
            ['seatCode' => 'A1', 'seatType' => 'Ghế hold test', 'priceVnd' => 75000],
            ['seatCode' => 'A2', 'seatType' => 'Ghế hold test', 'priceVnd' => 120000],
        ], $this->items->findByBooking($id));
        $this->assertSame($this->items->findByBooking($id), $this->bookings->itemsOf($id));

        $row = $this->bookings->findByCode($this->pending['publicCode']);
        $this->assertNotNull($row);
        $this->assertSame($id, (int) $row['id']);
        $this->assertSame('pending_payment', $row['status']);
        $this->assertSame(195000, (int) $row['subtotal_vnd']);
        $this->assertSame(0, (int) $row['discount_vnd']);
        $this->assertSame(195000, (int) $row['total_vnd']);
        $this->assertSame('VND', $row['currency']);
        $this->assertSame(1, (int) $row['version']);
        $this->assertSame($this->pending['now'], $row['created_at']);
        $this->assertSame($this->pending['now'], $row['updated_at']);
        $this->assertSame($row, $this->bookings->lockByHold($this->pending['holdId']));
        $this->assertSame($row, $this->bookings->lockByCode($this->pending['publicCode']));
        foreach ($this->itemsOf($id) as $item) {
            $this->assertSame(0, (int) $item['discount_vnd']);
            $this->assertSame((int) $item['unit_price_vnd'], (int) $item['final_price_vnd']);
        }
    }

    public function testHoldIdIsUniqueAcrossBookings(): void
    {
        $this->bookings->insertPending($this->pending);
        $second = array_replace($this->pending, ['publicCode' => bin2hex(random_bytes(24))]);
        try {
            $this->bookings->insertPending($second);
        } catch (PDOException $e) {
            $this->assertSame('23000', $e->errorInfo[0]);
            $this->assertStringContainsString('uq_bookings_hold_id', $e->getMessage());
            return;
        }
        $this->fail('Hai booking cùng hold_id phải bị UNIQUE từ chối.');
    }

    public function testTotalMustEqualSubtotalMinusDiscount(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('ck_bookings_total_eq_subtotal_minus_discount');
        $this->pdo->prepare(
            'INSERT INTO bookings (public_code, user_id, session_id, showtime_id, hold_id,
                                  customer_name, customer_email, subtotal_vnd, discount_vnd, total_vnd, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 195000, 0, 194999, ?)'
        )->execute([
            $this->pending['publicCode'], $this->pending['userId'], $this->pending['sessionId'],
            $this->pending['showtimeId'], $this->pending['holdId'], $this->pending['customerName'],
            $this->pending['customerEmail'], $this->pending['expiresAt'],
        ]);
    }

    public function testBookingItemFinalPriceCheck(): void
    {
        $id = $this->bookings->insertPending($this->pending);
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('ck_booking_items_final_eq_unit_minus_discount');
        $this->pdo->prepare(
            'INSERT INTO booking_items (booking_id, showtime_id, seat_id, seat_code_snapshot,
                                        seat_type_snapshot, unit_price_vnd, discount_vnd, final_price_vnd)
             VALUES (?, ?, ?, ?, ?, 75000, 0, 74999)'
        )->execute([$id, $this->fixture['showtimeId'], $this->fixture['seats'][0], 'A1', 'Ghế hold test']);
    }
}
