<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Contracts\Payment\VerifiedNotification;
use App\Core\Database;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\ApplyOutcome;
use App\Services\Payment\BookingAccessTokenIssuer;
use App\Services\Payment\OutboxWriter;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Services\Payment\TicketIssuer;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * `PaymentService::applyVerified()` + `TicketIssuer` + `BookingAccessTokenIssuer` + `OutboxWriter`
 * (M2b) — booking/attempt thật từ `BookingService`/`PaymentService::startAttempt()` (M2a),
 * `VerifiedNotification` dựng trực tiếp (không qua HTTP/`FakeGateway::verifyNotification()` —
 * chưa có route, D3 plan M2b).
 *
 * @group integration
 */
final class PaymentServiceApplyVerifiedTest extends TestCase
{
    use BookingFixtureTrait;

    private const FAKE_SECRET = 'unit-secret';

    private BookingService $bookingService;
    private TokenVault $tokenVault;
    /** @var array{userId:?int,sessionId:int} */
    private array $customer;
    private int $showtimeId;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->bookingService = new BookingService(LaravelConnection::on($this->pdo));
        $this->tokenVault = TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('PaymentServiceApplyVerifiedTest');
    }

    // ==============================================================
    // Task 2 — TicketIssuer / BookingAccessTokenIssuer / OutboxWriter trực tiếp
    // ==============================================================

    public function testTicketIssuerIssuesOneTicketPerBookingItemWithDistinctRawTokens(): void
    {
        ['bookingCode' => $bookingCode] = $this->bookingWithSeats(2, guest: false);
        $booking = $this->bookingByCode($bookingCode);
        $now = $this->at($this->dbNow());

        $issued = (new TicketIssuer(new Database(null, $this->pdo), $this->tokenVault))
            ->issueForBooking((int) $booking['id'], (int) $booking['showtime_id'], $now);

        $this->assertCount(2, $issued);
        $this->assertNotSame($issued[0]['rawToken'], $issued[1]['rawToken']);
        $rows = $this->ticketsOf((int) $booking['id']);
        $this->assertCount(2, $rows);
        foreach ($rows as $index => $row) {
            $raw = $this->rawTokenForTicketId($issued, (int) $row['id']);
            $this->assertSame(hash('sha256', $raw, true), $row['qr_token_hash']);
            $this->assertSame('issued', $row['state']);
        }
    }

    public function testBookingAccessTokenIssuerSkipsWhenBookingHasUser(): void
    {
        ['bookingCode' => $bookingCode] = $this->bookingWithSeats(1, guest: false);
        $booking = $this->bookingByCode($bookingCode);
        $issuer = new BookingAccessTokenIssuer(new Database(null, $this->pdo), $this->tokenVault);

        $raw = $issuer->issueForConfirmedBooking($booking, $this->dbNow()->modify('+1 day'), $this->at($this->dbNow()));

        $this->assertNull($raw);
        $this->assertSame(0, $this->countAccessTokens((int) $booking['id']));
    }

    public function testBookingAccessTokenIssuerIssuesOneRowWhenGuest(): void
    {
        ['bookingCode' => $bookingCode] = $this->bookingWithSeats(1, guest: true);
        $booking = $this->bookingByCode($bookingCode);
        $issuer = new BookingAccessTokenIssuer(new Database(null, $this->pdo), $this->tokenVault);

        $raw = $issuer->issueForConfirmedBooking($booking, $this->dbNow()->modify('+1 day'), $this->at($this->dbNow()));

        $this->assertIsString($raw);
        $rows = $this->accessTokensOf((int) $booking['id']);
        $this->assertCount(1, $rows);
        $this->assertSame(hash('sha256', $raw, true), $rows[0]['token_hash']);
        $this->assertSame('view_booking', $rows[0]['purpose']);
    }

    public function testOutboxWriterEnqueuesDecryptablePayload(): void
    {
        // Review độc lập (F6): dedupe_key không gắn showtime/booking của fixture ⇒ deleteOwned()
        // không tự dọn — PHẢI try/finally, không để assertion fail phía trên bỏ sót DELETE (lần
        // test sau sẽ vướng UQ dedupe_key + tearDown baseline lệch).
        $writer = new OutboxWriter(new Database(null, $this->pdo), $this->tokenVault);
        $payload = ['bookingCode' => 'abc', 'tickets' => [['ticketId' => 1, 'rawToken' => 'raw-xyz']]];
        $dedupeKey = 'booking-confirmed:999999:v1:' . bin2hex(random_bytes(4));

        try {
            $writer->enqueue('booking_confirmed', 'booking', 999999, $dedupeKey, $payload, $this->at($this->dbNow()));

            $row = $this->outboxByDedupeKey($dedupeKey);
            $this->assertNotNull($row);
            $decrypted = json_decode($this->tokenVault->decrypt($row['payload_ciphertext'], $row['key_id']), true);
            $this->assertSame($payload, $decrypted);
        } finally {
            $this->pdo->prepare('DELETE FROM outbox_messages WHERE dedupe_key = ?')->execute([$dedupeKey]);
        }
    }

    // ==============================================================
    // Review Focus 1 — cùng một commit hoặc không gì cả
    // ==============================================================

    public function testGuestConfirmCommitsTicketsTokenAndOutboxTogether(): void
    {
        $fx = $this->pendingAttempt(seatCount: 2, guest: true);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);

        $outcome = $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');

        $this->assertSame(ApplyOutcome::CONFIRMED, $outcome->outcome);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertSame('confirmed', $booking['status']);
        $this->assertNotNull($booking['confirmed_payment_id']);
        $this->assertSame('succeeded', $this->paymentByCode($fx['paymentCode'])['status']);
        $seatStatuses = $this->seatStatusesOf((int) $booking['id']);
        $this->assertSame(['sold', 'sold'], $seatStatuses);
        $tickets = $this->ticketsOf((int) $booking['id']);
        $this->assertCount(2, $tickets);
        $accessTokens = $this->accessTokensOf((int) $booking['id']);
        $this->assertCount(1, $accessTokens);
        $outbox = $this->outboxOf((int) $booking['id']);
        $this->assertCount(1, $outbox);
        $payload = json_decode($this->tokenVault->decrypt($outbox[0]['payload_ciphertext'], $outbox[0]['key_id']), true);
        $this->assertSame($fx['bookingCode'], $payload['bookingCode']);
        $this->assertCount(2, $payload['tickets']);
        $this->assertIsString($payload['accessToken']);
        $this->assertSame(hash('sha256', $payload['accessToken'], true), $accessTokens[0]['token_hash']);
    }

    /** P10: capture sau hạn không được xác nhận dù cron chưa chạy. */
    public function testConfirmRejectsCaptureAfterDeadlineEvenWhenAttemptStillOpen(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $this->forceBookingExpired($fx['bookingCode']);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);

        $outcome = $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');

        $this->assertSame('late_capture', $outcome->outcome);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertSame('expired', $booking['status']);
        $this->assertCount(0, $this->ticketsOf((int) $booking['id']));
        $this->assertSame('succeeded', $this->paymentByCode($fx['paymentCode'])['status']);
    }

    /** N1: cố định DB clock tại đúng deadline, không phụ thuộc độ trễ giữa hai statement. */
    public function testCaptureExactlyAtDeadlineIsLateCapture(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        try {
            $this->pdo->exec('SET timestamp = ' . $this->dbNow()->getTimestamp());
            $deadline = $this->at($this->dbNow());
            $this->pdo->prepare('UPDATE bookings SET expires_at = ? WHERE public_code = ?')->execute([$deadline, $fx['bookingCode']]);
            $this->assertSame($deadline, $this->bookingByCode($fx['bookingCode'])['expires_at']);
            $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
            $outcome = $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');
            $this->assertSame('late_capture', $outcome->outcome);
            $this->assertSame('expired', $this->bookingByCode($fx['bookingCode'])['status']);
        } finally {
            $this->pdo->exec('SET timestamp = 0');
        }
    }

    /** F3: lỗi encode trước INSERT cũng phải đóng transaction do service sở hữu. */
    public function testUnmatchedInvalidUtf8ClosesTransaction(): void
    {
        $notification = new VerifiedNotification(
            'unmatched-' . bin2hex(random_bytes(16)), null, 75000, VerifiedNotification::CAPTURED,
            random_bytes(32), null, ['invalid' => "\xB1"]
        );
        $caught = null;
        try {
            $this->service()->applyVerified('fake', $notification, 'invalid-utf8-test', 'ipn');
        } catch (Throwable $e) {
            $caught = $e;
        }
        $this->assertInstanceOf(\JsonException::class, $caught);
        $this->assertFalse($this->pdo->inTransaction(), 'Lỗi encode không được bỏ ngỏ transaction.');
    }

    /**
     * F1: kiểm đúng phần tử, không chỉ số lượng allocation.
     * @dataProvider allocationMismatchCases
     */
    public function testAllocationMismatchPreservesCaptureAndCreatesIntegrityReview(string $kind, bool $terminal): void
    {
        $fx = $this->pendingAttempt(seatCount: 2, guest: true);
        if ($terminal) {
            $failed = $this->notificationFor($fx['attempt'], 150000, VerifiedNotification::FAILED);
            $this->service()->applyVerified('fake', $failed, $this->rawBodyFor($failed), 'ipn');
        }
        $booking = $this->bookingByCode($fx['bookingCode']);
        $items = $this->itemsOf((int) $booking['id']);
        $this->pdo->prepare(
            "UPDATE showtime_seats SET status = 'available', booking_id = NULL, hold_id = NULL, expires_at = NULL
             WHERE showtime_id = ? AND seat_id = ?"
        )->execute([$this->showtimeId, $items[1]['seat_id']]);
        if ($kind === 'empty') {
            $this->pdo->prepare("UPDATE showtime_seats SET status = 'available', booking_id = NULL, hold_id = NULL, expires_at = NULL WHERE booking_id = ?")
                ->execute([$booking['id']]);
        }
        $other = $this->makeCustomer();
        $otherHold = $this->holdFor($other['sessionId'], $this->showtimeId, [(int) $items[1]['seat_id']]);
        $otherView = $this->bookingService->createFromHold($other['sessionId'], $other['userId'], $otherHold);
        $otherBooking = $this->bookingByCode($otherView['code']);
        $otherSeats = $this->seatStatusesOf((int) $otherBooking['id']);
        if ($kind === 'same_count') {
            $this->pdo->prepare(
                "UPDATE showtime_seats SET status = 'pending_payment', booking_id = ?, hold_id = ?, expires_at = ?
                 WHERE showtime_id = ? AND status = 'available' AND seat_id <> ? ORDER BY seat_id LIMIT 1"
            )->execute([$booking['id'], $booking['hold_id'], $booking['expires_at'], $this->showtimeId, $items[1]['seat_id']]);
        }
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);

        $outcome = null;
        $caught = null;
        try {
            $outcome = $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');
        } catch (PaymentException $e) {
            $caught = $e;
        }
        $payment = $this->paymentByCode($fx['paymentCode']);
        $this->assertSame(150000, $payment['captured_amount_vnd'], 'Lệch tập ghế không được làm mất capture đã verified.');
        $this->assertNull($caught, $caught?->getMessage() ?? '');
        $this->assertSame(ApplyOutcome::UNKNOWN_OUTCOME, $outcome->outcome);
        $this->assertSame('cancelled', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame('succeeded', $payment['status']);
        $this->assertSame(150000, (int) $payment['captured_amount_vnd']);
        $this->assertSame('manual_review', $payment['reconciliation_state']);
        $this->assertSame([], $this->seatStatusesOf((int) $booking['id']));
        $this->assertSame($otherBooking, $this->bookingByCode($otherView['code']));
        $this->assertSame($otherSeats, $this->seatStatusesOf((int) $otherBooking['id']));
        $this->assertCount(0, $this->ticketsOf((int) $booking['id']));
        $this->assertCount(0, $this->outboxOf((int) $booking['id']));
        $this->assertSame(0, $this->countAccessTokens((int) $booking['id']));
        $this->assertSame('unknown_outcome', $this->notificationByEventKey($notification->eventKey)['result_code']);
        $review = $this->pdo->prepare('SELECT * FROM payment_reviews WHERE transaction_id = ?');
        $review->execute([$payment['id']]);
        $rows = $review->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertSame('unknown_outcome', $rows[0]['reason']);
        $this->assertSame('allocation_integrity', $rows[0]['notes']);
        $this->assertSame('open', $rows[0]['status']);
        $this->assertSame((int) $rows[0]['id'], $outcome->reviewId);
        $refund = $this->pdo->prepare('SELECT COUNT(*) FROM refunds WHERE transaction_id = ?');
        $refund->execute([$payment['id']]);
        $this->assertSame(0, (int) $refund->fetchColumn());
        $this->assertNull($outcome->refundId);
    }

    public static function allocationMismatchCases(): array
    {
        $cases = [];
        foreach (['missing', 'same_count', 'empty'] as $kind) {
            foreach ([false, true] as $terminal) {
                $cases[$kind . ($terminal ? '_terminal' : '_pending')] = [$kind, $terminal];
            }
        }
        return $cases;
    }

    /** P11/P15: đơn đã hủy vẫn phải ghi nhận capture và yêu cầu bù trừ. */
    public function testCaptureAfterCancelIsLateCapture(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $this->bookingService->cancelPending($this->customer['userId'], $this->customer['sessionId'], $fx['bookingCode']);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');
        $this->assertSame('late_capture', $outcome->outcome);
        $this->assertSame('cancelled', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertSame('succeeded', $this->paymentByCode($fx['paymentCode'])['status']);
        $this->assertFinancialRows($outcome, $fx['attempt'], (int) $fx['attempt']['amount_vnd'], 'late_capture');
    }

    /** Kiểm tiền thật, liên kết review và trạng thái chưa thực thi hoàn tiền. */
    private function assertFinancialRows(ApplyOutcome $outcome, array $attempt, int $amount, string $reason): void
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_reviews WHERE transaction_id = ?');
        $statement->execute([$attempt['id']]);
        $reviews = $statement->fetchAll();
        $this->assertCount(1, $reviews);
        $this->assertSame($reason, $reviews[0]['reason']);
        $this->assertSame('open', $reviews[0]['status']);
        $this->assertSame((int) $reviews[0]['id'], $outcome->reviewId);
        $statement = $this->pdo->prepare('SELECT * FROM refunds WHERE transaction_id = ?');
        $statement->execute([$attempt['id']]);
        $refunds = $statement->fetchAll();
        $this->assertCount(1, $refunds);
        $this->assertSame($amount, (int) $refunds[0]['amount_vnd']);
        $this->assertSame((int) $reviews[0]['id'], (int) $refunds[0]['review_id']);
        $this->assertSame((int) $refunds[0]['id'], $outcome->refundId);
        $this->assertSame($attempt['provider'], $refunds[0]['provider']);
        $this->assertSame($attempt['merchant_account_code'], $refunds[0]['merchant_account_code']);
        $this->assertSame('requested', $refunds[0]['status']);
        $this->assertNull($refunds[0]['requested_by']);
    }

    public function testLateCorrectCaptureOnFailedAttemptAutoConfirmsWhenNoCompetingAttempt(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $failed = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::FAILED);
        $this->service()->applyVerified('fake', $failed, $this->rawBodyFor($failed), 'ipn');
        $capture = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $capture, $this->rawBodyFor($capture), 'ipn');
        $this->assertSame('confirmed', $outcome->outcome);
        $this->assertSame('succeeded', $this->paymentByCode($fx['paymentCode'])['status']);
        $this->assertCount(1, $this->ticketsOf((int) $this->bookingByCode($fx['bookingCode'])['id']));
    }

    public function testCaptureAfterCronExpiryIsLateCapture(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $this->forceBookingExpired($fx['bookingCode']);
        $database = new Database(null, $this->pdo);
        $this->pdo->beginTransaction();
        try {
            (new \App\Legacy\Models\Showtime($database))->lockById($this->showtimeId);
            $this->assertSame(1, (new \App\Services\BookingExpiry(\App\Database\PdoConnection::borrow($this->pdo)))->expireDue($this->showtimeId, $this->at($this->dbNow())));
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $this->pdo->prepare("UPDATE payment_transactions SET status = 'expired' WHERE id = ?")->execute([$fx['attempt']['id']]);
        $capture = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $capture, $this->rawBodyFor($capture), 'ipn');
        $this->assertSame('late_capture', $outcome->outcome);
        $this->assertSame('expired', $this->bookingByCode($fx['bookingCode'])['status']);
        $this->assertFinancialRows($outcome, $fx['attempt'], $capture->amountVnd, 'late_capture');
    }

    public function testDuplicateCaptureSecondAttemptOnConfirmedBookingRecordsReviewAndRefund(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $failed = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::FAILED);
        $this->service()->applyVerified('fake', $failed, $this->rawBodyFor($failed), 'ipn');
        $view = $this->service()->startAttempt($fx['bookingCode'], 'fake', $this->customer['userId'], $this->customer['sessionId']);
        $secondAttempt = $this->paymentByCode($view['paymentCode']);
        $second = $this->notificationFor($secondAttempt, (int) $secondAttempt['amount_vnd'], VerifiedNotification::CAPTURED);
        $this->service()->applyVerified('fake', $second, $this->rawBodyFor($second), 'ipn');
        $booking = $this->bookingByCode($fx['bookingCode']);
        $tickets = $this->ticketsOf((int) $booking['id']);
        $first = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $first, $this->rawBodyFor($first), 'ipn');
        $this->assertSame('duplicate_capture', $outcome->outcome);
        $this->assertFinancialRows($outcome, $fx['attempt'], $first->amountVnd, 'duplicate_capture');
        $this->assertSame($booking, $this->bookingByCode($fx['bookingCode']));
        $this->assertSame($tickets, $this->ticketsOf((int) $booking['id']));
    }

    public function testSucceededAttemptWithMissingStoredGatewayIdReplaysSameMoney(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $first = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $this->service()->applyVerified('fake', $first, $this->rawBodyFor($first), 'ipn');
        $attempt = $this->paymentByCode($fx['paymentCode']);
        $this->assertNull($attempt['gateway_transaction_id']);
        $second = $this->notificationFor($attempt, (int) $attempt['amount_vnd'], VerifiedNotification::CAPTURED, 'newly-supplied-id', 'new-id');
        $outcome = $this->service()->applyVerified('fake', $second, $this->rawBodyFor($second), 'ipn');
        $this->assertSame('replayed', $outcome->outcome);
        $this->assertNull($outcome->reviewId);
        $this->assertSame($attempt, $this->paymentByCode($fx['paymentCode']));
    }

    public function testAmountMismatchOnAlreadyClosedBookingOnlyRecordsReview(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $this->bookingService->cancelPending($this->customer['userId'], $this->customer['sessionId'], $fx['bookingCode']);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $capture = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'] + 123, VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $capture, $this->rawBodyFor($capture), 'ipn');
        $this->assertSame('amount_mismatch', $outcome->outcome);
        $this->assertSame($booking, $this->bookingByCode($fx['bookingCode']));
        $this->assertFinancialRows($outcome, $fx['attempt'], $capture->amountVnd, 'amount_mismatch');
        $this->assertCount(0, $this->ticketsOf((int) $booking['id']));
    }

    public function testExistingReviewAndRefundAreReused(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $database = new Database(null, $this->pdo);
        $now = $this->at($this->dbNow());
        $amount = (int) $fx['attempt']['amount_vnd'] + 1;
        $reviewId = (new \App\Legacy\Models\PaymentReview($database))->insert([
            'transactionId' => (int) $fx['attempt']['id'], 'reason' => 'amount_mismatch', 'notes' => 'legacy', 'now' => $now,
        ]);
        $refundId = (new \App\Services\Payment\RefundService($database))->requestCompensation(
            (int) $fx['attempt']['id'], $reviewId, $amount, 'fake', 'FAKE', 'amount_mismatch', $now
        );
        $capture = $this->notificationFor($fx['attempt'], $amount, VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $capture, $this->rawBodyFor($capture), 'ipn');
        $this->assertSame($reviewId, $outcome->reviewId);
        $this->assertSame($refundId, $outcome->refundId);
        $this->assertFinancialRows($outcome, $fx['attempt'], $amount, 'amount_mismatch');
    }

    public function testAuthenticatedConfirmIssuesNoAccessToken(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);

        $outcome = $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');

        $this->assertSame(ApplyOutcome::CONFIRMED, $outcome->outcome);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertCount(1, $this->ticketsOf((int) $booking['id']));
        $this->assertSame(0, $this->countAccessTokens((int) $booking['id']));
        $outbox = $this->outboxOf((int) $booking['id']);
        $payload = json_decode($this->tokenVault->decrypt($outbox[0]['payload_ciphertext'], $outbox[0]['key_id']), true);
        $this->assertNull($payload['accessToken']);
    }

    /** Lỗi tiêm vào đúng lúc INSERT booking_access_tokens — mọi thứ khác đã ghi trước đó phải rollback theo. */
    public function testFailureAfterTokenInsertRollsBackEverything(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: true);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $fault = $this->faultPdo();
        $fault->failExecute('/INSERT INTO booking_access_tokens/', 1, 1452);
        $service = new PaymentService(
            new Database(null, $fault),
            PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['fake'], 'fake' => ['secret' => self::FAKE_SECRET]], 'test'),
            $this->tokenVault
        );

        $threw = null;
        try {
            $service->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');
        } catch (Throwable $e) {
            $threw = $e;
        }
        $this->assertNotNull($threw, 'applyVerified phải ném lỗi khi insert booking_access_tokens lỗi.');
        $this->assertSame(1, $fault->rollbackCallCount());

        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertSame('pending_payment', $booking['status']);
        $this->assertNull($booking['confirmed_payment_id']);
        $this->assertSame('pending', $this->paymentByCode($fx['paymentCode'])['status']);
        $this->assertSame(['pending_payment'], $this->seatStatusesOf((int) $booking['id']));
        $this->assertCount(0, $this->ticketsOf((int) $booking['id']));
        $this->assertSame(0, $this->countAccessTokens((int) $booking['id']));
        $this->assertCount(0, $this->outboxOf((int) $booking['id']));
        $this->assertNull($this->notificationByEventKey($notification->eventKey), 'Dòng payment_notifications cũng phải rollback.');
    }

    // ==============================================================
    // Nhánh fail rõ ràng từ gateway (D1)
    // ==============================================================

    public function testGatewayFailedOutcomeMarksAttemptFailedBookingUnchanged(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::FAILED);

        $outcome = $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');

        $this->assertSame(ApplyOutcome::FAILED, $outcome->outcome);
        $this->assertSame('failed', $this->paymentByCode($fx['paymentCode'])['status']);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertSame('pending_payment', $booking['status']);
        $this->assertSame(['pending_payment'], $this->seatStatusesOf((int) $booking['id']));
        $notificationRow = $this->notificationByEventKey($notification->eventKey);
        $this->assertSame('failed_by_gateway', $notificationRow['result_code']);
    }

    // ==============================================================
    // Review Focus 2 — replay IPN
    // ==============================================================

    public function testReplayedNotificationIsIdempotentNoOp(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: true);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $service = $this->service();

        $first = $service->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');
        $this->assertSame(ApplyOutcome::CONFIRMED, $first->outcome);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $ticketsBefore = $this->ticketsOf((int) $booking['id']);
        $outboxBefore = $this->outboxOf((int) $booking['id']);

        $second = $service->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');

        $this->assertSame(ApplyOutcome::REPLAYED, $second->outcome);
        $this->assertSame($ticketsBefore, $this->ticketsOf((int) $booking['id']));
        $this->assertSame($outboxBefore, $this->outboxOf((int) $booking['id']));
        $this->assertSame(1, $this->countNotificationsByEventKey($notification->eventKey));
    }

    public function testReprocessingLegacyDeferredReviewNotificationResolvesToConcreteOutcome(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'] + 1, VerifiedNotification::CAPTURED);
        $id = $this->seedDeferred($fx['attempt'], $notification);
        $outcome = $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');
        $this->assertSame('amount_mismatch', $outcome->outcome);
        $row = $this->notificationByEventKey($notification->eventKey);
        $this->assertSame($id, (int) $row['id']);
        $this->assertSame('amount_mismatch', $row['result_code']);
        $replay = $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');
        $this->assertSame('replayed', $replay->outcome);
        $this->assertSame(1, $this->countNotificationsByEventKey($notification->eventKey));
        $this->assertFinancialRows($outcome, $fx['attempt'], $notification->amountVnd, 'amount_mismatch');
    }

    public function testDeadlockFirstAttemptRetriesWithoutDuplicateFinancialRows(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'] + 1, VerifiedNotification::CAPTURED);
        $fault = $this->faultPdo();
        $fault->failExecute('/INSERT INTO refunds/', 1, 1213, true);
        $service = new PaymentService(
            new Database(null, $fault),
            PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['fake'], 'fake' => ['secret' => self::FAKE_SECRET]], 'test'),
            $this->tokenVault
        );
        $outcome = $service->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');
        $this->assertSame('amount_mismatch', $outcome->outcome);
        $this->assertSame(2, $fault->executeCount('/INSERT INTO refunds/'));
        $this->assertSame(2, $fault->executeCount('/merchant_ref =/'));
        $this->assertSame(1, $this->countNotificationsByEventKey($notification->eventKey));
        $this->assertFinancialRows($outcome, $fx['attempt'], $notification->amountVnd, 'amount_mismatch');
        $this->assertFalse($fault->inTransaction());
    }

    /** @dataProvider retryFailureCases */
    public function testRetryIsBoundedAndRollbackLeavesNoPartialRows(int $code, int $times, bool $serverRollback): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $capture = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'] + 1, VerifiedNotification::CAPTURED);
        $fault = $this->faultPdo();
        $fault->failExecute('/INSERT INTO refunds/', $times, $code, $serverRollback);
        $service = new PaymentService(
            new Database(null, $fault),
            PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['fake'], 'fake' => ['secret' => self::FAKE_SECRET]], 'test'),
            $this->tokenVault
        );
        $caught = null;
        $outcome = null;
        try {
            $outcome = $service->applyVerified('fake', $capture, $this->rawBodyFor($capture), 'ipn');
        } catch (\PDOException $e) {
            $caught = $e;
        }
        if ($code === 1205 && $times === 1) {
            $this->assertNull($caught);
            $this->assertSame(2, $fault->executeCount('/INSERT INTO refunds/'));
            $this->assertFinancialRows($outcome, $fx['attempt'], $capture->amountVnd, 'amount_mismatch');
        } else {
            $this->assertInstanceOf(\PDOException::class, $caught);
            $this->assertSame($code, (int) $caught->errorInfo[1]);
            $this->assertSame($code === 1213 ? 2 : 1, $fault->executeCount('/INSERT INTO refunds/'));
            $this->assertSame('pending', $this->paymentByCode($fx['paymentCode'])['status']);
            $this->assertSame('pending_payment', $this->bookingByCode($fx['bookingCode'])['status']);
            $this->assertNull($this->notificationByEventKey($capture->eventKey));
            foreach (['payment_reviews', 'refunds'] as $table) {
                $statement = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE transaction_id = ?");
                $statement->execute([$fx['attempt']['id']]);
                $this->assertSame(0, (int) $statement->fetchColumn());
            }
        }
        $this->assertFalse($fault->inTransaction());
    }

    public static function retryFailureCases(): array
    {
        return ['timeout_retry' => [1205, 1, false], 'deadlock_twice' => [1213, 2, true], 'refund_fk_failure' => [1452, 1, false]];
    }

    /** Dựng dòng legacy thuộc attempt fixture để teardown luôn dọn được. */
    private function seedDeferred(array $attempt, VerifiedNotification $notification): int
    {
        $model = new \App\Legacy\Models\PaymentNotification(new Database(null, $this->pdo));
        $now = $this->at($this->dbNow());
        $id = $model->insertReceived([
            'provider' => 'fake', 'eventKey' => $notification->eventKey, 'merchantRef' => $notification->merchantRef,
            'transactionId' => (int) $attempt['id'], 'source' => 'ipn', 'observedAmountVnd' => $notification->amountVnd,
            'signatureValid' => true, 'payloadHash' => hash('sha256', $this->rawBodyFor($notification), true),
            'safePayload' => json_encode($notification->rawSafe, JSON_THROW_ON_ERROR), 'now' => $now,
        ]);
        $model->markProcessed($id, 'deferred_review', $now);
        return $id;
    }

    public function testAmountMismatchCancelsPendingBookingRecordsReviewAndRefund(): void
    {
        $fx = $this->pendingAttempt(seatCount: 2, guest: false);
        $amount = (int) $fx['attempt']['amount_vnd'] + 1;
        $notification = $this->notificationFor($fx['attempt'], $amount, VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');
        $this->assertSame('amount_mismatch', $outcome->outcome);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertSame('cancelled', $booking['status']);
        $this->assertSame([], $this->seatStatusesOf((int) $booking['id']));
        $this->assertCount(0, $this->ticketsOf((int) $booking['id']));
        $attempt = $this->paymentByCode($fx['paymentCode']);
        $this->assertSame('succeeded', $attempt['status']);
        $this->assertSame($amount, (int) $attempt['captured_amount_vnd']);
        $this->assertFinancialRows($outcome, $attempt, $amount, 'amount_mismatch');
    }

    public function testSecondCapturedSignalOnSucceededAttemptWithSameMoneyIsReplayed(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: true);
        $first = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED, 'gateway-1');
        $this->service()->applyVerified('fake', $first, $this->rawBodyFor($first), 'ipn');
        $booking = $this->bookingByCode($fx['bookingCode']);
        $attempt = $this->paymentByCode($fx['paymentCode']);
        $tickets = $this->ticketsOf((int) $booking['id']);
        $this->forceBookingExpired($fx['bookingCode']);
        $second = $this->notificationFor($attempt, (int) $attempt['amount_vnd'], VerifiedNotification::CAPTURED, 'gateway-1', 'redelivery');
        $outcome = $this->service()->applyVerified('fake', $second, $this->rawBodyFor($second), 'ipn');
        $this->assertSame('replayed', $outcome->outcome);
        $this->assertSame($attempt, $this->paymentByCode($fx['paymentCode']));
        $this->assertSame($tickets, $this->ticketsOf((int) $booking['id']));
        $this->assertCount(1, $this->outboxOf((int) $booking['id']));
        $this->assertNull($outcome->reviewId);
        $this->assertNull($outcome->refundId);
    }

    public function testSecondCapturedSignalOnSucceededAttemptWithConflictingMoneyRecordsUnknownOutcomeNoRefund(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $first = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED, 'gateway-original');
        $this->service()->applyVerified('fake', $first, $this->rawBodyFor($first), 'ipn');
        $attempt = $this->paymentByCode($fx['paymentCode']);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $second = $this->notificationFor($attempt, (int) $attempt['amount_vnd'] + 1, VerifiedNotification::CAPTURED, 'gateway-conflict', 'conflict');
        $outcome = $this->service()->applyVerified('fake', $second, $this->rawBodyFor($second), 'ipn');
        $this->assertSame('unknown_outcome', $outcome->outcome);
        $this->assertNotNull($outcome->reviewId);
        $this->assertNull($outcome->refundId);
        $this->assertSame($attempt, $this->paymentByCode($fx['paymentCode']));
        $this->assertSame($booking, $this->bookingByCode($fx['bookingCode']));
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM refunds WHERE transaction_id = ?');
        $statement->execute([$attempt['id']]);
        $this->assertSame(0, (int) $statement->fetchColumn());
    }

    public function testStaleFailedSignalOnAlreadyTerminalAttemptIsIgnoredNoReview(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $first = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $this->service()->applyVerified('fake', $first, $this->rawBodyFor($first), 'ipn');
        $attempt = $this->paymentByCode($fx['paymentCode']);
        $failed = $this->notificationFor($attempt, (int) $attempt['amount_vnd'], VerifiedNotification::FAILED);
        $outcome = $this->service()->applyVerified('fake', $failed, $this->rawBodyFor($failed), 'ipn');
        $this->assertSame('ignored', $outcome->outcome);
        $this->assertNull($outcome->reviewId);
        $this->assertNull($outcome->refundId);
        $this->assertSame($attempt, $this->paymentByCode($fx['paymentCode']));
    }

    public function testLateCorrectCaptureOnFailedAttemptConfirmsEvenWithCompetingActiveAttempt(): void
    {
        $fx = $this->pendingAttempt(seatCount: 2, guest: true);
        $failed = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::FAILED);
        $this->service()->applyVerified('fake', $failed, $this->rawBodyFor($failed), 'ipn');
        $secondView = $this->service()->startAttempt($fx['bookingCode'], 'fake', $this->customer['userId'], $this->customer['sessionId']);
        $secondAttempt = $this->paymentByCode($secondView['paymentCode']);
        $captured = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $captured, $this->rawBodyFor($captured), 'ipn');
        $this->assertSame('confirmed', $outcome->outcome);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $tickets = $this->ticketsOf((int) $booking['id']);
        $this->assertCount(2, $tickets);
        $this->assertSame((int) $fx['attempt']['id'], (int) $booking['confirmed_payment_id']);
        $second = $this->notificationFor($secondAttempt, (int) $secondAttempt['amount_vnd'], VerifiedNotification::CAPTURED);
        $duplicate = $this->service()->applyVerified('fake', $second, $this->rawBodyFor($second), 'ipn');
        $this->assertSame('duplicate_capture', $duplicate->outcome);
        $this->assertFinancialRows($duplicate, $secondAttempt, (int) $secondAttempt['amount_vnd'], 'duplicate_capture');
        $this->assertSame($booking, $this->bookingByCode($fx['bookingCode']));
        $this->assertSame($tickets, $this->ticketsOf((int) $booking['id']));
        $this->assertCount(1, $this->outboxOf((int) $booking['id']));
    }

    public function testNotificationForUnknownMerchantRefIsRejected(): void
    {
        $notification = new VerifiedNotification(
            'merchant-ref-khong-ton-tai-' . bin2hex(random_bytes(6)),
            null,
            100000,
            VerifiedNotification::CAPTURED,
            random_bytes(32),
            null,
            []
        );

        try {
            $this->assertThrowsReason(
                fn () => $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn'),
                PaymentException::NOTIFICATION_TRANSACTION_NOT_FOUND
            );

            // Review độc lập (F1): không chỉ ném — phải ghi audit (transaction_id NULL) TRƯỚC
            // khi ném, không để rơi một notification đã qua kiểm chữ ký mà không có dấu vết nào.
            $row = $this->notificationByEventKey($notification->eventKey);
            $this->assertNotNull($row, 'Phải ghi payment_notifications cho ca không khớp merchant_ref.');
            $this->assertNull($row['transaction_id']);
            $this->assertSame('transaction_not_found', $row['result_code']);
            $this->assertNotNull($row['processed_at']);

            // Replay của chính ca "không khớp" — không ghi thêm dòng, vẫn ném cùng lý do.
            $this->assertThrowsReason(
                fn () => $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn'),
                PaymentException::NOTIFICATION_TRANSACTION_NOT_FOUND
            );
            $this->assertSame(1, $this->countNotificationsByEventKey($notification->eventKey));
        } finally {
            // Không gắn showtime/booking nào của fixture ⇒ deleteOwned() không tự dọn — tự dọn.
            $this->pdo->prepare('DELETE FROM payment_notifications WHERE event_key = ?')->execute([$notification->eventKey]);
        }
    }

    // ==============================================================
    // Review Focus 4/5 — access token + raw token không lộ
    // ==============================================================

    public function testAccessTokenTableHasNoRawToken(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: true);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');

        $booking = $this->bookingByCode($fx['bookingCode']);
        $outbox = $this->outboxOf((int) $booking['id']);
        $payload = json_decode($this->tokenVault->decrypt($outbox[0]['payload_ciphertext'], $outbox[0]['key_id']), true);
        $raw = $payload['accessToken'];
        $this->assertIsString($raw);

        $row = $this->accessTokensOf((int) $booking['id'])[0];
        $this->assertSame(hash('sha256', $raw, true), $row['token_hash']);
        foreach ($row as $column => $value) {
            if (is_string($value)) {
                $this->assertStringNotContainsString($raw, $value, "cột {$column} không được chứa raw token.");
            }
        }
    }

    public function testRawTokensOnlyInsideEncryptedOutboxPayload(): void
    {
        $fx = $this->pendingAttempt(seatCount: 2, guest: true);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn');

        $booking = $this->bookingByCode($fx['bookingCode']);
        $outbox = $this->outboxOf((int) $booking['id']);
        $payload = json_decode($this->tokenVault->decrypt($outbox[0]['payload_ciphertext'], $outbox[0]['key_id']), true);
        $rawTokens = array_merge(
            array_column($payload['tickets'], 'rawToken'),
            [$payload['accessToken']]
        );

        $notificationRow = $this->notificationByEventKey($notification->eventKey);
        $this->assertIsString($notificationRow['safe_payload']);
        foreach ($rawTokens as $raw) {
            $this->assertStringNotContainsString((string) $raw, (string) $notificationRow['safe_payload']);
        }
        foreach ($this->ticketsOf((int) $booking['id']) as $row) {
            foreach ($row as $column => $value) {
                if (is_string($value)) {
                    foreach ($rawTokens as $raw) {
                        $this->assertStringNotContainsString((string) $raw, $value, "tickets.{$column} không được chứa raw token.");
                    }
                }
            }
        }
        foreach ($this->accessTokensOf((int) $booking['id']) as $row) {
            foreach ($row as $column => $value) {
                if (is_string($value)) {
                    foreach ($rawTokens as $raw) {
                        $this->assertStringNotContainsString((string) $raw, $value, "booking_access_tokens.{$column} không được chứa raw token.");
                    }
                }
            }
        }
        $this->assertLogsDoNotContain($rawTokens);
    }

    // ==============================================================
    // Review Focus 2b — 2 connection thật
    // ==============================================================

    /** @dataProvider callbackWorkerCounts */
    public function testTenConcurrentCapturedNotificationsIssueOneTicketSetAndOutbox(int $workers): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: true);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $job = $this->applyVerifiedJob($notification, 'ipn');

        $specs = [];
        for ($i = 1; $i <= $workers; $i++) {
            $specs[] = ['role' => 'w' . $i, 'job' => $job];
        }
        $outcomes = $this->runJobRace($this->showtimeId, $specs);

        $confirmed = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === ApplyOutcome::CONFIRMED));
        $replayed = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === ApplyOutcome::REPLAYED));
        $this->assertCount(1, $confirmed, 'Đúng một worker confirm: ' . json_encode($outcomes));
        $this->assertCount($workers - 1, $replayed, 'Worker còn lại phải replayed: ' . json_encode($outcomes));

        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertCount(1, $this->ticketsOf((int) $booking['id']));
        $this->assertCount(1, $this->outboxOf((int) $booking['id']));
        $this->assertSame(1, $this->countNotificationsByEventKey($notification->eventKey));
    }

    public static function callbackWorkerCounts(): array
    {
        return ['two' => [2], 'ten' => [10]];
    }

    /** Response gateway chỉ được áp sau mutex; barrier nằm sau commit tạo attempt. */
    public function testCreateResultWaitsForShowtimeWithoutHoldingPaymentLocks(): void
    {
        $fx = $this->bookingWithSeats(1, guest: false);
        $outcomes = $this->runJobRace($this->showtimeId, [['role' => 'create', 'job' => [
            'action' => 'start_attempt_delayed_create', 'provider' => 'fake',
            'bookingCode' => $fx['bookingCode'], 'userId' => $this->customer['userId'],
            'sessionId' => $this->customer['sessionId'], 'fakeSecret' => self::FAKE_SECRET,
        ]]], createResultPhase: true);
        $this->assertSame('pending', $outcomes['create']['outcome']);
        $this->assertNotNull($outcomes['create']['redirectUrl']);
        $this->assertSame('pending', $this->paymentByCode($outcomes['create']['paymentCode'])['status']);
    }

    public function testTwoReconcileWorkersClaimSameAttemptOnlyOneQueries(): void
    {
        $fx = $this->pendingAttempt(1, false);
        $job = ['action' => 'reconcile_once', 'fakeSecret' => self::FAKE_SECRET];
        $outcomes = $this->runJobRace($this->showtimeId, [['role' => 'a','job' => $job], ['role' => 'b','job' => $job]]);
        $this->assertSame(1, array_sum(array_column($outcomes,'queryCount')));
        $this->assertSame(1, array_sum(array_column(array_column($outcomes,'run'),'claimed')));
        $this->assertSame(1, array_sum(array_column(array_column($outcomes,'run'),'queried')));
        $this->assertNull($this->paymentByCode($fx['paymentCode'])['reconcile_locked_by']);
    }

    public function testReconcileBudgetBoundsWaitingForShowtimeMutex(): void
    {
        $fx = $this->pendingAttempt(1, false);
        $release = $this->at($this->dbNow()->modify('+9 seconds'));
        $job = ['action' => 'reconcile_once', 'fakeSecret' => self::FAKE_SECRET, 'budget' => 6];
        $outcomes = $this->runJobRace($this->showtimeId, [['role' => 'budget', 'job' => $job]], $release);
        $this->assertLessThan(6500, $outcomes['budget']['elapsedMs'], 'Mutex chậm không được làm run vượt budget.');
        $this->assertSame(0, $outcomes['budget']['queryCount']);
        $this->assertNull($this->paymentByCode($fx['paymentCode'])['reconcile_locked_by']);
    }

    public function testReconcileClaimAndIpnRaceNeverLocksAttemptBeforeShowtime(): void
    {
        $fx = $this->pendingAttempt(1, false);
        $capture = $this->notificationFor($fx['attempt'], 75000,'captured');
        $outcomes = $this->runJobRace($this->showtimeId, [
            ['role' => 'reconcile','job' => ['action' => 'reconcile_once','fakeSecret' => self::FAKE_SECRET]],
            ['role' => 'ipn','job' => $this->applyVerifiedJob($capture,'ipn')],
        ]);
        $this->assertSame('confirmed', $outcomes['ipn']['outcome']);
        $this->assertSame('reconciled', $outcomes['reconcile']['outcome']);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertCount(1, $this->ticketsOf((int) $booking['id']));
        $this->assertCount(1, $this->outboxOf((int) $booking['id']));
        $this->assertSame(75000, $this->paymentByCode($fx['paymentCode'])['captured_amount_vnd']);
    }

    public function testCancelAndQueryCaptureRaceHasOneValidAllocationState(): void
    {
        $fx = $this->pendingAttempt(1, false);
        $job = ['action' => 'reconcile_delayed_query','fakeSecret' => self::FAKE_SECRET,'queryStatus' => 'captured','queryAmount' => 75000];
        $outcomes = $this->runJobRace($this->showtimeId, [['role' => 'query','job' => $job]], duringQuery:function () use ($fx): void {
            $this->bookingService->cancelPending($this->customer['userId'], $this->customer['sessionId'], $fx['bookingCode']);
        });
        $this->assertSame(1, $outcomes['query']['queryCount']);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertSame('cancelled', $booking['status']);
        $this->assertCount(0, $this->ticketsOf((int) $booking['id']));
        $seats = $this->pdo->prepare('SELECT s.status FROM showtime_seats s JOIN booking_items i
            ON i.showtime_id=s.showtime_id AND i.seat_id=s.seat_id WHERE i.booking_id=? ORDER BY i.seat_id');
        $seats->execute([$booking['id']]);
        $this->assertSame(['available'], $seats->fetchAll(PDO::FETCH_COLUMN));
        $closed = $this->paymentByCode($fx['paymentCode']);
        $this->assertNull($closed['captured_amount_vnd'], 'Cancel fence lease cũ; response cũ không được ghi tiền.');
        $this->assertSame('pending', $closed['reconciliation_state']);
        // Claim mới phục hồi cùng ref sau cancel; bằng chứng capture đi pipeline late bình thường.
        $fresh = $job;
        $fresh['action'] = 'reconcile_once';
        $this->runJobRace($this->showtimeId, [['role' => 'fresh','job' => $fresh]]);
        $this->assertSame(75000, $this->paymentByCode($fx['paymentCode'])['captured_amount_vnd']);
        $this->assertOneReviewAndRefund((int) $fx['attempt']['id']);
    }

    public function testPausedQueryAllowsNowaitLocksAndIpnBeforePendingResponse(): void
    {
        $fx = $this->pendingAttempt(1, false);
        $job = ['action' => 'reconcile_delayed_query','fakeSecret' => self::FAKE_SECRET,'queryStatus' => 'pending'];
        $outcomes = $this->runJobRace($this->showtimeId, [['role' => 'query','job' => $job]], duringQuery:function () use ($fx): void {
            $this->pdo->beginTransaction();
            try {
                foreach ([['showtimes', $this->showtimeId], ['bookings', $fx['attempt']['booking_id']], ['payment_transactions', $fx['attempt']['id']]] as [$table, $id]) {
                    $stmt = $this->pdo->prepare("SELECT id FROM {$table} WHERE id=? FOR UPDATE NOWAIT");
                    $stmt->execute([$id]);
                    $this->assertSame((int) $id, (int) $stmt->fetchColumn());
                }
            } finally { $this->pdo->rollBack(); }
            $capture = $this->notificationFor($fx['attempt'], 75000,'captured');
            $this->assertSame('confirmed', $this->service()->applyVerified('fake', $capture,'','ipn')->outcome);
        });
        $this->assertSame(1, $outcomes['query']['queryCount']);
        $row = $this->paymentByCode($fx['paymentCode']);
        $this->assertSame('succeeded', $row['status']);
        $this->assertSame('settled', $row['reconciliation_state']);
        $this->assertCount(1, $this->ticketsOf((int) $fx['attempt']['booking_id']));
    }

    public function testPausedStaleWorkerCannotClearTakenOverWorkersLease(): void
    {
        $fx = $this->pendingAttempt(1, false);
        $job = ['action' => 'reconcile_delayed_query','fakeSecret' => self::FAKE_SECRET,'queryStatus' => 'pending'];
        $this->runJobRace($this->showtimeId, [['role' => 'old','job' => $job]], duringQuery:function ($ids, $oldBarrier, $oldProcs) use ($fx, $job): void {
            $old = $this->paymentByCode($fx['paymentCode']);
            $this->pdo->beginTransaction();
            try {
                $this->pdo->query('SELECT id FROM showtimes WHERE id=' . $this->showtimeId . ' FOR UPDATE');
                $this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
                $this->pdo->query('SELECT id FROM bookings WHERE id=' . $fx['attempt']['booking_id'] . ' FOR UPDATE');
                $this->pdo->query('SELECT id FROM payment_transactions WHERE booking_id=' . $fx['attempt']['booking_id'] . ' ORDER BY id FOR UPDATE');
                $this->pdo->prepare('UPDATE payment_transactions SET reconcile_locked_until=UTC_TIMESTAMP(6) WHERE id=?')->execute([$fx['attempt']['id']]);
                $this->pdo->commit();
            } finally { if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); } }
            $this->runJobRace($this->showtimeId, [['role' => 'new','job' => $job]], duringQuery:function () use ($fx, $old, $oldBarrier, $oldProcs): void {
                $new = $this->paymentByCode($fx['paymentCode']);
                $this->assertNotSame($old['reconcile_locked_by'], $new['reconcile_locked_by']);
                file_put_contents($oldBarrier,'go');
                $oldResult = $this->collect($oldProcs);
                $this->assertSame(1, $oldResult['old']['queryCount']);
                $this->assertSame($new, $this->paymentByCode($fx['paymentCode']), 'Stale response không được ghi/xóa lease đang sống của worker mới.');
            });
        });
        $this->assertSame(1, $this->countNotificationsByAttempt((int) $fx['attempt']['id']));
        $this->assertNull($this->paymentByCode($fx['paymentCode'])['reconcile_locked_by']);
    }

    private function countNotificationsByAttempt(int $id): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM payment_notifications WHERE transaction_id=?');
        $stmt->execute([$id]);
        return (int) $stmt->fetchColumn();
    }

    /** Self-check worker action thật trước khi dùng nó làm bằng chứng race. */
    public function testExpiryWorkerActionUsesRealBookingService(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $this->forceBookingExpired($fx['bookingCode']);
        $outcomes = $this->runJobRace($this->showtimeId, [['role' => 'expiry', 'job' => [
            'action' => 'expire_bookings', 'showtimeId' => $this->showtimeId, 'fakeSecret' => self::FAKE_SECRET,
        ]]]);
        $this->assertSame('expired', $outcomes['expiry']['outcome']);
        $this->assertSame(1, $outcomes['expiry']['expiredBookings']);
        $this->assertSame('expired', $this->bookingByCode($fx['bookingCode'])['status']);
    }

    public function testExpiryAndCapturedIpnRaceReadsClockAfterMutex(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $deadline = $this->at($this->dbNow()->modify('+5 seconds'));
        $this->pdo->prepare('UPDATE bookings SET expires_at = ? WHERE public_code = ?')->execute([$deadline, $fx['bookingCode']]);
        $this->pdo->prepare('UPDATE showtime_seats SET expires_at = ? WHERE booking_id = ?')
            ->execute([$deadline, $fx['attempt']['booking_id']]);
        $capture = $this->notificationFor($fx['attempt'], 75000, VerifiedNotification::CAPTURED);
        $outcomes = $this->runJobRace($this->showtimeId, [
            ['role' => 'expiry', 'job' => ['action' => 'expire_bookings', 'showtimeId' => $this->showtimeId, 'fakeSecret' => self::FAKE_SECRET]],
            ['role' => 'apply', 'job' => $this->applyVerifiedJob($capture, 'ipn')],
        ], $deadline);
        $this->assertSame('late_capture', $outcomes['apply']['outcome']);
        $this->assertSame('expired', $outcomes['expiry']['outcome']);
        $this->assertContains($outcomes['expiry']['expiredBookings'], [0, 1]);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertSame('expired', $booking['status']);
        $this->assertNull($booking['confirmed_payment_id']);
        $this->assertSame([], $this->seatStatusesOf((int) $booking['id']));
        $this->assertCount(0, $this->ticketsOf((int) $booking['id']));
        $this->assertFinancialRows(
            new ApplyOutcome($outcomes['apply']['outcome'], $fx['bookingCode'], $outcomes['apply']['paymentTransactionId'],
                $outcomes['apply']['reviewId'], $outcomes['apply']['refundId']),
            $fx['attempt'], 75000, 'late_capture'
        );
    }

    /**
     * SỬA sau review độc lập (F4): worker "start" và "apply" PHẢI nhằm vào CÙNG một booking/attempt
     * — bản gốc dùng 2 booking khác nhau, nên worker "start" không bao giờ chạm khóa attempt của
     * worker "apply"; cả hai chỉ cùng chờ khóa `showtimes` (đúng là mutex chung, nhưng không có
     * cách nào tạo ra deadlock thật kể cả với thứ tự khóa SAI — test không chứng minh được gì về
     * D7). Bản sửa: cả hai cùng nhằm vào booking B — "apply" khóa showtime→booking→attempt rồi mới
     * ghi payment_notifications (nếu code SAI thứ tự, "apply" sẽ khóa attempt TRƯỚC showtime, còn
     * "start" luôn khóa showtime→booking→(scan attempt qua lockActiveByBookingId) — hai thứ tự khóa
     * NGƯỢC nhau trên đúng 2 tài nguyên là điều kiện cần của một deadlock thật). Kết quả mong đợi
     * dưới code ĐÚNG: không bao giờ deadlock (1213/1205); "apply" luôn confirmed; "start" nhận
     * ATTEMPT_IN_PROGRESS (nếu tới trước lúc apply commit) hoặc BOOKING_NOT_PENDING (nếu tới sau).
     */
    public function testApplyVerifiedConcurrentWithStartAttemptNoDeadlock(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);

        $outcomes = $this->runJobRace($this->showtimeId, [
            ['role' => 'start', 'job' => [
                'action' => 'start_attempt', 'provider' => 'fake', 'fakeSecret' => self::FAKE_SECRET,
                'sessionId' => $this->customer['sessionId'], 'userId' => $this->customer['userId'],
                'bookingCode' => $fx['bookingCode'],
            ]],
            ['role' => 'apply', 'job' => $this->applyVerifiedJob($notification, 'ipn')],
        ]);

        $this->assertSame(ApplyOutcome::CONFIRMED, $outcomes['apply']['outcome'], json_encode($outcomes));
        $this->assertSame('exception', $outcomes['start']['outcome'], json_encode($outcomes));
        $this->assertContains(
            $outcomes['start']['reason'],
            [PaymentException::ATTEMPT_IN_PROGRESS, PaymentException::BOOKING_NOT_PENDING],
            json_encode($outcomes)
        );
    }

    public function testConcurrentReprocessingOfSameDeferredReviewRowDoesNotDuplicate(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $capture = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'] + 1, VerifiedNotification::CAPTURED);
        $id = $this->seedDeferred($fx['attempt'], $capture);
        $job = $this->applyVerifiedJob($capture, 'ipn');
        $job['action'] = 'reprocess_deferred';
        $outcomes = $this->runJobRace($this->showtimeId, [['role' => 'w1', 'job' => $job], ['role' => 'w2', 'job' => $job]]);
        $actual = array_column($outcomes, 'outcome');
        sort($actual);
        $this->assertSame(['amount_mismatch', 'replayed'], $actual);
        $this->assertSame($id, (int) $this->notificationByEventKey($capture->eventKey)['id']);
        $this->assertSame(1, $this->countNotificationsByEventKey($capture->eventKey));
        $this->assertOneReviewAndRefund((int) $fx['attempt']['id']);
    }

    public function testConcurrentNotificationsSameCaptureReuseSingleReviewAndRefund(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $amount = (int) $fx['attempt']['amount_vnd'] + 1;
        $first = $this->notificationFor($fx['attempt'], $amount, VerifiedNotification::CAPTURED, salt: 'a');
        $second = $this->notificationFor($fx['attempt'], $amount, VerifiedNotification::CAPTURED, salt: 'b');
        $outcomes = $this->runJobRace($this->showtimeId, [
            ['role' => 'w1', 'job' => $this->applyVerifiedJob($first, 'ipn')],
            ['role' => 'w2', 'job' => $this->applyVerifiedJob($second, 'ipn')],
        ]);
        $actual = array_column($outcomes, 'outcome');
        sort($actual);
        $this->assertSame(['amount_mismatch', 'replayed'], $actual);
        $this->assertSame(1, $this->countNotificationsByEventKey($first->eventKey));
        $this->assertSame(1, $this->countNotificationsByEventKey($second->eventKey));
        $this->assertOneReviewAndRefund((int) $fx['attempt']['id']);
    }

    /** B04: cancel thắng thì capture bù trừ; capture thắng thì cancel bị từ chối. */
    public function testBookingCancelRaceWithLateCaptureResolvesExactlyOnce(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $capture = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $outcomes = $this->runJobRace($this->showtimeId, [
            ['role' => 'cancel', 'job' => [
                'action' => 'cancel_pending', 'provider' => 'fake', 'fakeSecret' => self::FAKE_SECRET,
                'userId' => $this->customer['userId'], 'sessionId' => $this->customer['sessionId'], 'bookingCode' => $fx['bookingCode'],
            ]],
            ['role' => 'apply', 'job' => $this->applyVerifiedJob($capture, 'ipn')],
        ]);
        $booking = $this->bookingByCode($fx['bookingCode']);
        if ($outcomes['apply']['outcome'] === 'late_capture') {
            $this->assertSame('cancelled', $outcomes['cancel']['outcome']);
            $this->assertSame('cancelled', $booking['status']);
            $this->assertCount(0, $this->ticketsOf((int) $booking['id']));
            $this->assertOneReviewAndRefund((int) $fx['attempt']['id']);
        } else {
            $this->assertSame('confirmed', $outcomes['apply']['outcome']);
            $this->assertSame('exception', $outcomes['cancel']['outcome']);
            $this->assertSame(\App\Services\BookingException::BOOKING_NOT_CANCELLABLE, $outcomes['cancel']['reason']);
            $this->assertSame('confirmed', $booking['status']);
            $this->assertCount(1, $this->ticketsOf((int) $booking['id']));
        }
        $this->assertSame('succeeded', $this->paymentByCode($fx['paymentCode'])['status']);
    }

    public function testAmountMismatchClosesOtherActiveAttemptAndSchedulesReconciliation(): void
    {
        $fx = $this->competingAttemptFixture();
        $capture = $this->notificationFor($fx['attempt'], 75001, VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $capture, $this->rawBodyFor($capture), 'ipn');
        $this->assertSame('amount_mismatch', $outcome->outcome);
        $this->assertLocallyClosed($this->paymentByCode($fx['competing']['public_code']));
        $this->assertSame(75001, $this->paymentByCode($fx['paymentCode'])['captured_amount_vnd']);
        $this->assertFinancialRows($outcome, $fx['attempt'], 75001, 'amount_mismatch');
    }

    public function testTerminalWinnerClosesCompetingAttemptWithoutBlockingConfirmation(): void
    {
        $fx = $this->competingAttemptFixture();
        $capture = $this->notificationFor($fx['attempt'], 75000, VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $capture, $this->rawBodyFor($capture), 'ipn');
        $this->assertSame('confirmed', $outcome->outcome);
        $this->assertLocallyClosed($this->paymentByCode($fx['competing']['public_code']));
        $this->assertSame((int) $fx['attempt']['id'], (int) $this->bookingByCode($fx['bookingCode'])['confirmed_payment_id']);
    }

    public function testClosedLoserCaptureStillCreatesOneCompensation(): void
    {
        $fx = $this->competingAttemptFixture();
        $first = $this->notificationFor($fx['attempt'], 75000, VerifiedNotification::CAPTURED);
        $this->service()->applyVerified('fake', $first, $this->rawBodyFor($first), 'ipn');
        $this->assertLocallyClosed($this->paymentByCode($fx['competing']['public_code']));
        $booking = $this->bookingByCode($fx['bookingCode']);
        $tickets = $this->ticketsOf((int) $booking['id']);
        $second = $this->notificationFor($fx['competing'], 75000, VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $second, $this->rawBodyFor($second), 'ipn');
        $this->assertSame('duplicate_capture', $outcome->outcome);
        $this->assertFinancialRows($outcome, $fx['competing'], 75000, 'duplicate_capture');
        $this->assertSame($booking, $this->bookingByCode($fx['bookingCode']));
        $this->assertSame($tickets, $this->ticketsOf((int) $booking['id']));
        $this->service()->applyVerified('fake', $second, $this->rawBodyFor($second), 'ipn');
        $this->assertOneReviewAndRefund((int) $fx['competing']['id']);
    }

    public function testIntegrityMismatchClosesCompetingActiveAttempt(): void
    {
        $fx = $this->competingAttemptFixture();
        $this->pdo->prepare("UPDATE showtime_seats SET status = 'available', booking_id = NULL, hold_id = NULL, expires_at = NULL WHERE booking_id = ?")
            ->execute([$fx['attempt']['booking_id']]);
        $capture = $this->notificationFor($fx['attempt'], 75000, VerifiedNotification::CAPTURED);
        $outcome = $this->service()->applyVerified('fake', $capture, $this->rawBodyFor($capture), 'ipn');
        $this->assertSame('unknown_outcome', $outcome->outcome);
        $this->assertLocallyClosed($this->paymentByCode($fx['competing']['public_code']));
        $this->assertNull($outcome->refundId);
    }

    public function testCancelClosesAttemptsBeforeReleasingSeats(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $this->bookingService->cancelPending($this->customer['userId'], $this->customer['sessionId'], $fx['bookingCode']);
        $this->assertLocallyClosed($this->paymentByCode($fx['paymentCode']));
        $this->assertSame([], $this->seatStatusesOf((int) $fx['attempt']['booking_id']));
    }

    /** @dataProvider expiryAttemptStates */
    public function testExpirySchedulesCreatingPendingUnknownButKeepsSucceeded(string $status): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        if ($status === 'succeeded') {
            $capture = $this->notificationFor($fx['attempt'], 75000, VerifiedNotification::CAPTURED);
            $this->service()->applyVerified('fake', $capture, $this->rawBodyFor($capture), 'ipn');
        } else {
            $this->pdo->prepare('UPDATE payment_transactions SET status = ? WHERE id = ?')->execute([$status, $fx['attempt']['id']]);
        }
        $before = $this->paymentByCode($fx['paymentCode']);
        $this->forceBookingExpired($fx['bookingCode']);
        $expired = $this->bookingService->expireDueBookings($this->showtimeId);
        if ($status === 'succeeded') {
            $this->assertSame(0, $expired);
            $this->assertSame($before, $this->paymentByCode($fx['paymentCode']));
        } else {
            $this->assertSame(1, $expired);
            $this->assertLocallyClosed($this->paymentByCode($fx['paymentCode']));
            $this->assertSame([], $this->seatStatusesOf((int) $fx['attempt']['booking_id']));
        }
    }

    public static function expiryAttemptStates(): array
    {
        return ['creating' => ['creating'], 'pending' => ['pending'], 'unknown' => ['unknown'], 'succeeded' => ['succeeded']];
    }

    public function testStaleExpiryDoesNotCloseFutureBookingAttempt(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $before = $this->paymentByCode($fx['paymentCode']);
        $this->assertSame(0, $this->bookingService->expireDueBookings($this->showtimeId));
        $this->assertSame($before, $this->paymentByCode($fx['paymentCode']));
    }

    /** Attempt đầu terminal để UQ cho phép tạo attempt cạnh tranh đúng nghiệp vụ. */
    private function competingAttemptFixture(): array
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $failed = $this->notificationFor($fx['attempt'], 75000, VerifiedNotification::FAILED);
        $this->service()->applyVerified('fake', $failed, $this->rawBodyFor($failed), 'ipn');
        $view = $this->service()->startAttempt($fx['bookingCode'], 'fake', $this->customer['userId'], $this->customer['sessionId']);
        return $fx + ['competing' => $this->paymentByCode($view['paymentCode'])];
    }

    private function assertLocallyClosed(array $payment): void
    {
        $this->assertSame('expired', $payment['status']);
        $this->assertNull($payment['captured_amount_vnd']);
        $this->assertNotNull($payment['local_closed_at']);
        $this->assertSame($payment['local_closed_at'], $payment['next_reconcile_at']);
        $this->assertSame('pending', $payment['reconciliation_state']);
        $this->assertNull($payment['active_booking_id']);
    }

    private function assertOneReviewAndRefund(int $attemptId): void
    {
        foreach (['payment_reviews', 'refunds'] as $table) {
            $statement = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE transaction_id = ?");
            $statement->execute([$attemptId]);
            $this->assertSame(1, (int) $statement->fetchColumn());
        }
    }

    // ==============================================================
    // Helper — fixture
    // ==============================================================

    /** Query sử dụng cùng pipeline confirm với IPN, không tạo pipeline cấp vé riêng. */
    public function testQueryCapturedUnknownConfirmsBeforeDeadline(): void
    {
        $fx = $this->pendingAttempt(1, false);
        $id = (int) $fx['attempt']['id'];
        $owner = bin2hex(random_bytes(16));
        $this->pdo->prepare("UPDATE payment_transactions SET status='unknown', reconcile_locked_by=?,
            reconcile_locked_until=DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 60 SECOND) WHERE id=?")->execute([$owner, $id]);
        $outcome = $this->service()->applyVerified('fake', new \App\Contracts\Payment\QueryResult('captured', 75000, []), '', 'query', $id, $owner);
        $this->assertSame('confirmed', $outcome->outcome);
        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertSame('confirmed', $booking['status']);
        $this->assertCount(1, $this->ticketsOf((int) $booking['id']));
        $this->assertCount(1, $this->outboxOf((int) $booking['id']));
        $row = $this->paymentByCode($fx['paymentCode']);
        $this->assertSame(75000, $row['captured_amount_vnd']);
        $this->assertSame('settled', $row['reconciliation_state']);
        $this->assertNull($row['reconcile_locked_by']);
        $this->assertNotNull($row['last_queried_at']);
    }

    /** @dataProvider queryRetryCases */
    public function testQueryApplyRetriesOnlySafeTransactionFailures(int $code, int $times): void
    {
        $fx = $this->pendingAttempt(1, false);
        $id = (int) $fx['attempt']['id'];
        $owner = bin2hex(random_bytes(16));
        $this->pdo->prepare('UPDATE payment_transactions SET reconcile_locked_by=?,reconcile_locked_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 60 SECOND) WHERE id=?')->execute([$owner, $id]);
        $fault = $this->faultPdo();
        $fault->failExecute('/INSERT INTO payment_notifications/', $times, $code, $code === 1213);
        $service = new PaymentService(new Database(null, $fault), PaymentGatewayRegistry::fromConfig(
            ['enabled_providers' => ['fake'],'fake' => ['secret' => self::FAKE_SECRET]],'test'), $this->tokenVault);
        $caught = null;
        try { $service->applyVerified('fake', new \App\Contracts\Payment\QueryResult('captured', 75000, []),'','query', $id, $owner); }
        catch (\PDOException $e) { $caught = $e; }
        $this->assertSame(2, $fault->executeCount('/INSERT INTO payment_notifications/'));
        $this->assertSame($times === 2, $caught !== null);
        $this->assertFalse($fault->inTransaction());
        $this->assertSame($times === 1 ? 75000 : null, $this->paymentByCode($fx['paymentCode'])['captured_amount_vnd']);
        $this->assertCount($times === 1 ? 1 : 0, $this->ticketsOf((int) $fx['attempt']['booking_id']));
        $this->assertSame($times === 1 ? 1 : 0, $this->countNotificationsByAttempt($id));
    }

    public static function queryRetryCases(): array
    {
        return [[1213, 1], [1205, 1], [1213, 2], [1205, 2]];
    }

    /** @return array{bookingCode:string,showtimeId:int} */
    private function bookingWithSeats(int $seatCount, bool $guest): array
    {
        $fx = $this->makeFixture();
        $this->showtimeId = $fx['showtimeId'];
        $contact = [];
        if ($guest) {
            $sessionId = $this->makeSession();
            $this->customer = ['userId' => null, 'sessionId' => $sessionId];
            $contact = ['name' => 'Khách vãng lai', 'email' => 'guest-' . bin2hex(random_bytes(6)) . '@example.com'];
        } else {
            $this->customer = $this->makeCustomer();
        }
        $seatIds = array_slice($fx['seats'], 0, $seatCount);
        $holdCode = $this->holdFor($this->customer['sessionId'], $fx['showtimeId'], $seatIds);
        $view = $this->bookingService->createFromHold($this->customer['sessionId'], $this->customer['userId'], $holdCode, $contact);
        return ['bookingCode' => $view['code'], 'showtimeId' => $fx['showtimeId']];
    }

    /** @return array{bookingCode:string,paymentCode:string,attempt:array<string,mixed>} */
    private function pendingAttempt(int $seatCount, bool $guest): array
    {
        ['bookingCode' => $bookingCode] = $this->bookingWithSeats($seatCount, $guest);
        $view = $this->service()->startAttempt($bookingCode, 'fake', $this->customer['userId'], $this->customer['sessionId']);
        $attempt = $this->paymentByCode($view['paymentCode']);
        return ['bookingCode' => $bookingCode, 'paymentCode' => $view['paymentCode'], 'attempt' => $attempt];
    }

    /** @param array<string,mixed> $attempt */
    private function notificationFor(array $attempt, int $amountVnd, string $outcome, ?string $gatewayTransactionId = null, string $salt = ''): VerifiedNotification
    {
        $eventKey = hash('sha256', "{$attempt['merchant_ref']}|{$outcome}|{$amountVnd}|{$salt}", true);
        return new VerifiedNotification(
            (string) $attempt['merchant_ref'],
            $gatewayTransactionId,
            $amountVnd,
            $outcome,
            $eventKey,
            null,
            ['merchant_ref' => $attempt['merchant_ref'], 'amount_vnd' => $amountVnd, 'outcome' => $outcome]
        );
    }

    private function rawBodyFor(VerifiedNotification $notification): string
    {
        return json_encode($notification->rawSafe) . '|' . bin2hex($notification->eventKey);
    }

    private function service(): PaymentService
    {
        return new PaymentService(
            new Database(null, $this->pdo),
            PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['fake'], 'fake' => ['secret' => self::FAKE_SECRET]], 'test'),
            $this->tokenVault
        );
    }

    /** @return array<string,mixed> */
    private function paymentByCode(string $code): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code = ?');
        $statement->execute([$code]);
        $row = $statement->fetch();
        $this->assertIsArray($row, 'Không thấy payment_transactions của test.');
        return $row;
    }

    /** @return list<string> */
    private function seatStatusesOf(int $bookingId): array
    {
        $statement = $this->pdo->prepare('SELECT status FROM showtime_seats WHERE booking_id = ? ORDER BY seat_id');
        $statement->execute([$bookingId]);
        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array<string,mixed>> */
    private function ticketsOf(int $bookingId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM tickets WHERE booking_id = ? ORDER BY seat_id');
        $statement->execute([$bookingId]);
        return $statement->fetchAll();
    }

    /** @param list<array{ticketId:int,rawToken:string}> $issued */
    private function rawTokenForTicketId(array $issued, int $ticketId): string
    {
        foreach ($issued as $item) {
            if ($item['ticketId'] === $ticketId) {
                return $item['rawToken'];
            }
        }
        $this->fail("Không tìm thấy rawToken cho ticketId {$ticketId}.");
    }

    private function countAccessTokens(int $bookingId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM booking_access_tokens WHERE booking_id = ?');
        $statement->execute([$bookingId]);
        return (int) $statement->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    private function accessTokensOf(int $bookingId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM booking_access_tokens WHERE booking_id = ? ORDER BY id');
        $statement->execute([$bookingId]);
        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|null */
    private function outboxByDedupeKey(string $dedupeKey): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM outbox_messages WHERE dedupe_key = ?');
        $statement->execute([$dedupeKey]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    private function outboxOf(int $bookingId): array
    {
        $statement = $this->pdo->prepare("SELECT * FROM outbox_messages WHERE aggregate_type = 'booking' AND aggregate_id = ? ORDER BY id");
        $statement->execute([$bookingId]);
        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|null */
    private function notificationByEventKey(string $eventKeyBinary): ?array
    {
        $statement = $this->pdo->prepare("SELECT * FROM payment_notifications WHERE provider = 'fake' AND event_key = ?");
        $statement->execute([$eventKeyBinary]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    private function countNotificationsByEventKey(string $eventKeyBinary): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM payment_notifications WHERE provider = 'fake' AND event_key = ?");
        $statement->execute([$eventKeyBinary]);
        return (int) $statement->fetchColumn();
    }

    /** @param list<string> $rawTokens */
    private function assertLogsDoNotContain(array $rawTokens): void
    {
        foreach (['/var/log/apache2/cinema-capture-access.log', '/var/log/apache2/cinema-capture-error.log'] as $file) {
            if (!is_file($file)) {
                // Stack hiện tại không bật log capture — không có gì để kiểm thêm (D3/plan, ghi rủi ro).
                continue;
            }
            $bytes = (string) file_get_contents($file);
            foreach ($rawTokens as $raw) {
                $this->assertStringNotContainsString((string) $raw, $bytes, "raw token lộ trong {$file}");
            }
        }
    }

    /** @param callable():mixed $work */
    private function assertThrowsReason(callable $work, string $reason): void
    {
        try {
            $work();
        } catch (PaymentException $e) {
            $this->assertSame($reason, $e->reason());
            return;
        }
        $this->fail("Phải ném PaymentException reason={$reason}.");
    }

    /** Connection riêng tới cinema_booking_test có tiêm lỗi; cùng credential với connection fixture. */
    private function faultPdo(): FaultInjectingPdo
    {
        $pdo = new FaultInjectingPdo(
            sprintf(
                'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
                getenv('CINEMA_DB_HOST') ?: 'db',
                getenv('CINEMA_DB_PORT') ?: '3306'
            ),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        return $pdo;
    }

    // ==============================================================
    // Điều phối worker 2 connection — khuôn PaymentServiceStartAttemptTest::runRace (M2a),
    // COPY riêng + tổng quát hóa thành job JSON (KHÔNG sửa payment_worker.php/
    // PaymentServiceStartAttemptTest.php của M2a — D7 bổ sung, plan M2b).
    // ==============================================================

    /** @param array<string,mixed> $job @return array<string,mixed> */
    private function applyVerifiedJob(VerifiedNotification $notification, string $source): array
    {
        return [
            'action' => 'apply_verified',
            'provider' => 'fake',
            'fakeSecret' => self::FAKE_SECRET,
            'merchantRef' => $notification->merchantRef,
            'amountVnd' => $notification->amountVnd,
            'outcome' => $notification->outcome,
            'eventKeyHex' => bin2hex($notification->eventKey),
            'gatewayTransactionId' => $notification->gatewayTransactionId,
            'providerPaidAt' => $notification->providerPaidAt,
            'rawSafe' => $notification->rawSafe,
            'rawBody' => $this->rawBodyFor($notification),
            'source' => $source,
        ];
    }

    /**
     * @param list<array{role:string,job:array<string,mixed>}> $specs
     * @return array<string,array<string,mixed>> kết quả theo role
     */
    private function runJobRace(
        int $showtimeId,
        array $specs,
        ?string $releaseNotBefore = null,
        bool $createResultPhase = false,
        ?\Closure $duringQuery = null
    ): array {
        if (array_filter($specs, static fn (array $spec): bool => str_starts_with($spec['job']['action'], 'reconcile_')) !== []) {
            $owned = array_values($this->ids['showtimes'] ?? []);
            $this->assertNotEmpty($owned);
            $check = $this->pdo->prepare('SELECT COUNT(*) FROM payment_transactions p JOIN bookings b ON b.id=p.booking_id
                WHERE b.showtime_id NOT IN (' . implode(',', array_fill(0, count($owned), '?')) . ')');
            $check->execute($owned);
            $this->assertSame(0, (int) $check->fetchColumn(), 'Fail-closed: worker reconcile không được chọn attempt ngoài fixture.');
        }
        $script = dirname(__DIR__, 2) . '/Support/payment_apply_worker.php';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT'));
        $tmpDir = sys_get_temp_dir() . '/paymentapplyrace-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $barrier = $tmpDir . '/barrier';
        $procs = [];
        $primary = null;
        $outcomes = [];
        $connectionIds = [];

        try {
            if (!$createResultPhase && $duringQuery === null) {
                $this->pdo->beginTransaction();
                $this->pdo->prepare('SELECT id FROM showtimes WHERE id = ? FOR UPDATE')->execute([$showtimeId]);
            }
            $coordinator = (int) $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

            foreach ($specs as $spec) {
                $jobFile = "{$tmpDir}/job_{$spec['role']}.json";
                file_put_contents($jobFile, json_encode($spec['job'], JSON_THROW_ON_ERROR));
                $ready = "{$tmpDir}/ready_{$spec['role']}.json";
                $result = "{$tmpDir}/result_{$spec['role']}.json";
                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, $script, $dsn, (string) getenv('CINEMA_DB_USER'), $spec['role'], $jobFile, $barrier, $ready, $result],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    null,
                    [
                        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                        'HOME' => getenv('HOME') ?: '/tmp',
                        'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
                    ]
                );
                $this->assertIsResource($proc, "Không fork được worker {$spec['role']}.");
                $procs[] = ['proc' => $proc, 'pipes' => $pipes, 'ready' => $ready, 'result' => $result, 'role' => $spec['role']];
            }

            $connectionIds = $this->waitForReady($procs);
            if ($duringQuery !== null) {
                $duringQuery($connectionIds, $barrier, $procs);
                file_put_contents($barrier, 'go');
                $outcomes = $this->collect($procs);
            } else {
                if ($createResultPhase) {
                    $this->pdo->beginTransaction();
                    $this->pdo->prepare('SELECT id FROM showtimes WHERE id = ? FOR UPDATE')->execute([$showtimeId]);
                    $check = $this->pdo->prepare("SELECT COUNT(*) FROM payment_transactions p JOIN bookings b ON b.id = p.booking_id
                        WHERE b.showtime_id = ? AND p.status = 'creating' AND p.payment_url_ciphertext IS NULL");
                    $check->execute([$showtimeId]);
                    $this->assertSame(1, (int) $check->fetchColumn(), 'Self-check: worker đã commit creating và đang chờ response gateway.');
                }
                file_put_contents($barrier, 'go');
                $this->assertTrue(
                    $this->waitForShowtimeWaits($connectionIds, $coordinator, $showtimeId),
                    'Chưa thấy đủ ' . count($connectionIds) . ' worker chờ khóa hàng showtimes.'
                );
                // F2: worker bị chặn ở mutex đầu tiên chưa được lấy khóa FK/attempt/notification.
                $in = implode(', ', array_fill(0, count($connectionIds), '?'));
                $locks = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM performance_schema.data_locks l
                     JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID
                     WHERE l.OBJECT_SCHEMA = DATABASE()
                       AND l.OBJECT_NAME IN ('payment_transactions', 'payment_notifications', 'payment_reviews', 'refunds')
                       AND l.LOCK_STATUS = 'GRANTED' AND t.PROCESSLIST_ID IN ({$in})"
                );
                $locks->execute($connectionIds);
                $this->assertSame(0, (int) $locks->fetchColumn(), 'F2: worker giữ khóa payment trước mutex showtime.');
                if ($releaseNotBefore !== null) {
                    $this->assertLessThan($releaseNotBefore, $this->at($this->dbNow()), 'Cả hai worker phải thực sự chờ trước deadline.');
                    while ($this->at($this->dbNow()) < $releaseNotBefore) {
                        usleep(10000);
                    }
                }
                if ($this->pdo->commit() !== true) {
                    throw new RuntimeException('Coordinator commit() trả về false.');
                }

                $outcomes = $this->collect($procs);
            }
        } catch (Throwable $e) {
            $primary = $e;
        }

        $exited = $this->stopWorkers($procs);
        // Process đã thoát: nhả mutex trước khi chờ server nhận disconnect của query bị chặn.
        // Chưa DELETE fixture ở đây; chỉ rollback transaction coordinator do harness sở hữu.
        if ($exited && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if ($exited && $connectionIds !== []) {
            $check = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID IN ('
                . implode(', ', array_fill(0, count($connectionIds), '?')) . ')');
            $until = microtime(true) + 5.0;
            do {
                $check->execute($connectionIds);
                if ((int) $check->fetchColumn() === 0) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $until);
            $check->execute($connectionIds);
            if ((int) $check->fetchColumn() !== 0) {
                $exited = false;
            }
        }
        if (!$exited) {
            $this->cleanupBlocked = "worker chưa xác nhận thoát; giữ thư mục {$tmpDir}";
        } else {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach (glob($tmpDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($tmpDir);
        }

        if ($primary !== null) {
            throw $primary;
        }
        if ($this->cleanupBlocked !== null) {
            throw new RuntimeException($this->cleanupBlocked);
        }
        return $outcomes;
    }

    /** @param list<array<string,mixed>> $procs @return list<int> */
    private function waitForReady(array $procs): array
    {
        $deadline = microtime(true) + 60.0;
        while (true) {
            $ids = [];
            foreach ($procs as $entry) {
                $decoded = is_file($entry['ready']) ? json_decode((string) file_get_contents($entry['ready']), true) : null;
                if (!is_array($decoded)) {
                    break;
                }
                $ids[] = (int) $decoded['connection_id'];
            }
            if (count($ids) === count($procs)) {
                return $ids;
            }
            if (microtime(true) > $deadline) {
                $this->fail('Barrier timeout: không đủ worker báo connection id.');
            }
            usleep(2000);
        }
    }

    /** @param list<int> $workerIds */
    private function waitForShowtimeWaits(array $workerIds, int $coordinator, int $showtimeId): bool
    {
        $in = implode(', ', array_fill(0, count($workerIds), '?'));
        $statement = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT requester_thread.PROCESSLIST_ID)
             FROM performance_schema.data_lock_waits waits
             JOIN performance_schema.data_locks requested ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
             JOIN performance_schema.threads requester_thread ON requester_thread.THREAD_ID = requested.THREAD_ID
             JOIN performance_schema.data_locks blocking ON blocking.ENGINE_LOCK_ID = waits.BLOCKING_ENGINE_LOCK_ID
             JOIN performance_schema.threads blocker_thread ON blocker_thread.THREAD_ID = blocking.THREAD_ID
             WHERE requested.OBJECT_SCHEMA = DATABASE()
               AND requested.OBJECT_NAME = 'showtimes'
               AND requested.INDEX_NAME = 'PRIMARY'
               AND requested.LOCK_TYPE = 'RECORD'
               AND requested.LOCK_DATA = ?
               AND requester_thread.PROCESSLIST_ID IN ({$in})
               AND blocker_thread.PROCESSLIST_ID = ?"
        );
        $deadline = microtime(true) + 30.0;
        while (true) {
            $statement->execute([(string) $showtimeId, ...$workerIds, $coordinator]);
            if ((int) $statement->fetchColumn() === count($workerIds)) {
                return true;
            }
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(5000);
        }
    }

    /** @param list<array<string,mixed>> $procs @return array<string,array<string,mixed>> */
    private function collect(array $procs): array
    {
        $deadline = microtime(true) + 90.0;
        foreach ($procs as $entry) {
            while (proc_get_status($entry['proc'])['running']) {
                if (microtime(true) > $deadline) {
                    $this->fail('Worker timeout.');
                }
                usleep(2000);
            }
        }

        $outcomes = [];
        foreach ($procs as $entry) {
            $decoded = json_decode((string) @file_get_contents($entry['result']), true);
            $this->assertIsArray($decoded, "Worker {$entry['role']} phải ghi JSON hợp lệ.");
            $this->assertNotSame('worker_error', $decoded['outcome'], json_encode($decoded));
            $outcomes[$entry['role']] = $decoded;
        }
        return $outcomes;
    }

    /** Dừng mọi worker còn chạy (TERM rồi KILL), đóng pipe; true khi mọi process đã thoát. */
    private function stopWorkers(array $procs): bool
    {
        foreach ([15, 9] as $signal) {
            foreach ($procs as $entry) {
                if (proc_get_status($entry['proc'])['running']) {
                    proc_terminate($entry['proc'], $signal);
                }
            }
            $deadline = microtime(true) + 5.0;
            do {
                $running = array_filter($procs, static fn (array $e): bool => proc_get_status($e['proc'])['running']);
                if ($running === []) {
                    break 2;
                }
                usleep(5000);
            } while (microtime(true) < $deadline);
        }

        $allExited = true;
        foreach ($procs as $entry) {
            foreach ($entry['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (proc_get_status($entry['proc'])['running']) {
                $allExited = false;
            } else {
                proc_close($entry['proc']);
            }
        }
        return $allExited;
    }
}
