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
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use PDO;
use PDOException;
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
        // F1: đồng hồ DB ghim ở mốc có phần lẻ, nên `UTC_TIMESTAMP()` thiếu micro giây sẽ lộ.
        $this->pdo->exec('SET timestamp=1700000000.123456');
        try {
            $this->assertSame(
                '2023-11-14T22:13:20.123456Z',
                $reads->status($customer['userId'], $customer['sessionId'], $booking['public_code'])['server_now']
            );
        } finally {
            $this->pdo->exec('SET timestamp=0');
        }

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

    /** Lỗi truy vấn ra khỏi service là lỗi driver, không mang SQL và giá trị bind của Laravel. */
    public function testQueryFailureLeavesServiceWithoutBindings(): void
    {
        [$customer, $booking, $attempt] = $this->fixture();
        $merchantRef = $this->attemptRow($attempt['paymentCode'])['merchant_ref'];
        $cases = [
            ['/UTC_TIMESTAMP/', $booking['public_code'], fn (PaymentReadService $reads) => $reads->status($customer['userId'], $customer['sessionId'], $booking['public_code'])],
            ['/from `payment_transactions`/', $merchantRef, fn (PaymentReadService $reads) => $reads->fakePayment($customer['userId'], $customer['sessionId'], $merchantRef)],
        ];
        foreach ($cases as [$sql, $secret, $call]) {
            $fault = $this->extraPdo(FaultInjectingPdo::class);
            $fault->failExecute($sql, 1, 1205);
            $caught = null;
            try {
                $call(new PaymentReadService(LaravelConnection::on($fault), $this->registry));
            } catch (PDOException $e) {
                $caught = $e;
            }
            $this->assertSame(1, $fault->executeCount($sql), 'Lỗi phải thật sự được tiêm.');
            // Đúng lỗi driver đã tiêm, không bọc thêm: không còn đường nào dẫn tới SQL hay giá trị bind.
            $this->assertNotNull($caught);
            $this->assertSame(PDOException::class, $caught::class);
            $this->assertNull($caught->getPrevious());
            $this->assertSame(1205, $caught->errorInfo[1]);
            $this->assertStringContainsString('injected by FaultInjectingPdo', $caught->getMessage());
            $this->assertStringNotContainsString($secret, $caught->getMessage());
        }
    }

    /** Connection thật của app dùng native prepare: quyền chủ đơn và kiểu giá trị phải như PDO emulate. */
    public function testReadsBehaveTheSameWithNativePrepares(): void
    {
        [$customer, $booking, $attempt] = $this->fixture();
        $row = $this->attemptRow($attempt['paymentCode']);
        $native = $this->extraPdo(PDO::class);
        $native->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $reads = new PaymentReadService(LaravelConnection::on($native), $this->registry);

        $view = $reads->status($customer['userId'], $customer['sessionId'], $booking['public_code']);
        $this->assertSame($attempt['paymentCode'], $view['payment']['code']);
        $this->assertFalse($view['requires_review']);
        $this->assertSame(
            (int) $row['amount_vnd'],
            $reads->fakePayment($customer['userId'], $customer['sessionId'], $row['merchant_ref'])['amountVnd']
        );
        (new PaymentReview($this->database))->insert(['transactionId' => $row['id'], 'reason' => 'unknown_outcome', 'notes' => '{}', 'now' => $this->at($this->dbNow())]);
        $this->assertTrue($reads->status($customer['userId'], $customer['sessionId'], $booking['public_code'])['requires_review']);

        $other = $this->makeCustomer();
        $denied = [
            'khách lạ' => fn () => $reads->status(null, $this->makeSession(), $booking['public_code']),
            'user khác xem trạng thái' => fn () => $reads->status($other['userId'], $other['sessionId'], $booking['public_code']),
            'user khác mở cổng giả' => fn () => $reads->fakePayment($other['userId'], $other['sessionId'], $row['merchant_ref']),
        ];
        foreach ($denied as $case => $call) {
            try {
                $call();
                $this->fail($case . ' phải bị từ chối.');
            } catch (PaymentException $e) {
                $this->assertSame(PaymentException::BOOKING_NOT_FOUND, $e->reason(), $case);
            }
        }
    }

    /**
     * @template T of PDO
     * @param class-string<T> $class
     * @return T
     */
    private function extraPdo(string $class): PDO
    {
        $pdo = new $class(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD')
        );
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return $pdo;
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
