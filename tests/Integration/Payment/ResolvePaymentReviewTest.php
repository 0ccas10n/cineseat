<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Contracts\Payment\VerifiedNotification;
use App\Database\UtcMySqlConnection;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentQueries;
use App\Services\Payment\PaymentRecordQueries;
use App\Services\Payment\PaymentReviewResolver;
use App\Services\Payment\PaymentService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\ArtisanProcessTrait;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Đóng review "cổng xác nhận không thu tiền" (M3b D8, D9) trên DB verify.
 *
 * @group integration
 */
final class ResolvePaymentReviewTest extends TestCase
{
    use ArtisanProcessTrait;
    use BookingFixtureTrait;

    private const REFERENCE = 'vnpay-portal 2026-11-29 #123';

    private UtcMySqlConnection $database;
    private TokenVault $vault;
    /** @var list<int> lượt do test tạo: audit của review không nằm trong dọn dẹp chung */
    private array $attemptIds = [];

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->database = LaravelConnection::on($this->pdo);
        $this->vault = TokenVault::fromKeySpec('k1:' . base64_encode(str_repeat('a', 32)));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        foreach ($this->attemptIds as $id) {
            $this->pdo->prepare("DELETE FROM audit_logs WHERE entity_type = 'payment_review'
                AND entity_id IN (SELECT id FROM payment_reviews WHERE transaction_id = ?)")->execute([$id]);
        }
        $this->tearDownHoldFixture('ResolvePaymentReviewTest');
    }

    #[DataProvider('unresolvedStatuses')]
    public function testEveryUnresolvedStatusStillBlocksPayment(string $status): void
    {
        $fx = $this->suspect();
        // Lượt đã đóng: chỉ còn review chặn lượt mới.
        $this->pdo->prepare("UPDATE payment_transactions SET status = 'failed' WHERE id = ?")->execute([$fx['id']]);
        $this->pdo->prepare('UPDATE payment_reviews SET status = ? WHERE id = ?')->execute([$status, $fx['review']]);

        $this->assertPayBlocked($fx);
        $records = new PaymentRecordQueries($this->database);
        $this->assertTrue($records->hasUnresolvedReview($fx['id']));
        $this->assertTrue($records->hasUnresolvedCaptureReview($fx['booking_id']));
        $queries = new PaymentQueries($this->database);
        $this->assertSame(1, (int) $queries->statusSnapshot($fx['bookingCode'])['open_review']);
        $this->assertSame(1, (int) $queries->replaySnapshot($fx['id'])['unresolved_review']);
    }

    public static function unresolvedStatuses(): array
    {
        return ['open' => ['open'], 'investigating' => ['investigating'], 'refund_required' => ['refund_required']];
    }

    public function testResolveUnblocksNewAttemptOnPendingBooking(): void
    {
        $fx = $this->suspect();
        $this->assertPayBlocked($fx);

        $this->assertSame('resolved', $this->resolve($fx['review']));

        $review = $this->one('SELECT * FROM payment_reviews WHERE id = ?', $fx['review']);
        $this->assertSame(
            ['resolved', 'confirmed_not_captured', self::REFERENCE, null],
            [$review['status'], $review['resolution_code'], $review['action_reference'], $review['resolved_by']]
        );
        $this->assertNotNull($review['resolved_at']);
        $row = $this->row($fx['id']);
        $this->assertSame(
            ['failed', 'settled', null, null],
            [$row['status'], $row['reconciliation_state'], $row['next_reconcile_at'], $row['captured_amount_vnd']]
        );
        $audit = $this->one(
            "SELECT * FROM audit_logs WHERE entity_type = 'payment_review' AND entity_id = ?",
            $fx['review']
        );
        $this->assertSame(['payment_review.resolved', 'system'], [$audit['action'], $audit['actor_kind']]);
        $this->assertStringContainsString('confirmed_not_captured', (string) $audit['after_safe']);
        $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame('pending', $this->pay($fx)['status']);
    }

    public function testResolveKeepsBlockWhileAnotherReviewUnresolved(): void
    {
        $fx = $this->suspect();
        $this->notify($fx, 'amount', 76000, VerifiedNotification::FAILED);
        $reviews = $this->pdo->query('SELECT id FROM payment_reviews WHERE transaction_id = ' . $fx['id'] . ' ORDER BY id')
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(2, $reviews);

        $this->resolve((int) $reviews[0]);

        $row = $this->row($fx['id']);
        $this->assertSame(['pending', 'manual_review'], [$row['status'], $row['reconciliation_state']]);
        $this->assertPayBlocked($fx);

        $this->resolve((int) $reviews[1]);

        $this->assertSame('failed', $this->row($fx['id'])['status']);
        $this->assertSame('pending', $this->pay($fx)['status']);
    }

    public function testRefusesCapturedAttemptAndMoneyReasons(): void
    {
        // Nghi ngờ rồi thành công: review `unknown_outcome` nhưng lượt đã thu tiền.
        $captured = $this->suspect();
        $this->notify($captured, 'captured', 75000, VerifiedNotification::CAPTURED);
        $this->assertRefused($captured['review'], PaymentException::REVIEW_NOT_RESOLVABLE);

        $late = $this->attempt();
        (new BookingService(LaravelConnection::on($this->pdo)))
            ->cancelPending($late['customer']['userId'], $late['customer']['sessionId'], $late['bookingCode']);
        $this->notify($late, 'late', 75000, VerifiedNotification::CAPTURED);
        $review = (int) $this->one('SELECT id FROM payment_reviews WHERE transaction_id = ?', $late['id'])['id'];
        $this->assertRefused($review, PaymentException::REVIEW_NOT_RESOLVABLE);
    }

    public function testRefusesAlreadyResolvedAndUnknownReview(): void
    {
        $fx = $this->suspect();
        $this->resolve($fx['review']);
        $before = $this->one('SELECT * FROM payment_reviews WHERE id = ?', $fx['review']);

        $this->assertRefused($fx['review'], PaymentException::REVIEW_NOT_RESOLVABLE);
        $this->assertRefused(999999999, PaymentException::REVIEW_NOT_FOUND);

        $this->assertSame($before, $this->one('SELECT * FROM payment_reviews WHERE id = ?', $fx['review']));
        $this->assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'payment_review' AND entity_id = " . $fx['review']
        )->fetchColumn());
    }

    public function testResolveDoesNotReviveExpiredBooking(): void
    {
        $fx = $this->suspect();
        $this->pdo->prepare('UPDATE bookings SET expires_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$fx['booking_id']]);
        (new BookingService(LaravelConnection::on($this->pdo)))->expireDueBookings($fx['showtimeId']);

        $this->resolve($fx['review']);

        $this->assertSame('expired', $this->bookingByCode($fx['bookingCode'])['status']);
        $row = $this->row($fx['id']);
        $this->assertSame(['expired', 'settled', null], [$row['status'], $row['reconciliation_state'], $row['next_reconcile_at']]);
    }

    /** Query đang chạy có thể mang về bằng chứng đã thu: đóng review lúc này sẽ vứt bằng chứng đó. */
    public function testRefusesWhileQueryInFlight(): void
    {
        $fx = $this->suspect();
        $this->pdo->prepare("UPDATE payment_transactions SET reconciliation_state = 'pending', reconcile_locked_by = 'worker',
            reconcile_locked_until = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 60 SECOND) WHERE id = ?")->execute([$fx['id']]);
        $before = $this->row($fx['id']);

        $this->assertRefused($fx['review'], PaymentException::REVIEW_BUSY);
        $this->assertSame($before, $this->row($fx['id']));

        $this->pdo->prepare('UPDATE payment_transactions SET reconcile_locked_until = UTC_TIMESTAMP(6) WHERE id = ?')
            ->execute([$fx['id']]);
        $this->assertSame('resolved', $this->resolve($fx['review']));
        $row = $this->row($fx['id']);
        $this->assertSame(['settled', null, null], [$row['reconciliation_state'], $row['reconcile_locked_by'], $row['reconcile_locked_until']]);
    }

    /** Cổng báo nghi ngờ lần nữa sau khi đã đóng: bằng chứng mới phải chặn lại, không gắn lặng vào dòng đã đóng. */
    public function testNewEvidenceReopensResolvedReview(): void
    {
        $fx = $this->suspect();
        $this->resolve($fx['review']);

        $this->notify($fx, 'suspect-again', 75000, VerifiedNotification::SUSPECT);

        $review = $this->one('SELECT * FROM payment_reviews WHERE id = ?', $fx['review']);
        $this->assertSame(
            ['open', null, null, null],
            [$review['status'], $review['resolution_code'], $review['action_reference'], $review['resolved_at']]
        );
        $this->assertSame('manual_review', $this->row($fx['id'])['reconciliation_state']);
        $this->assertPayBlocked($fx);
        $audit = $this->one(
            "SELECT * FROM audit_logs WHERE action = 'payment_review.reopened' AND entity_id = ?",
            $fx['review']
        );
        $this->assertStringContainsString(self::REFERENCE, (string) $audit['before_safe']);
        $this->assertSame('resolved', $this->resolve($fx['review']));
    }

    public function testRepeatedEvidenceDoesNotReopen(): void
    {
        $fx = $this->suspect();
        $this->resolve($fx['review']);

        $this->notify($fx, 'suspect', 75000, VerifiedNotification::SUSPECT);

        $this->assertSame('resolved', $this->one('SELECT status FROM payment_reviews WHERE id = ?', $fx['review'])['status']);
        $this->assertSame('pending', $this->pay($fx)['status']);
    }

    public function testCommandExitCodes(): void
    {
        $fx = $this->suspect();
        $command = ['cinema:resolve-payment-review', (string) $fx['review'], '--reference=' . self::REFERENCE];

        foreach ([
            ['cinema:resolve-payment-review', 'abc', '--reference=x'],
            ['cinema:resolve-payment-review', (string) $fx['review']],
            ['cinema:resolve-payment-review', (string) $fx['review'], '--reference=   '],
            ['cinema:resolve-payment-review', (string) $fx['review'], '--reference=' . str_repeat('a', 129)],
            ['cinema:resolve-payment-review', (string) $fx['review'], "--reference=a\nb"],
        ] as $invalid) {
            $run = $this->runArtisan($invalid);
            $this->assertSame(2, $run['exit'], $run['stdout'] . $run['stderr']);
        }
        $this->assertSame('open', $this->one('SELECT status FROM payment_reviews WHERE id = ?', $fx['review'])['status']);

        $done = $this->runArtisan($command);
        $this->assertSame(0, $done['exit'], $done['stdout'] . $done['stderr']);
        $this->assertSame('review=' . $fx['review'] . " result=resolved\n", $done['stdout']);

        $again = $this->runArtisan($command);
        $this->assertSame(1, $again['exit'], $again['stdout'] . $again['stderr']);
        $this->assertStringContainsString('REVIEW_NOT_RESOLVABLE', $again['stderr']);
        $this->assertStringNotContainsString(self::REFERENCE, $again['stdout'] . $again['stderr']);
    }

    /** @return array<string,mixed> lượt đang chờ người đối soát vì cổng báo nghi ngờ */
    private function suspect(): array
    {
        $fx = $this->attempt();
        $this->notify($fx, 'suspect', 75000, VerifiedNotification::SUSPECT);

        return $fx + ['review' => (int) $this->one('SELECT id FROM payment_reviews WHERE transaction_id = ?', $fx['id'])['id']];
    }

    /** @return array<string,mixed> */
    private function attempt(): array
    {
        $fixture = $this->makeFixture();
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fixture['showtimeId'], [$fixture['seats'][0]]);
        $booking = (new BookingService(LaravelConnection::on($this->pdo)))->createFromHold($customer['sessionId'], $customer['userId'], $hold);
        $fx = ['bookingCode' => $booking['code'], 'showtimeId' => $fixture['showtimeId'], 'customer' => $customer];
        $view = $this->pay($fx);
        $row = $this->one('SELECT id, booking_id, merchant_ref FROM payment_transactions WHERE public_code = ?', $view['paymentCode']);

        $this->attemptIds[] = (int) $row['id'];

        return ['id' => (int) $row['id'], 'booking_id' => (int) $row['booking_id'], 'ref' => $row['merchant_ref']] + $fx;
    }

    private function notify(array $fx, string $key, int $amount, string $outcome): void
    {
        $notification = new VerifiedNotification($fx['ref'], null, $amount, $outcome, hash('sha256', $fx['ref'] . $key, true), null, []);
        $this->service()->applyVerified('fake', $notification, $key, 'ipn');
    }

    private function pay(array $fx): array
    {
        return $this->service()->startAttempt($fx['bookingCode'], 'fake', $fx['customer']['userId'], $fx['customer']['sessionId']);
    }

    private function service(): PaymentService
    {
        $registry = PaymentGatewayRegistry::fromConfig(
            ['enabled_providers' => ['fake'], 'fake' => ['secret' => 'resolve-secret']],
            'test'
        );

        return new PaymentService($this->database, $registry, $this->vault);
    }

    private function resolve(int $reviewId): string
    {
        return (new PaymentReviewResolver($this->database))->resolveNotCaptured($reviewId, self::REFERENCE);
    }

    private function assertRefused(int $reviewId, string $reason): void
    {
        try {
            $this->resolve($reviewId);
            $this->fail('Phải từ chối đóng review ' . $reviewId);
        } catch (PaymentException $e) {
            $this->assertSame($reason, $e->reason());
        }
        $this->assertFalse($this->pdo->inTransaction());
    }

    private function assertPayBlocked(array $fx): void
    {
        try {
            $this->pay($fx);
            $this->fail('Đơn còn khoản chưa xác định không được mở lượt mới.');
        } catch (PaymentException $e) {
            $this->assertSame(PaymentException::ATTEMPT_IN_PROGRESS, $e->reason());
        }
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        return $this->one('SELECT * FROM payment_transactions WHERE id = ?', $id);
    }

    /** @return array<string,mixed> */
    private function one(string $sql, int|string $value): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$value]);
        $row = $statement->fetch();
        $this->assertIsArray($row, $sql);

        return $row;
    }
}
