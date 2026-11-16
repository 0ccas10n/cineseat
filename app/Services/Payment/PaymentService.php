<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\PaymentGateway;
use App\Core\Database;
use App\Models\Booking;
use App\Models\PaymentNotification;
use App\Models\PaymentTransaction;
use App\Models\Showtime;
use App\Models\ShowtimeSeat;
use App\Services\BookingAccessPolicy;
use App\Services\Crypto\TokenVault;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyService;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Throwable;

/**
 * Tạo attempt thanh toán từ một booking `pending_payment` (M2a, `startAttempt`) và xác nhận
 * notification đã qua kiểm chữ ký (M2b, `applyVerified`).
 *
 * `startAttempt`: hai tx ngắn + một lời gọi gateway NGOÀI transaction. `applyVerified`: ĐÚNG
 * MỘT tx (không gọi gì ngoài), khóa showtime → booking → payment attempt (database-design.md
 * dòng 128) rồi MỚI ghi `payment_notifications` làm cổng dedupe (D7 plan M2b, sửa sau góp ý
 * người dùng — KHÔNG ghi trước khi khóa, vì FK của nó tới `payment_transactions` khiến InnoDB
 * khóa chia sẻ dòng attempt ngay lúc INSERT, phải khóa dòng đó trước).
 */
final class PaymentService
{
    /** D2 roadmap (03/11/2026): còn < 120 giây tới hạn thì không mở cổng thanh toán mới. */
    private const MIN_SECONDS_REMAINING = 120;

    private readonly Booking $bookings;
    private readonly PaymentTransaction $payments;
    private readonly Showtime $showtimes;
    private readonly ShowtimeSeat $seats;
    private readonly PaymentNotification $notifications;
    private readonly TicketIssuer $ticketIssuer;
    private readonly BookingAccessTokenIssuer $accessTokenIssuer;
    private readonly OutboxWriter $outboxWriter;
    /** Ghi trước execute(): lỗi có thể xảy ra sau khi server đã nhận lệnh. */
    private bool $writesAttempted = false;

    public function __construct(
        private readonly Database $database,
        private readonly PaymentGatewayRegistry $registry,
        private readonly TokenVault $tokenVault
    ) {
        $this->bookings = new Booking($database);
        $this->payments = new PaymentTransaction($database);
        $this->showtimes = new Showtime($database);
        $this->seats = new ShowtimeSeat($database);
        $this->notifications = new PaymentNotification($database);
        $this->ticketIssuer = new TicketIssuer($database, $tokenVault);
        $this->accessTokenIssuer = new BookingAccessTokenIssuer($database, $tokenVault);
        $this->outboxWriter = new OutboxWriter($database, $tokenVault);
    }

    /**
     * @return array{outcome:string, paymentCode:string, redirectUrl:?string, status:string}
     */
    public function startAttempt(
        string $bookingCode,
        string $provider,
        ?int $userId,
        int $sessionId,
        ?IdempotencyClaim $claim = null
    ): array {
        // Lớp chặn thứ ba: kiểm allowlist TRƯỚC khi mở transaction. Dùng CÙNG danh sách
        // `enabledProviders` mà constructor registry đã duyệt (lớp 1) — không độc lập với
        // bug trong CHÍNH danh sách đó (ví dụ `appEnv` sai chuỗi khiến guard 1 không chạy),
        // nhưng độc lập với bug trong `forProvider()` (ví dụ nhánh match sai), và luôn chặn
        // TRƯỚC khi chạm DB thay vì để `forProvider()` ném giữa transaction rồi rollback.
        if (!$this->registry->isEnabled($provider)) {
            throw PaymentException::of(
                PaymentException::PROVIDER_NOT_ALLOWED,
                "Provider không được phép ở môi trường hiện tại: {$provider}."
            );
        }

        [$attemptId, $bookingId, $merchantRef, $amountVnd] = $this->createAttempt($bookingCode, $provider, $userId, $sessionId, $claim);

        $gateway = $this->registry->forProvider($provider);
        $result = $this->callGatewayOutsideTransaction($gateway, $bookingId, $merchantRef, $amountVnd);

        return $this->applyCreateResult($attemptId, $result);
    }

    /**
     * Xác nhận một `VerifiedNotification` đã qua kiểm chữ ký (M2a's `verifyNotification()`,
     * ném TRƯỚC khi gọi tới đây) — M2b. `$rawBody` chỉ dùng tính `payment_notifications.payload_hash`,
     * không parse lại. Phạm vi D1 (plan M2b): chỉ xử lý confirm sạch + fail rõ ràng; mọi ca khác
     * ghi audit rồi ném `OUTCOME_REQUIRES_REVIEW` (chờ M2c).
     */
    public function applyVerified(
        string $provider,
        VerifiedNotification $notification,
        string $rawBody,
        string $source
    ): ApplyOutcome {
        $merchantAccountCode = $this->registry->forProvider($provider)->merchantAccountCode();
        $preAttempt = $this->payments->findByProviderMerchantRef($provider, $merchantAccountCode, $notification->merchantRef);
        if ($preAttempt === null) {
            // Review độc lập (F1): không bỏ qua — ghi audit TRƯỚC khi ném, kể cả khi không có
            // booking/attempt để khóa (không có gì để khóa: đây không phải tiền đã di chuyển
            // trong hệ thống này, chỉ là một notification không khớp được attempt nào).
            $this->recordUnmatchedNotification($provider, $notification, $rawBody, $source);
            throw PaymentException::of(
                PaymentException::NOTIFICATION_TRANSACTION_NOT_FOUND,
                "Không tìm thấy payment_transactions cho merchant_ref: {$notification->merchantRef}."
            );
        }
        $attemptId = (int) $preAttempt['id'];
        $bookingId = (int) $preAttempt['booking_id'];
        $preBooking = $this->bookings->findById($bookingId);
        if ($preBooking === null) {
            throw PaymentException::of(
                PaymentException::INCONSISTENT_STATE,
                "payment_transactions {$attemptId} trỏ tới booking {$bookingId} không còn tồn tại."
            );
        }
        $showtimeId = (int) $preBooking['showtime_id'];
        $context = ['attempt_id' => $attemptId, 'booking_id' => $bookingId, 'provider' => $provider];

        try {
            return $this->transaction($context, function () use (
                $provider,
                $notification,
                $rawBody,
                $source,
                $attemptId,
                $bookingId,
                $showtimeId
            ): ApplyOutcome|PaymentException {
                // D6/D7 (sửa): khóa showtime → booking → attempt TRƯỚC khi ghi payment_notifications
                // — FK của nó tới payment_transactions khiến InnoDB khóa chia sẻ dòng attempt ngay
                // lúc INSERT, nên dòng attempt phải đã bị TA tự khóa X trước đó.
                $showtime = $this->showtimes->lockById($showtimeId);
                $now = (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
                $booking = $this->bookings->lockById($bookingId);
                $attempt = $this->payments->lockById($attemptId);
                if ($showtime === null || $booking === null || $attempt === null || (int) $attempt['booking_id'] !== $bookingId) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Showtime/booking/attempt biến mất giữa lúc khóa.');
                }

                $this->writesAttempted = true;
                $notificationId = $this->notifications->insertReceived([
                    'provider' => $provider,
                    'eventKey' => $notification->eventKey,
                    'merchantRef' => $notification->merchantRef,
                    'transactionId' => $attemptId,
                    'source' => $source,
                    'observedAmountVnd' => $notification->amountVnd,
                    'signatureValid' => true,
                    'payloadHash' => hash('sha256', $rawBody, true),
                    'safePayload' => json_encode($notification->rawSafe, JSON_THROW_ON_ERROR),
                    'now' => $now,
                ]);

                return $this->branchAndApply($notification, $notificationId, $booking, $attempt, $showtime, $now);
            });
        } catch (PDOException $e) {
            if (!$this->isProviderEventDuplicate($e)) {
                throw $e;
            }
            // D7 (sửa): trùng UQ (provider,event_key) ⇒ transaction() đã rollback toàn bộ (nhả cả
            // 3 khóa) qua catch(Throwable) của chính nó trước khi ném lại $e tới đây — đọc lại
            // KHÔNG khóa, ngoài transaction đã đóng.
            return $this->resolveReplay($provider, $notification->eventKey, $attemptId, (string) $preBooking['public_code']);
        }
    }

    /** @param array<string,mixed> $booking @param array<string,mixed> $attempt @param array<string,mixed> $showtime */
    private function branchAndApply(
        VerifiedNotification $notification,
        int $notificationId,
        array $booking,
        array $attempt,
        array $showtime,
        string $now
    ): ApplyOutcome|PaymentException {
        $bookingId = (int) $booking['id'];
        $attemptId = (int) $attempt['id'];
        $amountMatches = $notification->amountVnd === (int) $attempt['amount_vnd'];
        $attemptOpen = in_array($attempt['status'], ['pending', 'unknown'], true);

        if (
            $notification->outcome === VerifiedNotification::CAPTURED
            && $amountMatches && $booking['status'] === 'pending_payment' && $attemptOpen
        ) {
            return $this->confirm($notification, $notificationId, $booking, $attempt, $showtime, $now);
        }

        if ($notification->outcome === VerifiedNotification::FAILED && $attemptOpen) {
            if ($this->payments->markFailedByNotification($attemptId, $now) !== 1) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, "Không chuyển được attempt {$attemptId} sang failed.");
            }
            $this->notifications->markProcessed($notificationId, 'failed_by_gateway', $now);
            return new ApplyOutcome(ApplyOutcome::FAILED, (string) $booking['public_code'], $attemptId);
        }

        // D1: ngoài phạm vi M2b (lệch số tiền khi CAPTURED, booking đã đóng, hoặc attempt đã ở
        // trạng thái cuối) — ghi audit rồi trả exception làm giá trị (transaction() commit dòng
        // payment_notifications TRƯỚC rồi mới ném, không âm thầm bỏ qua — chờ M2c xử lý thật).
        $this->notifications->markProcessed($notificationId, 'deferred_review', $now);
        return PaymentException::of(
            PaymentException::OUTCOME_REQUIRES_REVIEW,
            'Notification ngoài phạm vi M2b (lệch số tiền/booking đã đóng/attempt đã kết thúc) — chờ M2c.',
            ['notification_id' => $notificationId, 'booking_id' => $bookingId, 'attempt_id' => $attemptId]
        );
    }

    /** @param array<string,mixed> $booking @param array<string,mixed> $attempt @param array<string,mixed> $showtime */
    private function confirm(
        VerifiedNotification $notification,
        int $notificationId,
        array $booking,
        array $attempt,
        array $showtime,
        string $now
    ): ApplyOutcome {
        $bookingId = (int) $booking['id'];
        $attemptId = (int) $attempt['id'];
        $showtimeId = (int) $showtime['id'];

        $seatIds = $this->seats->lockByBooking($showtimeId, $bookingId);
        if ($seatIds === []) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, "Booking {$bookingId} pending_payment không có ghế pending_payment.");
        }
        if ($this->payments->markSucceeded($attemptId, $notification->amountVnd, $notification->gatewayTransactionId, $notification->providerPaidAt, $now) !== 1) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, "Không chuyển được attempt {$attemptId} sang succeeded.");
        }
        if ($this->bookings->confirmPending($bookingId, $attemptId, $now) !== 1) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, "Không chuyển được booking {$bookingId} sang confirmed.");
        }
        if ($this->seats->markSold($showtimeId, $seatIds, $bookingId, $now) !== count($seatIds)) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, "Không chuyển đủ ghế sang sold cho booking {$bookingId}.");
        }

        $tickets = $this->ticketIssuer->issueForBooking($bookingId, $showtimeId, $now);
        $expiresAt = $this->utc((string) $showtime['ends_at'])->modify('+24 hours');
        $accessToken = $this->accessTokenIssuer->issueForConfirmedBooking($booking, $expiresAt, $now);

        $this->outboxWriter->enqueue(
            'booking_confirmed',
            'booking',
            $bookingId,
            "booking-confirmed:{$bookingId}:v1",
            [
                'bookingCode' => (string) $booking['public_code'],
                'tickets' => $tickets,
                'accessToken' => $accessToken,
            ],
            $now
        );

        $this->notifications->markProcessed($notificationId, 'confirmed', $now);

        return new ApplyOutcome(ApplyOutcome::CONFIRMED, (string) $booking['public_code'], $attemptId);
    }

    private function resolveReplay(string $provider, string $eventKeyBinary, int $attemptId, string $bookingCode): ApplyOutcome
    {
        $existing = $this->notifications->findByProviderEventKey($provider, $eventKeyBinary);
        if ($existing === null) {
            throw PaymentException::of(
                PaymentException::INCONSISTENT_STATE,
                'UQ (provider,event_key) báo trùng nhưng không đọc lại được dòng cũ.'
            );
        }
        $resultCode = (string) $existing['result_code'];
        // Review độc lập (F3): CHỈ coi là "đã lặp lại an toàn" cho đúng 2 kết quả đã xử lý xong
        // thật — liệt trắng, không suy ra ngầm bằng cách loại trừ 'deferred_review'. Bất kỳ
        // result_code khác (NULL, 'transaction_not_found', hoặc mã mới M2c thêm sau) đều phải
        // ném, không được âm thầm trả REPLAYED.
        if ($resultCode === 'confirmed' || $resultCode === 'failed_by_gateway') {
            $existingAttemptId = $existing['transaction_id'] !== null ? (int) $existing['transaction_id'] : $attemptId;
            return new ApplyOutcome(ApplyOutcome::REPLAYED, $bookingCode, $existingAttemptId);
        }
        if ($resultCode === 'deferred_review') {
            // D7: replay của một ca chưa từng xử lý xong KHÔNG được coi là "đã lặp lại an toàn".
            throw PaymentException::of(
                PaymentException::OUTCOME_REQUIRES_REVIEW,
                'Notification đã từng deferred_review — chờ M2c xử lý lại.',
                ['notification_id' => $existing['id']]
            );
        }
        throw PaymentException::of(
            PaymentException::INCONSISTENT_STATE,
            "Replay của payment_notifications {$existing['id']} có result_code không xử lý được: " . ($resultCode === '' ? '(rỗng/NULL)' : $resultCode) . '.',
            ['notification_id' => $existing['id']]
        );
    }

    /**
     * Notification không khớp attempt nào (merchant_ref lạ) — ghi audit trong tx RIÊNG của
     * chính nó (không có showtime/booking để khóa, không có gì để rollback cùng). Tự chịu
     * trùng khóa (provider,event_key) nếu cùng notification bị gửi lại trước khi có attempt
     * khớp — không ném lỗi khác, chỉ không ghi thêm (đã có từ lần trước).
     */
    private function recordUnmatchedNotification(
        string $provider,
        VerifiedNotification $notification,
        string $rawBody,
        string $source
    ): void {
        $pdo = $this->database->pdo();
        if ($pdo->inTransaction()) {
            throw PaymentException::of(PaymentException::CALLER_TRANSACTION, 'PaymentService phải sở hữu transaction.');
        }
        $pdo->beginTransaction();
        try {
            $now = (string) $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            $notificationId = $this->notifications->insertReceived([
                'provider' => $provider,
                'eventKey' => $notification->eventKey,
                'merchantRef' => $notification->merchantRef,
                'transactionId' => null,
                'source' => $source,
                'observedAmountVnd' => $notification->amountVnd,
                'signatureValid' => true,
                'payloadHash' => hash('sha256', $rawBody, true),
                'safePayload' => json_encode($notification->rawSafe, JSON_THROW_ON_ERROR),
                'now' => $now,
            ]);
            $this->notifications->markProcessed($notificationId, 'transaction_not_found', $now);
            if ($pdo->commit() !== true) {
                throw new PDOException('PDO::commit() returned false.');
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (!$this->isProviderEventDuplicate($e)) {
                throw $e;
            }
            // Đã ghi từ lần gọi trước (replay của chính ca "không khớp") — không cần ghi lại.
        }
    }

    private function isProviderEventDuplicate(PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062
            && str_contains($e->getMessage(), 'uq_payment_notifications_provider_event');
    }

    /** @return array{0:int,1:int,2:string,3:int} attemptId, bookingId, merchantRef, amountVnd */
    private function createAttempt(
        string $bookingCode,
        string $provider,
        ?int $userId,
        int $sessionId,
        ?IdempotencyClaim $claim
    ): array {
        $context = ['booking_code' => $bookingCode, 'provider' => $provider];

        return $this->transaction($context, function () use ($bookingCode, $provider, $userId, $sessionId, $claim): array {
            [$booking, $now] = $this->lockOwnedPendingBooking($bookingCode, $userId, $sessionId);
            $bookingId = (int) $booking['id'];

            if ($this->payments->lockActiveByBookingId($bookingId) !== null) {
                throw PaymentException::of(
                    PaymentException::ATTEMPT_IN_PROGRESS,
                    'Booking đã có một attempt thanh toán đang xử lý.'
                );
            }

            $this->writesAttempted = true;
            $merchantRef = bin2hex(random_bytes(24));
            $gatewayConfig = $this->registry->forProvider($provider);
            try {
                $attemptId = $this->payments->insertCreating([
                    'publicCode' => bin2hex(random_bytes(24)),
                    'bookingId' => $bookingId,
                    'provider' => $provider,
                    'merchantAccountCode' => $gatewayConfig->merchantAccountCode(),
                    'protocolVersion' => $gatewayConfig->protocolVersion(),
                    'merchantRef' => $merchantRef,
                    'amountVnd' => (int) $booking['total_vnd'],
                    'requestId' => bin2hex(random_bytes(24)),
                    'encryptionKeyId' => $this->tokenVault->activeKeyId(),
                    'now' => $now,
                ]);
            } catch (PDOException $e) {
                // Lớp chặn cuối dưới DB (UQ active_booking_id) — pre-check trên đã khóa booking
                // nên đường này chỉ tới nếu có bug/đường ghi khác bỏ qua khóa; dịch thành lỗi
                // nghiệp vụ rõ ràng, không để lộ 23000/1062 trần.
                if ($this->isActiveBookingUniqueViolation($e)) {
                    throw PaymentException::of(
                        PaymentException::ATTEMPT_IN_PROGRESS,
                        'Booking đã có một attempt thanh toán đang xử lý.',
                        [],
                        $e
                    );
                }
                throw $e;
            }

            if ($claim !== null) {
                (new IdempotencyService($this->database))->complete(
                    $this->database->pdo(),
                    (int) $claim->id,
                    (string) $claim->leaseToken,
                    'payment_transaction',
                    $attemptId,
                    201
                );
            }

            return [$attemptId, $bookingId, $merchantRef, (int) $booking['total_vnd']];
        });
    }

    private function isActiveBookingUniqueViolation(PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062
            && str_contains($e->getMessage(), 'uq_payment_transactions_active_booking');
    }

    /**
     * Khóa showtime rồi booking (đúng thứ tự chuẩn), kiểm sở hữu/trạng thái/thời hạn.
     *
     * @return array{0:array<string,mixed>,1:string}
     */
    private function lockOwnedPendingBooking(string $bookingCode, ?int $userId, int $sessionId): array
    {
        $pre = $this->bookings->findByPublicCode($bookingCode);
        if ($pre === null) {
            throw $this->notFound();
        }
        // Khóa showtime để giữ đúng thứ tự chuẩn (database-design.md dòng 128) và là chốt
        // tuần tự hóa THẬT giữa hai lần gọi cùng booking (xem test race) — KHÔNG gọi
        // lockOnSaleShowtime()-equivalent: một booking pending_payment chỉ tồn tại khi suất
        // đã publish (không còn draft nên không bị hủy — xem ShowtimeCanceller), và cửa sổ
        // bán đã được chốt vào booking.expires_at từ lúc tạo đơn (≤ sales_close_at); không có
        // gì mới để re-validate ở đây.
        $this->showtimes->lockById((int) $pre['showtime_id']);
        $now = (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();

        $booking = $this->bookings->lockByPublicCode($bookingCode);
        if ($booking === null || !BookingAccessPolicy::canAccess($booking, $userId, $sessionId)) {
            throw $this->notFound();
        }
        if ($booking['status'] !== 'pending_payment') {
            throw PaymentException::of(PaymentException::BOOKING_NOT_PENDING, 'Booking không ở trạng thái pending_payment.');
        }
        $remaining = $this->utc((string) $booking['expires_at'])->getTimestamp() - $this->utc($now)->getTimestamp();
        if ($remaining < self::MIN_SECONDS_REMAINING) {
            throw PaymentException::of(
                PaymentException::PAYMENT_WINDOW_TOO_SHORT,
                "Còn {$remaining} giây tới hạn, dưới ngưỡng " . self::MIN_SECONDS_REMAINING . 's.'
            );
        }

        return [$booking, $now];
    }

    /** Gọi "thế giới ngoài" — KHÔNG được có transaction DB đang mở khi vào đây. */
    private function callGatewayOutsideTransaction(
        PaymentGateway $gateway,
        int $bookingId,
        string $merchantRef,
        int $amountVnd
    ): ?CreateResult {
        if ($this->database->pdo()->inTransaction()) {
            throw PaymentException::of(
                PaymentException::INCONSISTENT_STATE,
                'Gọi gateway khi transaction DB còn mở — vi phạm thiết kế, không được xảy ra.'
            );
        }
        try {
            return $gateway->createPayment(new PaymentRequest($bookingId, $merchantRef, $amountVnd, "Thanh toán đơn {$merchantRef}"));
        } catch (Throwable) {
            // Không biết gateway đã nhận yêu cầu chưa ⇒ coi như unknown, không giả định rejected.
            return null;
        }
    }

    /** @return array{outcome:string, paymentCode:string, redirectUrl:?string, status:string} */
    private function applyCreateResult(int $attemptId, ?CreateResult $result): array
    {
        $context = ['attempt_id' => $attemptId];

        return $this->transaction($context, function () use ($attemptId, $result): array {
            $now = (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            $this->writesAttempted = true;

            if ($result === null || $result->outcome === CreateResult::UNKNOWN) {
                $this->payments->markUnknown($attemptId, $now);
            } elseif ($result->outcome === CreateResult::REJECTED) {
                $this->payments->markFailed($attemptId, $now);
            } else {
                ['ciphertext' => $ciphertext, 'keyId' => $keyId] = $this->tokenVault->encrypt($result->redirectUrl);
                $this->payments->markPending($attemptId, $ciphertext, $keyId, $result->gatewayTransactionId, $now);
            }

            // Đọc lại trạng thái THẬT — UPDATE có thể đã trả 0 dòng nếu một nhánh khác (IPN,
            // chưa có ở M2a) vượt trước; không coi là lỗi, chỉ không ghi đè.
            $attempt = $this->payments->findById($attemptId);
            if ($attempt === null) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Attempt vừa tạo không còn tồn tại.');
            }

            return [
                'outcome' => $attempt['status'],
                'paymentCode' => (string) $attempt['public_code'],
                'redirectUrl' => $attempt['status'] === 'pending' ? ($result?->redirectUrl) : null,
                'status' => (string) $attempt['status'],
            ];
        });
    }

    private function notFound(): PaymentException
    {
        return PaymentException::of(PaymentException::BOOKING_NOT_FOUND, 'Không tìm thấy booking.');
    }

    private function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /**
     * Ném exception thì rollback; trả exception (từ M2b `applyVerified`, nhánh `deferred_review` —
     * D1 plan M2b) thì commit phần đã ghi (ví dụ audit `payment_notifications`) rồi MỚI ném (khuôn
     * `BookingService::transaction()`).
     *
     * @template T
     * @param array<string,mixed> $context
     * @param callable():(T|PaymentException) $work
     * @return T
     */
    private function transaction(array $context, callable $work): mixed
    {
        $pdo = $this->database->pdo();
        if ($pdo->inTransaction()) {
            throw PaymentException::of(PaymentException::CALLER_TRANSACTION, 'PaymentService phải sở hữu transaction.', $context);
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->writesAttempted = false;
        $pdo->beginTransaction();
        try {
            $result = $work();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $this->rollbackOrReport($pdo, $e, $context);
            }
            throw $e;
        }
        $this->commitOrReport($pdo, $context);
        if ($result instanceof PaymentException) {
            throw $result;
        }
        return $result;
    }

    /** @param array<string,mixed> $context */
    private function commitOrReport(PDO $pdo, array $context): void
    {
        try {
            if ($pdo->commit() !== true) {
                throw new PDOException('PDO::commit() returned false.');
            }
        } catch (Throwable $commitFailure) {
            $writes = $this->writesAttempted;
            throw PaymentException::of(
                $writes ? PaymentException::COMMIT_OUTCOME_UNKNOWN : PaymentException::TRANSACTION_CLOSE_FAILED,
                $writes
                    ? 'Commit payment không xác nhận được; KHÔNG retry hoặc dùng lại connection để phân giải.'
                    : 'Không đóng được transaction chỉ đọc; KHÔNG dùng lại connection này.',
                $context + ['has_writes' => $writes, 'commit_error' => $commitFailure->getMessage()],
                $commitFailure
            );
        }
    }

    /** @param array<string,mixed> $context */
    private function rollbackOrReport(PDO $pdo, Throwable $original, array $context): void
    {
        try {
            if ($pdo->rollBack() !== true) {
                throw new PDOException('PDO::rollBack() returned false.');
            }
        } catch (Throwable $rollbackFailure) {
            throw PaymentException::of(
                PaymentException::ROLLBACK_FAILED,
                'Rollback payment thất bại; loại bỏ connection và kiểm tra bằng connection khác.',
                $context + ['writes_attempted' => $this->writesAttempted, 'rollback_error' => $rollbackFailure->getMessage()],
                $rollbackFailure,
                $original
            );
        }
    }
}
