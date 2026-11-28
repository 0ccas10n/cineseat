<?php

declare(strict_types=1);

namespace App\Tests\Integration\Outbox;

use App\Contracts\Payment\VerifiedNotification;
use App\Tests\Support\TestDatabase as Database;
use App\Jobs\SendBookingConfirmedMail;
use App\Services\BookingService;
use App\Services\Payment\ApplyOutcome;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Services\Crypto\TokenVault;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\BookingMailJobs;
use App\Tests\Support\LaravelConnection;
use PDO;

trait OutboxFixtureTrait
{
    use BookingFixtureTrait;

    private TokenVault $tokenVault;
    private string $tokenKeySpec;

    private function setUpOutboxFixture(): void
    {
        $this->setUpHoldFixture();
        $this->tokenKeySpec = 'k1:' . base64_encode(random_bytes(32));
        $this->tokenVault = TokenVault::fromKeySpec($this->tokenKeySpec);
        $this->lockAndSnapshot();
    }

    private function tearDownOutboxFixture(string $label): void
    {
        $this->tearDownHoldFixture($label);
    }

    private function secondPdo(): PDO
    {
        $pdo = Database::fromConfig(require dirname(__DIR__, 3) . '/config/cinema/database.php')->pdo();
        $identity = $pdo->query('SELECT DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid')->fetch(PDO::FETCH_NUM);
        $this->assertSame(
            ['cinema_booking_test', 'cinema_app@%', '8.4.11', getenv('CINEMA_VERIFY_SERVER_UUID')],
            $identity
        );

        return $pdo;
    }

    /**
     * Đơn đã confirmed qua service thật, kèm job email của nó và nội dung job đã giải mã.
     *
     * @return array{booking:array<string,mixed>,job:array{row:array<string,mixed>,job:SendBookingConfirmedMail},payload:array<string,mixed>}
     */
    private function confirmedBooking(bool $guest = true, int $seatCount = 1, bool $withConcession = false): array
    {
        $showtime = $this->makeFixture();
        $contact = [];
        if ($guest) {
            $customer = ['userId' => null, 'sessionId' => $this->makeSession()];
            $contact = ['name' => 'Khách vãng lai', 'email' => 'guest-' . bin2hex(random_bytes(6)) . '@example.com'];
        } else {
            $customer = $this->makeCustomer();
        }

        $hold = $this->holdFor(
            $customer['sessionId'],
            $showtime['showtimeId'],
            array_slice($showtime['seats'], 0, $seatCount)
        );
        $concessions = $withConcession
            ? [['concession_id' => $this->seedConcession(['name' => 'Combo bắp & nước']), 'quantity' => 2]]
            : [];
        $database = new Database(null, $this->pdo);
        $view = (new BookingService(LaravelConnection::on($database->pdo())))->createFromHold(
            $customer['sessionId'],
            $customer['userId'],
            $hold,
            $contact,
            $concessions
        );
        $payments = new PaymentService(
            LaravelConnection::on($database->pdo()),
            PaymentGatewayRegistry::fromConfig(
                ['enabled_providers' => ['fake'], 'fake' => ['secret' => 'm5a1-test']],
                'test'
            ),
            $this->tokenVault
        );
        $started = $payments->startAttempt($view['code'], 'fake', $customer['userId'], $customer['sessionId']);
        $statement = $this->pdo->prepare(
            'SELECT merchant_ref, amount_vnd FROM payment_transactions WHERE public_code = ?'
        );
        $statement->execute([$started['paymentCode']]);
        $attempt = $statement->fetch();
        $this->assertIsArray($attempt);
        $notification = new VerifiedNotification(
            $attempt['merchant_ref'],
            null,
            (int) $attempt['amount_vnd'],
            VerifiedNotification::CAPTURED,
            random_bytes(32),
            null,
            ['outcome' => VerifiedNotification::CAPTURED]
        );
        $applied = $payments->applyVerified('fake', $notification, 'm5a1-test-captured', 'ipn');
        $this->assertSame(ApplyOutcome::CONFIRMED, $applied->outcome);

        $booking = $this->bookingByCode($view['code']);
        $jobs = BookingMailJobs::of($this->pdo, (int) $booking['id']);
        $this->assertCount(1, $jobs);
        $payload = BookingMailJobs::data($this->tokenVault, $jobs[0]['job']);

        return ['booking' => $booking, 'job' => $jobs[0], 'payload' => $payload];
    }
}
