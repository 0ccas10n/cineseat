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
        $this->bookingService = new BookingService(new Database(null, $this->pdo));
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

    public function testReplayedDeferredReviewNotificationStillThrows(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $mismatched = (int) $fx['attempt']['amount_vnd'] + 1;
        $notification = $this->notificationFor($fx['attempt'], $mismatched, VerifiedNotification::CAPTURED);
        $service = $this->service();

        $this->assertThrowsReason(
            fn () => $service->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn'),
            PaymentException::OUTCOME_REQUIRES_REVIEW
        );
        $this->assertThrowsReason(
            fn () => $service->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn'),
            PaymentException::OUTCOME_REQUIRES_REVIEW
        );
        $this->assertSame(1, $this->countNotificationsByEventKey($notification->eventKey), 'Replay của deferred_review KHÔNG được insert dòng mới.');
    }

    // ==============================================================
    // Review Focus 3 — nhánh ngoài phạm vi không âm thầm mutate
    // ==============================================================

    public function testAmountMismatchDefersToReviewWithoutMutating(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $mismatched = (int) $fx['attempt']['amount_vnd'] + 1;
        $notification = $this->notificationFor($fx['attempt'], $mismatched, VerifiedNotification::CAPTURED);
        $bookingBefore = $this->bookingByCode($fx['bookingCode']);
        $attemptBefore = $this->paymentByCode($fx['paymentCode']);

        $this->assertThrowsReason(
            fn () => $this->service()->applyVerified('fake', $notification, $this->rawBodyFor($notification), 'ipn'),
            PaymentException::OUTCOME_REQUIRES_REVIEW
        );

        // Review độc lập (F5): so TOÀN BỘ dòng booking/attempt, không chỉ cột status.
        $this->assertSame($bookingBefore, $this->bookingByCode($fx['bookingCode']));
        $this->assertSame($attemptBefore, $this->paymentByCode($fx['paymentCode']));
        $this->assertSame(['pending_payment'], $this->seatStatusesOf((int) $bookingBefore['id']));
        $this->assertCount(0, $this->ticketsOf((int) $bookingBefore['id']));
        $this->assertSame(0, $this->countAccessTokens((int) $bookingBefore['id']));
        $this->assertCount(0, $this->outboxOf((int) $bookingBefore['id']));
        $this->assertSame('deferred_review', $this->notificationByEventKey($notification->eventKey)['result_code']);
    }

    public function testNotificationForAlreadyConfirmedBookingDefersToReview(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $first = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $this->service()->applyVerified('fake', $first, $this->rawBodyFor($first), 'ipn');

        // Notification THỨ HAI, khác event_key (provider gọi lại cho đúng merchant_ref nhưng là
        // một callback khác — duplicate-capture, E6, M2c) — attempt đã succeeded ⇒ attemptOpen=false.
        $second = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED, salt: 'dup');

        $bookingBefore = $this->bookingByCode($fx['bookingCode']);
        $attemptBefore = $this->paymentByCode($fx['paymentCode']);
        $ticketsBefore = $this->ticketsOf((int) $bookingBefore['id']);
        $outboxBefore = $this->outboxOf((int) $bookingBefore['id']);
        $accessTokensBefore = $this->countAccessTokens((int) $bookingBefore['id']);

        $this->assertThrowsReason(
            fn () => $this->service()->applyVerified('fake', $second, $this->rawBodyFor($second), 'ipn'),
            PaymentException::OUTCOME_REQUIRES_REVIEW
        );

        $this->assertSame($bookingBefore, $this->bookingByCode($fx['bookingCode']), 'Booking đã confirmed không được đổi bởi notification thứ hai.');
        $this->assertSame($attemptBefore, $this->paymentByCode($fx['paymentCode']), 'Attempt đã succeeded không được đổi bởi notification thứ hai.');
        $this->assertSame($ticketsBefore, $this->ticketsOf((int) $bookingBefore['id']), 'Không được phát vé thêm.');
        $this->assertSame($outboxBefore, $this->outboxOf((int) $bookingBefore['id']), 'Không được ghi outbox thêm.');
        $this->assertSame($accessTokensBefore, $this->countAccessTokens((int) $bookingBefore['id']), 'Không được phát access token thêm.');
        $this->assertSame('deferred_review', $this->notificationByEventKey($second->eventKey)['result_code']);
    }

    public function testNotificationForTerminalAttemptDefersToReview(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: false);
        $failedNotification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::FAILED);
        $this->service()->applyVerified('fake', $failedNotification, $this->rawBodyFor($failedNotification), 'ipn');

        $lateCaptured = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED, salt: 'late');

        $bookingBefore = $this->bookingByCode($fx['bookingCode']);
        $attemptBefore = $this->paymentByCode($fx['paymentCode']);
        $seatsBefore = $this->seatStatusesOf((int) $bookingBefore['id']);

        $this->assertThrowsReason(
            fn () => $this->service()->applyVerified('fake', $lateCaptured, $this->rawBodyFor($lateCaptured), 'ipn'),
            PaymentException::OUTCOME_REQUIRES_REVIEW
        );

        $this->assertSame($bookingBefore, $this->bookingByCode($fx['bookingCode']), 'Booking không được đổi bởi notification trên attempt đã failed.');
        $this->assertSame($attemptBefore, $this->paymentByCode($fx['paymentCode']), 'Attempt đã failed không được đổi bởi notification CAPTURED muộn.');
        $this->assertSame($seatsBefore, $this->seatStatusesOf((int) $bookingBefore['id']));
        $this->assertSame('deferred_review', $this->notificationByEventKey($lateCaptured->eventKey)['result_code']);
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

    public function testConcurrentIdenticalNotificationsConfirmOnce(): void
    {
        $fx = $this->pendingAttempt(seatCount: 1, guest: true);
        $notification = $this->notificationFor($fx['attempt'], (int) $fx['attempt']['amount_vnd'], VerifiedNotification::CAPTURED);
        $job = $this->applyVerifiedJob($notification, 'ipn');

        $outcomes = $this->runJobRace($this->showtimeId, [
            ['role' => 'w1', 'job' => $job],
            ['role' => 'w2', 'job' => $job],
        ]);

        $confirmed = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === ApplyOutcome::CONFIRMED));
        $replayed = array_values(array_filter($outcomes, static fn (array $o): bool => $o['outcome'] === ApplyOutcome::REPLAYED));
        $this->assertCount(1, $confirmed, 'Đúng một worker confirm: ' . json_encode($outcomes));
        $this->assertCount(1, $replayed, 'Worker còn lại phải replayed: ' . json_encode($outcomes));

        $booking = $this->bookingByCode($fx['bookingCode']);
        $this->assertCount(1, $this->ticketsOf((int) $booking['id']));
        $this->assertCount(1, $this->outboxOf((int) $booking['id']));
        $this->assertSame(1, $this->countNotificationsByEventKey($notification->eventKey));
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

    // ==============================================================
    // Helper — fixture
    // ==============================================================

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
    private function runJobRace(int $showtimeId, array $specs): array
    {
        $script = dirname(__DIR__, 2) . '/Support/payment_apply_worker.php';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT'));
        $tmpDir = sys_get_temp_dir() . '/paymentapplyrace-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $barrier = $tmpDir . '/barrier';
        $procs = [];
        $primary = null;
        $outcomes = [];

        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare('SELECT id FROM showtimes WHERE id = ? FOR UPDATE')->execute([$showtimeId]);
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
            file_put_contents($barrier, 'go');
            $this->assertTrue(
                $this->waitForShowtimeWaits($connectionIds, $coordinator, $showtimeId),
                'Chưa thấy đủ ' . count($connectionIds) . ' worker chờ khóa hàng showtimes.'
            );
            if ($this->pdo->commit() !== true) {
                throw new RuntimeException('Coordinator commit() trả về false.');
            }

            $outcomes = $this->collect($procs);
        } catch (Throwable $e) {
            $primary = $e;
        }

        $exited = $this->stopWorkers($procs);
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
