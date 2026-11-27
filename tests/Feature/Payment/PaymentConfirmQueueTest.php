<?php

declare(strict_types=1);

namespace App\Tests\Feature\Payment;

use App\Contracts\Payment\VerifiedNotification;
use App\Database\UtcMySqlConnection;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\ApplyOutcome;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\BookingMailJobs;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use PDOException;
use PHPUnit\Framework\TestCase;

/** Job email xác nhận nằm trong đúng transaction confirm của thanh toán (E7). Chỉ chạy trên verify stack. */
final class PaymentConfirmQueueTest extends TestCase
{
    use BookingFixtureTrait;

    private const SECRET = 'confirm-queue-secret';
    private const CONTACT = ['name' => 'Khách hàng đợi', 'email' => 'guest-0a1b2c3d4e5f@example.com'];
    private const JOB_INSERT = '/insert into `jobs`/';

    private TokenVault $vault;
    private PaymentGatewayRegistry $registry;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
        $this->vault = TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)));
        $this->registry = new PaymentGatewayRegistry(['fake'], 'test', ['secret' => self::SECRET]);
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('PaymentConfirmQueueTest');
    }

    public function test_job_absent_when_confirm_transaction_rolls_back(): void
    {
        [$booking, $capture] = $this->pendingCapture();
        $fault = $this->faultPdo();
        $queued = 0;
        $fault->afterExecute(self::JOB_INSERT, static function () use (&$queued): void {
            $queued++;
        });
        // Câu ghi cuối của confirm, chạy sau khi job đã được đẩy.
        $fault->failExecute('/UPDATE payment_notifications SET processed_at/', 1, 1452);
        $caught = null;
        try {
            $this->service(LaravelConnection::on($fault))->applyVerified('fake', $capture, 'raw', 'ipn');
        } catch (PDOException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught);
        $this->assertSame($fault->lastInjected(), $caught);
        $this->assertSame(1, $queued, 'Job phải đã được đẩy trong transaction.');
        $this->assertSame([], BookingMailJobs::of($this->pdo, (int) $booking['id']));
        $this->assertSame('pending_payment', $this->bookingByCode($booking['public_code'])['status']);
    }

    public function test_job_present_after_commit(): void
    {
        [$booking, $capture] = $this->pendingCapture();

        $outcome = $this->service(LaravelConnection::on($this->pdo))->applyVerified('fake', $capture, 'raw', 'ipn');

        $this->assertSame(ApplyOutcome::CONFIRMED, $outcome->outcome);
        $jobs = BookingMailJobs::of($this->pdo, (int) $booking['id']);
        $this->assertCount(1, $jobs);
        ['row' => $row, 'job' => $job] = $jobs[0];
        $this->assertSame(['default', 0, null], [$row['queue'], (int) $row['attempts'], $row['reserved_at']]);
        $this->assertSame('k1', $job->keyId);
        $data = BookingMailJobs::data($this->vault, $job);
        $this->assertSame($booking['public_code'], $data['bookingCode']);
        $this->assertCount(1, $data['tickets']);
        $this->assertIsString($data['accessToken']);
        foreach ([$data['accessToken'], $data['tickets'][0]['rawToken'], self::CONTACT['email'], self::CONTACT['name']] as $secret) {
            $this->assertStringNotContainsString($secret, $row['payload']);
        }
        $settings = json_decode($row['payload'], true);
        $this->assertSame([6, '60,300,900,3600,14400'], [$settings['maxTries'], $settings['backoff']]);

        // Capture gửi lại không đẩy thêm job.
        $replay = $this->service(LaravelConnection::on($this->pdo))->applyVerified('fake', $capture, 'raw', 'ipn');
        $this->assertSame(ApplyOutcome::REPLAYED, $replay->outcome);
        $this->assertCount(1, BookingMailJobs::of($this->pdo, (int) $booking['id']));
    }

    public function test_job_uses_the_service_connection(): void
    {
        [$booking, $capture] = $this->pendingCapture();
        $fault = $this->faultPdo();
        $seenBeforeCommit = null;
        $fault->afterExecute(self::JOB_INSERT, function () use (&$seenBeforeCommit, $booking): void {
            // Connection khác (ngoài transaction) chưa được thấy job.
            $seenBeforeCommit = count(BookingMailJobs::of($this->pdo, (int) $booking['id']));
        });

        $this->service(LaravelConnection::on($fault))->applyVerified('fake', $capture, 'raw', 'ipn');

        $this->assertSame(0, $seenBeforeCommit);
        $this->assertCount(1, BookingMailJobs::of($this->pdo, (int) $booking['id']));
    }

    private function service(UtcMySqlConnection $connection): PaymentService
    {
        return new PaymentService($connection, $this->registry, $this->vault);
    }

    /** @return array{0:array<string,mixed>,1:VerifiedNotification} đơn vãng lai một ghế và capture đúng số tiền */
    private function pendingCapture(): array
    {
        $fx = $this->makeFixture();
        $sessionId = $this->makeSession();
        $hold = $this->holdFor($sessionId, $fx['showtimeId'], [$fx['seats'][0]]);
        $connection = LaravelConnection::on($this->pdo);
        $code = (new BookingService($connection))->createFromHold($sessionId, null, $hold, self::CONTACT)['code'];
        $view = $this->service($connection)->startAttempt($code, 'fake', null, $sessionId);
        $query = $this->pdo->prepare('SELECT merchant_ref, amount_vnd FROM payment_transactions WHERE public_code = ?');
        $query->execute([$view['paymentCode']]);
        $attempt = $query->fetch();
        $capture = new VerifiedNotification(
            $attempt['merchant_ref'],
            null,
            (int) $attempt['amount_vnd'],
            VerifiedNotification::CAPTURED,
            random_bytes(32),
            null,
            ['merchant_ref' => $attempt['merchant_ref']]
        );

        return [$this->bookingByCode($code), $capture];
    }

    private function faultPdo(): FaultInjectingPdo
    {
        return new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD')
        );
    }
}
