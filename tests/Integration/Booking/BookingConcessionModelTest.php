<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Core\Database;
use App\Legacy\Models\BookingConcession;
use App\Services\BookingQueries;
use App\Tests\Support\LaravelConnection;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Round-trip BookingConcession + ràng buộc schema 003; ghi nằm trong transaction
 * được rollback ở tearDown (khuôn `BookingModelTest`).
 *
 * @group integration
 */
final class BookingConcessionModelTest extends TestCase
{
    use BookingFixtureTrait;

    private BookingConcession $concessions;
    private BookingQueries $queries;
    private int $bookingId;
    private int $concessionIdA;
    private int $concessionIdB;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->concessions = new BookingConcession(new Database(null, $this->pdo));
        $this->queries = new BookingQueries(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();

        $fixture = $this->makeFixture();
        $customer = $this->makeCustomer();
        $code = $this->holdFor($customer['sessionId'], $fixture['showtimeId'], array_slice($fixture['seats'], 0, 1));
        $hold = $this->holdByCode($code);
        $this->concessionIdA = $this->seedConcession(['name' => 'Bắp rang']);
        $this->concessionIdB = $this->seedConcession(['name' => 'Nước ngọt']);
        $now = $this->dbNow();
        $this->pdo->prepare(
            'INSERT INTO bookings (public_code, user_id, session_id, showtime_id, hold_id,
                                   customer_name, customer_email, subtotal_vnd, discount_vnd, total_vnd,
                                   expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?)'
        )->execute([
            bin2hex(random_bytes(24)), $customer['userId'], $customer['sessionId'], $fixture['showtimeId'],
            (int) $hold['id'], 'Khách test', 'booking-concession-model@example.com',
            $this->at($now->modify('+600 seconds')), $this->at($now), $this->at($now),
        ]);
        $this->bookingId = (int) $this->pdo->lastInsertId();
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('BookingConcessionModelTest');
    }

    public function testInsertManyAndFindByBookingRoundTrip(): void
    {
        $now = $this->at($this->dbNow());
        $rows = [
            [
                'concessionId' => $this->concessionIdB,
                'sku' => 'sku-b',
                'name' => 'Nước ngọt',
                'quantity' => 1,
                'unitPriceVnd' => 15000,
                'lineTotalVnd' => 15000,
            ],
            [
                'concessionId' => $this->concessionIdA,
                'sku' => 'sku-a',
                'name' => 'Bắp rang',
                'quantity' => 2,
                'unitPriceVnd' => 25000,
                'lineTotalVnd' => 50000,
            ],
        ];

        $this->assertSame(2, $this->queries->insertConcessions($this->bookingId, $rows, $now));
        $this->assertSame([
            ['name' => 'Nước ngọt', 'quantity' => 1, 'unitPriceVnd' => 15000, 'lineTotalVnd' => 15000],
            ['name' => 'Bắp rang', 'quantity' => 2, 'unitPriceVnd' => 25000, 'lineTotalVnd' => 50000],
        ], $this->concessions->findByBooking($this->bookingId));
    }

    public function testInsertManyWithEmptyListIsNoop(): void
    {
        $this->assertSame(0, $this->queries->insertConcessions($this->bookingId, [], $this->at($this->dbNow())));
        $this->assertSame([], $this->concessions->findByBooking($this->bookingId));
    }

    public function testDuplicateConcessionPerBookingRejectedByDb(): void
    {
        $now = $this->at($this->dbNow());
        $row = [
            'concessionId' => $this->concessionIdA,
            'sku' => 'sku-a',
            'name' => 'Bắp rang',
            'quantity' => 1,
            'unitPriceVnd' => 25000,
            'lineTotalVnd' => 25000,
        ];
        $this->queries->insertConcessions($this->bookingId, [$row], $now);
        try {
            $this->queries->insertConcessions($this->bookingId, [$row], $now);
        } catch (PDOException $e) {
            $this->assertSame('23000', $e->errorInfo[0]);
            $this->assertStringContainsString('uq_booking_concessions_booking_concession', $e->getMessage());
            return;
        }
        $this->fail('Hai dòng cùng booking_id + concession_id phải bị UNIQUE từ chối.');
    }

    public function testQuantityOutOfRangeRejectedByDb(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('ck_booking_concessions_quantity_range');
        $this->pdo->prepare(
            'INSERT INTO booking_concessions (booking_id, concession_id, sku_snapshot, name_snapshot,
                                              quantity, unit_price_vnd, line_total_vnd)
             VALUES (?, ?, ?, ?, 21, 25000, 525000)'
        )->execute([$this->bookingId, $this->concessionIdA, 'sku-a', 'Bắp rang']);
    }

    public function testLineTotalMustEqualQuantityTimesUnitPriceRejectedByDb(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('ck_booking_concessions_line_eq_qty_unit');
        $this->pdo->prepare(
            'INSERT INTO booking_concessions (booking_id, concession_id, sku_snapshot, name_snapshot,
                                              quantity, unit_price_vnd, line_total_vnd)
             VALUES (?, ?, ?, ?, 2, 25000, 49999)'
        )->execute([$this->bookingId, $this->concessionIdA, 'sku-a', 'Bắp rang']);
    }
}
