<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Core\Database;
use App\Legacy\Models\PaymentReview;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReadService;
use App\Services\Payment\PaymentService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\TestCase;

/** Kiểm snapshot đọc, quyền owner và replay ciphertext bằng fixture tự sở hữu. */
final class PaymentReadServiceTest extends TestCase
{
    use BookingFixtureTrait;

    private Database $database;
    private PaymentGatewayRegistry $registry;
    private PaymentService $payments;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
        $this->database = new Database(null, $this->pdo);
        $this->registry = new PaymentGatewayRegistry(['fake'], 'test', ['secret' => 'read-secret']);
        $this->payments = new PaymentService($this->database, $this->registry, TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32))));
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('PaymentReadServiceTest');
    }

    public function testPaymentReadServiceSelectsWinningAttemptAndPreservesOwnerBoundary(): void
    {
        [$customer, $booking, $attempt] = $this->fixture();
        $reads = new PaymentReadService(LaravelConnection::on($this->pdo), $this->registry);
        $before = $this->databaseState();
        $view = $reads->status($customer['userId'], $customer['sessionId'], $booking['public_code']);
        $this->assertIsArray($view);
        $this->assertSame($attempt['paymentCode'], $view['payment']['code']);
        $this->assertFalse($view['requires_review']);
        $this->assertSame($before, $this->databaseState());
        $row = $this->attemptRow($attempt['paymentCode']);
        $this->pdo->prepare("UPDATE payment_transactions SET reconciliation_state='manual_review' WHERE id=?")->execute([$row['id']]);
        $this->assertTrue($reads->status($customer['userId'], $customer['sessionId'], $booking['public_code'])['requires_review']);
        $this->pdo->prepare("UPDATE payment_transactions SET reconciliation_state='pending' WHERE id=?")->execute([$row['id']]);
        $this->pdo->prepare("UPDATE payment_transactions SET status='failed' WHERE id=?")->execute([$row['id']]);
        $second = $this->payments->startAttempt($booking['public_code'], 'fake', $customer['userId'], $customer['sessionId']);
        $this->assertSame($second['paymentCode'], $reads->status($customer['userId'], $customer['sessionId'], $booking['public_code'])['payment']['code']);
        $this->pdo->prepare("UPDATE payment_transactions SET status='succeeded',captured_amount_vnd=amount_vnd WHERE id=?")->execute([$row['id']]);
        $this->pdo->prepare("UPDATE bookings SET status='confirmed',confirmed_payment_id=? WHERE id=?")->execute([$row['id'], $booking['id']]);
        $this->assertSame($attempt['paymentCode'], $reads->status($customer['userId'], $customer['sessionId'], $booking['public_code'])['payment']['code']);
        (new PaymentReview($this->database))->insert(['transactionId' => $row['id'], 'reason' => 'unknown_outcome', 'notes' => '{}', 'now' => $this->at($this->dbNow())]);
        $this->assertTrue($reads->status($customer['userId'], $customer['sessionId'], $booking['public_code'])['requires_review']);
        $this->expectException(PaymentException::class);
        $reads->status(null, $this->makeSession(), $booking['public_code']);
    }

    public function testReplayAttemptReturnsCurrentCiphertextUrlOnlyWhilePayable(): void
    {
        [$customer, $booking, $attempt] = $this->fixture();
        $row = $this->attemptRow($attempt['paymentCode']);
        $before = $this->databaseState();
        $view = $this->payments->replayAttempt($customer['userId'], $customer['sessionId'], $row['id']);
        $this->assertIsArray($view);
        $this->assertSame($attempt['redirectUrl'], $view['redirectUrl']);
        $this->assertSame($before, $this->databaseState());
        foreach (['creating', 'unknown', 'failed', 'succeeded', 'expired'] as $state) {
            $this->pdo->prepare('UPDATE payment_transactions SET status=?,captured_amount_vnd=IF(?=\'succeeded\',amount_vnd,NULL) WHERE id=?')->execute([$state, $state, $row['id']]);
            $this->assertNull($this->payments->replayAttempt($customer['userId'], $customer['sessionId'], $row['id'])['redirectUrl']);
        }
        $this->pdo->prepare("UPDATE payment_transactions SET status='pending',gateway_expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?")->execute([$row['id']]);
        $this->assertNull($this->payments->replayAttempt($customer['userId'], $customer['sessionId'], $row['id'])['redirectUrl']);
        $this->pdo->prepare('UPDATE payment_transactions SET gateway_expires_at=NULL WHERE id=?')->execute([$row['id']]);
        $this->pdo->prepare('UPDATE bookings SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?')->execute([$booking['id']]);
        $before = $this->databaseState();
        $this->assertNull($this->payments->replayAttempt($customer['userId'], $customer['sessionId'], $row['id'])['redirectUrl']);
        $this->assertSame('expired', (new PaymentReadService(LaravelConnection::on($this->pdo), $this->registry))->status($customer['userId'], $customer['sessionId'], $booking['public_code'])['booking']['status']);
        $this->assertSame($before, $this->databaseState());
        $this->pdo->prepare("UPDATE bookings SET status='cancelled' WHERE id=?")->execute([$booking['id']]);
        $this->assertNull($this->payments->replayAttempt($customer['userId'], $customer['sessionId'], $row['id'])['redirectUrl']);
        $this->expectException(PaymentException::class);
        $this->payments->replayAttempt(null, $this->makeSession(), $row['id']);
    }

    public function testFakePaymentReadBindsOwnerProviderAndMerchant(): void
    {
        [$customer, $booking, $attempt] = $this->fixture();
        $row = $this->attemptRow($attempt['paymentCode']);
        $reads = new PaymentReadService(LaravelConnection::on($this->pdo), $this->registry);
        $before = $this->databaseState();
        $view = $reads->fakePayment($customer['userId'], $customer['sessionId'], $row['merchant_ref']);
        $this->assertSame(['bookingCode' => $booking['public_code'], 'merchantRef' => $row['merchant_ref'], 'amountVnd' => (int) $row['amount_vnd']], $view);
        $this->assertSame($before, $this->databaseState());
        foreach (['provider' => 'vnpay', 'merchant_account_code' => 'OTHER'] as $column => $value) {
            $old = $row[$column];
            $this->pdo->prepare("UPDATE payment_transactions SET {$column}=? WHERE id=?")->execute([$value, $row['id']]);
            try {
                $reads->fakePayment($customer['userId'], $customer['sessionId'], $row['merchant_ref']);
                $this->fail('Binding khác phải bị từ chối.');
            } catch (PaymentException $e) {
                $this->assertSame(PaymentException::BOOKING_NOT_FOUND, $e->reason());
            }
            $this->pdo->prepare("UPDATE payment_transactions SET {$column}=? WHERE id=?")->execute([$old, $row['id']]);
        }
        $this->expectException(PaymentException::class);
        $reads->fakePayment(null, $this->makeSession(), $row['merchant_ref']);
    }

    /** Attempt đang xử lý thắng attempt đã đóng dù id nhỏ hơn; review mở ở attempt khác vẫn đòi đối soát. */
    public function testStatusPrefersActiveAttemptAndSeesReviewsOfEveryAttempt(): void
    {
        [$customer, $booking, $first] = $this->fixture();
        $old = $this->attemptRow($first['paymentCode']);
        $this->pdo->prepare("UPDATE payment_transactions SET status='failed' WHERE id=?")->execute([$old['id']]);
        $second = $this->payments->startAttempt($booking['public_code'], 'fake', $customer['userId'], $customer['sessionId']);
        $new = $this->attemptRow($second['paymentCode']);
        // Đảo vai: attempt id nhỏ đang xử lý, attempt id lớn đã đóng (mỗi lúc chỉ một attempt đang xử lý).
        $this->pdo->prepare("UPDATE payment_transactions SET status='failed' WHERE id=?")->execute([$new['id']]);
        $this->pdo->prepare("UPDATE payment_transactions SET status='pending' WHERE id=?")->execute([$old['id']]);
        $reads = new PaymentReadService(LaravelConnection::on($this->pdo), $this->registry);

        $view = $reads->status($customer['userId'], $customer['sessionId'], $booking['public_code']);
        $this->assertSame($first['paymentCode'], $view['payment']['code']);
        $this->assertFalse($view['requires_review']);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/', $view['server_now']);

        (new PaymentReview($this->database))->insert(['transactionId' => $new['id'], 'reason' => 'unknown_outcome', 'notes' => '{}', 'now' => $this->at($this->dbNow())]);
        $before = $this->databaseState();
        $view = $reads->status($customer['userId'], $customer['sessionId'], $booking['public_code']);
        $this->assertSame($first['paymentCode'], $view['payment']['code']);
        $this->assertTrue($view['requires_review']);
        $this->assertSame($before, $this->databaseState());
    }

    /** Giá trị `status` lệch hoa thường qua được CHECK (collation ci); đường đọc trả nguyên văn, không lỗi. */
    public function testStatusReturnsStoredStatusSpellingAsIs(): void
    {
        [$customer, $booking, $attempt] = $this->fixture();
        $this->pdo->prepare("UPDATE payment_transactions SET status='Pending' WHERE public_code=?")->execute([$attempt['paymentCode']]);

        $view = (new PaymentReadService(LaravelConnection::on($this->pdo), $this->registry))
            ->status($customer['userId'], $customer['sessionId'], $booking['public_code']);

        $this->assertSame('Pending', $view['payment']['status']);
    }

    public function testReplayHidesUrlOnceSalesCloseAlone(): void
    {
        [$customer, $booking, $attempt] = $this->fixture();
        $row = $this->attemptRow($attempt['paymentCode']);
        $replay = fn (): ?string => $this->payments->replayAttempt($customer['userId'], $customer['sessionId'], $row['id'])['redirectUrl'];
        $this->assertSame($attempt['redirectUrl'], $replay());
        // Chỉ đóng bán: đơn còn hạn, attempt còn `pending`.
        $this->pdo->prepare('UPDATE showtimes SET sales_close_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?')
            ->execute([$booking['showtime_id']]);

        $this->assertNull($replay());
    }

    public function testAvailableProvidersExcludesUnimplementedAndDisabledAdapters(): void
    {
        $reads = new PaymentReadService(LaravelConnection::on($this->pdo), $this->registry);
        $this->assertSame([['code' => 'fake', 'label' => 'Thanh toán giả lập (dev/test)']], $reads->availableProviders());
        $this->assertSame([], (new PaymentReadService(LaravelConnection::on($this->pdo), new PaymentGatewayRegistry([], 'test', [])))->availableProviders());
    }

    private function fixture(): array
    {
        $fx = $this->makeFixture();
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $view = (new BookingService(LaravelConnection::on($this->database->pdo())))->createFromHold($customer['sessionId'], $customer['userId'], $hold);
        $booking = $this->bookingByCode($view['code']);
        return [$customer, $booking, $this->payments->startAttempt($view['code'], 'fake', $customer['userId'], $customer['sessionId'])];
    }

    private function attemptRow(string $code): array
    {
        $q = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code=?');
        $q->execute([$code]);
        return $q->fetch();
    }
}
