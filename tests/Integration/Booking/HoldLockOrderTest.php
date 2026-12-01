<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Tests\Support\TestDatabase as Database;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\HoldService;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\TestCase;

/**
 * Thứ tự khóa của một thao tác giữ ghế phải dọn cả hold và đơn tới hạn (P7 r2 B6): suất → hold tới hạn →
 * ghế của hold → mọi đơn → mọi attempt → ghế của từng đơn → hold của phiên → ghế yêu cầu.
 *
 * @group integration
 */
final class HoldLockOrderTest extends TestCase
{
    use BookingFixtureTrait;

    private ?FaultInjectingPdo $fault = null;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        if ($this->fault?->inTransaction()) {
            $this->cleanupBlocked = 'fault PDO còn transaction mở';
        }
        $this->fault = null;
        $this->tearDownHoldFixture('HoldLockOrderTest');
    }

    public function testCreateLocksInCanonicalOrderAndClosesAttemptsBeforeSeats(): void
    {
        $fx = $this->makeFixture();
        $database = new Database(null, $this->pdo);
        $payments = new PaymentService(
            LaravelConnection::on($database->pdo()),
            PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['fake'], 'fake' => ['secret' => 'lock-order']], 'test'),
            TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)))
        );
        $codes = [];
        foreach ([0, 1] as $seatIndex) {
            $customer = $this->makeCustomer();
            $hold = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][$seatIndex]]);
            $codes[] = (new BookingService(LaravelConnection::on($database->pdo())))->createFromHold($customer['sessionId'], $customer['userId'], $hold)['code'];
            $payments->startAttempt(end($codes), 'fake', $customer['userId'], $customer['sessionId']);
            if ($seatIndex === 0) {
                // Đơn đầu có thêm một attempt đã kết thúc: vẫn phải được khóa, không bị đổi.
                $this->pdo->prepare(
                    "UPDATE payment_transactions SET status = 'failed' WHERE booking_id = ?"
                )->execute([$this->bookingByCode(end($codes))['id']]);
                $payments->startAttempt(end($codes), 'fake', $customer['userId'], $customer['sessionId']);
            }
        }
        $stale = $this->holdFor($this->makeSession(), $fx['showtimeId'], [$fx['seats'][2]]);
        $this->forceExpired($stale);
        foreach ($codes as $code) {
            $this->forceBookingExpired($code);
        }
        $this->fault = $fault = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $fault->query('SELECT DATABASE()')->fetchColumn());
        $session = $this->makeSession();

        (new HoldService(LaravelConnection::on($fault)))->create($session, $fx['showtimeId'], [$fx['seats'][5]]);

        $events = $fault->events();
        $this->assertSame(['SET TRANSACTION ISOLATION LEVEL READ COMMITTED', 'BEGIN'], array_slice($events, 0, 2));
        $this->assertSame('COMMIT', end($events));
        $this->assertStringContainsString('UTC_TIMESTAMP(6)', $events[3], 'DB now đọc ngay sau khi khóa suất.');
        $locks = [];
        foreach ($events as $sql) {
            if (str_ends_with($sql, ' for update') && preg_match('/ from `(\w+)`/', $sql, $m) === 1) {
                $locks[] = $m[1];
            }
        }
        $this->assertSame([
            'showtimes',
            'seat_holds', 'showtime_seats',
            'bookings', 'payment_transactions', 'showtime_seats', 'showtime_seats',
            'seat_holds', 'showtime_seats',
        ], $locks);
        foreach ([
            '/from `seat_holds` where `showtime_id` = \? and `status` = \? and `expires_at` <= \? order by `id` asc for update\z/',
            '/from `bookings` where `showtime_id` = \? and `status` = \? and `expires_at` <= \? order by `id` asc for update\z/',
            '/from `payment_transactions` where `booking_id` in \(\?, \?\) order by `id` asc for update\z/',
            '/from `showtime_seats` where `showtime_id` = \? and `booking_id` = \? and `status` = \? order by `seat_id` asc for update\z/',
            '/from `showtime_seats` where `showtime_id` = \? and `seat_id` in \(\?\) order by `seat_id` asc for update\z/',
        ] as $pattern) {
            $this->assertNotEmpty(preg_grep($pattern, $events), $pattern);
        }
        $closed = array_keys(preg_grep('/\AUPDATE payment_transactions SET status = \'expired\'/', $events));
        $released = array_keys(preg_grep('/\Aupdate `showtime_seats` set `version`.*`booking_id` = \?/s', $events));
        $this->assertCount(1, $closed);
        $this->assertNotEmpty($released);
        $this->assertLessThan(min($released), $closed[0], 'Đóng attempt trước khi thả ghế của đơn.');

        $count = $this->pdo->prepare(
            "SELECT COUNT(*) FROM payment_transactions p JOIN bookings b ON b.id = p.booking_id
             WHERE b.showtime_id = ? AND p.status = 'expired' AND b.status = 'expired'"
        );
        $count->execute([$fx['showtimeId']]);
        $this->assertSame(2, (int) $count->fetchColumn());
        $statuses = $this->pdo->prepare(
            'SELECT p.status FROM payment_transactions p JOIN bookings b ON b.id = p.booking_id
             WHERE b.showtime_id = ? ORDER BY p.id'
        );
        $statuses->execute([$fx['showtimeId']]);
        $this->assertSame(['failed', 'expired', 'expired'], array_column($statuses->fetchAll(), 'status'));
    }
}
