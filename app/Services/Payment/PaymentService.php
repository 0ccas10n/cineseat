<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\Payment\InvalidSignature;
use App\Contracts\PaymentGateway;
use App\Core\Database;
use App\Database\PdoConnection;
use App\Legacy\Models\Booking;
use App\Legacy\Models\BookingItem;
use App\Legacy\Models\PaymentNotification;
use App\Legacy\Models\PaymentReview;
use App\Legacy\Models\PaymentTransaction;
use App\Legacy\Models\Refund;
use App\Legacy\Models\Showtime;
use App\Legacy\Models\ShowtimeSeat;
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

        if ($result?->outcome === CreateResult::ACCEPTED && $provider === 'fake') {
            try {
                $parts = parse_url($result->redirectUrl);
                if (
                    !is_array($parts) || array_diff(array_keys($parts), ['path', 'query']) !== []
                    || ($parts['path'] ?? '') !== '/payments/fake/pay'
                    || count(explode('&', $parts['query'] ?? '')) !== 3
                ) {
                    throw new InvalidSignature('URL thanh toán fake không hợp lệ.');
                }
                parse_str($parts['query'], $query);
                $link = $this->registry->verifyFakePaymentLink($query);
                if ($link['merchantRef'] !== $merchantRef || $link['amountVnd'] !== $amountVnd) {
                    throw new InvalidSignature('Link fake không thuộc attempt vừa tạo.');
                }
            } catch (InvalidSignature) {
                // Không tin response create: giữ ref cũ để đối soát, không redirect khách.
                $result = null;
            }
        }
        return $this->applyCreateResult($attemptId, $result);
    }

    /** Đọc lại resource hiện tại khi replay key; không gọi lại gateway. */
    public function replayAttempt(?int $userId, int $sessionId, int $attemptId): array
    {
        $attempt = $this->payments->findReplaySnapshot($attemptId);
        if ($attempt === null || !BookingAccessPolicy::canAccess($attempt, $userId, $sessionId)) {
            throw $this->notFound();
        }
        $url = null;
        if ($attempt['status'] === 'pending' && $attempt['booking_status'] === 'pending_payment'
            && $attempt['booking_expires_at'] > $attempt['server_now'] && $attempt['sales_close_at'] > $attempt['server_now']
            && ($attempt['gateway_expires_at'] === null || $attempt['gateway_expires_at'] > $attempt['server_now'])
            && $attempt['payment_url_ciphertext'] !== null) {
            $url = $this->tokenVault->decrypt($attempt['payment_url_ciphertext'], $attempt['encryption_key_id']);
        }
        return [
            'outcome' => $attempt['status'], 'paymentCode' => $attempt['public_code'],
            'redirectUrl' => $url, 'status' => $attempt['status'],
        ];
    }

    /**
     * Xác nhận một `VerifiedNotification` đã qua kiểm chữ ký (M2a's `verifyNotification()`,
     * ném TRƯỚC khi gọi tới đây). `$rawBody` chỉ dùng tính payload_hash, không parse lại.
     * Ghi tiền thật trước phân loại; confirm/review/refund và dedupe nằm cùng transaction.
     * Chỉ retry deadlock/timeout sau rollback xác nhận, không retry commit outcome unknown.
     */
    public function applyVerified(
        string $provider,
        VerifiedNotification|QueryResult $notification,
        string $rawBody,
        string $source,
        ?int $attemptId = null,
        ?string $reconcileOwner = null
    ): ApplyOutcome {
        if ($notification instanceof QueryResult && ($source !== 'query' || $attemptId === null || $reconcileOwner === null)) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Query cần attempt và lease owner.');
        }
        return $this->applyObservation($provider, $notification, $rawBody, $source, $attemptId, $reconcileOwner, false, true);
    }

    /** Transport fail/budget hết chỉ lên lịch lại; không audit giả khi chưa query. */
    public function deferReconcile(string $provider, int $attemptId, string $owner, bool $queryAttempted = true): ApplyOutcome
    {
        return $this->applyObservation($provider, new QueryResult('unknown', null, []), '', 'query', $attemptId, $owner, true, $queryAttempted);
    }

    private function applyObservation(
        string $provider,
        VerifiedNotification|QueryResult $notification,
        string $rawBody,
        string $source,
        ?int $attemptId,
        ?string $reconcileOwner,
        bool $transportFailure,
        bool $queryAttempted
    ): ApplyOutcome {
        for ($try = 0; $try < 2; $try++) {
            try {
                return $this->applyVerifiedOnce($provider, $notification, $rawBody, $source, $attemptId, $reconcileOwner, $transportFailure, $queryAttempted);
            } catch (PDOException $e) {
                if (
                    $try !== 0 || !in_array((int) ($e->errorInfo[1] ?? 0), [1213, 1205], true)
                    || $this->database->pdo()->inTransaction()
                ) {
                    throw $e;
                }
                // Retry toàn nghiệp vụ sau rollback, không gọi gateway hay tái dùng state cũ.
                usleep(random_int(1000, 10000));
            }
        }
        throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Vượt giới hạn retry payment.');
    }

    private function applyVerifiedOnce(
        string $provider,
        VerifiedNotification|QueryResult $notification,
        string $rawBody,
        string $source,
        ?int $queryAttemptId,
        ?string $reconcileOwner,
        bool $transportFailure,
        bool $queryAttempted
    ): ApplyOutcome {
        $merchantAccountCode = $this->registry->forProvider($provider)->merchantAccountCode();
        $preAttempt = $notification instanceof QueryResult
            ? $this->payments->findById((int) $queryAttemptId)
            : $this->payments->findByProviderMerchantRef($provider, $merchantAccountCode, $notification->merchantRef);
        if ($preAttempt === null) {
            if ($notification instanceof QueryResult) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không tìm thấy query attempt.');
            }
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

        return $this->transaction($context, function () use (
            $provider,
            $notification,
            $rawBody,
            $source,
            $attemptId,
            $bookingId,
            $showtimeId,
            $reconcileOwner,
            $transportFailure,
            $queryAttempted
        ): ApplyOutcome {
            // D6/D7 (sửa): khóa showtime → booking → attempt TRƯỚC khi ghi payment_notifications
            // — FK của nó tới payment_transactions khiến InnoDB khóa chia sẻ dòng attempt ngay
            // lúc INSERT, nên dòng attempt phải đã bị TA tự khóa X trước đó.
            $pdo = $this->database->pdo();
            $previousWait = null;
            try {
                if ($notification instanceof QueryResult) {
                    // Query đã tốn I/O: tranh khóa thì hoãn theo lease, không chờ thêm ngoài budget run.
                    $previousWait = (int) $pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
                    $pdo->exec('SET SESSION innodb_lock_wait_timeout=0');
                }
                $showtime = $this->showtimes->lockById($showtimeId);
                $now = (string) $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
                $booking = $this->bookings->lockById($bookingId);
                $attempt = null;
                foreach ($this->payments->lockByBookingId($bookingId) as $lockedAttempt) {
                    if ((int) $lockedAttempt['id'] === $attemptId) {
                        $attempt = $lockedAttempt;
                    }
                }
                if ($showtime === null || $booking === null || $attempt === null || (int) $attempt['booking_id'] !== $bookingId) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Showtime/booking/attempt biến mất giữa lúc khóa.');
                }

                if ($notification instanceof QueryResult) {
                    $gateway = $this->registry->forProvider($provider);
                    if ($attempt['provider'] !== $provider || $attempt['merchant_account_code'] !== $gateway->merchantAccountCode()
                        || $attempt['protocol_version'] !== $gateway->protocolVersion()) {
                        throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Binding query không khớp adapter.');
                    }
                    return $this->applyQueryUnderLocks($notification, $attempt, $booking, $showtime, (string) $reconcileOwner, $now, $transportFailure, $queryAttempted);
                }
            } finally {
                if ($previousWait !== null) {
                    $pdo->exec('SET SESSION innodb_lock_wait_timeout=' . $previousWait);
                }
            }

            $this->writesAttempted = true;
            try {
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
            } catch (PDOException $e) {
                if (!$this->isProviderEventDuplicate($e)) {
                    throw $e;
                }
                $existing = $this->notifications->lockByProviderEventKey($provider, $notification->eventKey);
                if ($existing === null || (int) $existing['transaction_id'] !== $attemptId) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Event trùng không thuộc attempt đang khóa.');
                }
                $notificationId = (int) $existing['id'];
                if (in_array($existing['result_code'], [
                    'confirmed', 'failed_by_gateway', 'replayed', 'late_capture',
                    'duplicate_capture', 'amount_mismatch', 'unknown_outcome', 'ignored',
                ], true)) {
                    return new ApplyOutcome(ApplyOutcome::REPLAYED, (string) $booking['public_code'], $attemptId);
                }
                if ($existing['result_code'] !== 'deferred_review') {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Event trùng có result_code không hỗ trợ.');
                }
            }

            return $this->branchAndApply($notification, $notificationId, $booking, $attempt, $showtime, $now);
        });
    }

    /** Query đã xác thực được chuẩn hóa tại attempt đang khóa; không lấy số tiền expected giả làm observed. */
    private function applyQueryUnderLocks(
        QueryResult $query,
        array $attempt,
        array $booking,
        array $showtime,
        string $owner,
        string $now,
        bool $transportFailure,
        bool $queryAttempted
    ): ApplyOutcome {
        $id = (int) $attempt['id'];
        $ignored = new ApplyOutcome(ApplyOutcome::IGNORED, (string) $booking['public_code'], $id);
        if ($attempt['reconcile_locked_by'] !== $owner || $attempt['reconcile_locked_until'] === null
            || $this->utc((string) $attempt['reconcile_locked_until']) <= $this->utc($now)) {
            return $ignored;
        }
        if ($this->notifications->hasDeferredReview($id)) {
            $this->writesAttempted = true;
            if ($this->payments->setReconciliation($id, 'manual_review', null, $now) !== 1) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không quarantine được query lease.');
            }
            return $ignored;
        }
        $this->writesAttempted = true;
        if ($queryAttempted && $this->payments->stampQueried($id, $owner, $now) !== 1) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không ghi được query clock dưới lease.');
        }
        $safe = ['status' => $query->status, 'captured_amount_vnd' => $query->capturedAmountVnd];
        $key = hash('sha256', json_encode(['query', $attempt['provider'], $attempt['merchant_account_code'],
            $attempt['merchant_ref'], $query->status, $query->capturedAmountVnd, $query->gatewayTransactionId], JSON_THROW_ON_ERROR), true);
        $existing = $this->notifications->lockByProviderEventKey((string) $attempt['provider'], $key);
        $outcome = $ignored;
        if ($transportFailure) {
            $outcome = $ignored;
        } elseif ($existing === null) {
            $notificationId = $this->notifications->insertReceived([
                'provider' => $attempt['provider'], 'eventKey' => $key, 'merchantRef' => $attempt['merchant_ref'],
                'transactionId' => $id, 'source' => 'query', 'observedAmountVnd' => $query->capturedAmountVnd,
                'signatureValid' => true, 'payloadHash' => hash('sha256', json_encode($safe, JSON_THROW_ON_ERROR), true),
                'safePayload' => json_encode($safe, JSON_THROW_ON_ERROR), 'now' => $now,
            ]);
            if (in_array($query->status, ['captured', 'failed'], true)) {
                $normalized = new VerifiedNotification((string) $attempt['merchant_ref'], $query->gatewayTransactionId,
                    $query->capturedAmountVnd ?? 0, $query->status, $key, $query->providerPaidAt, $safe);
                $outcome = $this->branchAndApply($normalized, $notificationId, $booking, $attempt, $showtime, $now);
            } else {
                if ($this->notifications->markProcessed($notificationId, ApplyOutcome::IGNORED, $now) !== 1) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không ghi được audit query.');
                }
            }
        } else {
            if ((int) $existing['transaction_id'] !== $id) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Query dedupe không thuộc attempt.');
            }
            $outcome = in_array($query->status, ['captured', 'failed'], true)
                ? new ApplyOutcome(ApplyOutcome::REPLAYED, (string) $booking['public_code'], $id) : $ignored;
        }
        if ($attempt['status'] === 'creating') {
            if ($query->status === 'pending') {
                if ($this->payments->markQueryPending($id, $now) !== 1) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không chuyển được creating đã nhận.');
                }
            } elseif (in_array($query->status, ['unknown', 'not_found'], true)
                && $this->utc((string) $attempt['created_at'])->modify('+60 seconds') <= $this->utc($now)) {
                if ($this->payments->markUnknown($id, $now) !== 1) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không phục hồi được stale creating.');
                }
            }
        }
        $current = $this->payments->findById($id);
        $review = $this->database->pdo()->prepare("SELECT id FROM payment_reviews WHERE transaction_id=? AND status='open' LIMIT 1");
        $review->execute([$id]);
        $state = $current['reconciliation_state'] === 'manual_review' || $review->fetchColumn() !== false
            ? 'manual_review' : ($current['status'] === 'succeeded' || $query->status === 'failed' ? 'settled' : 'pending');
        if ($state === 'pending' && $this->utc((string) $current['created_at'])->modify('+24 hours') <= $this->utc($now)) {
            $this->recordReview($id, ApplyOutcome::UNKNOWN_OUTCOME, $now, 'reconcile_horizon');
            $state = 'manual_review';
        }
        // U1 có thể đã kết thúc lease trong cùng transaction sau khi kiểm owner ở trên.
        if ($current['reconcile_locked_by'] === $owner) {
            $next = $state === 'pending' ? $this->utc($now)->modify('+30 seconds')->format('Y-m-d H:i:s.u') : null;
            if ($this->payments->finishReconcile($id, $owner, $state, $next, $now) !== 1) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không kết thúc được lease query.');
            }
        } elseif ($current['reconciliation_state'] !== 'manual_review') {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Lease query thay đổi trong pipeline.');
        }
        return $outcome;
    }

    /** @param array<string,mixed> $booking @param array<string,mixed> $attempt @param array<string,mixed> $showtime */
    private function branchAndApply(
        VerifiedNotification $notification,
        int $notificationId,
        array $booking,
        array $attempt,
        array $showtime,
        string $now
    ): ApplyOutcome {
        $attemptId = (int) $attempt['id'];
        $attemptOpen = in_array($attempt['status'], ['creating', 'pending', 'unknown'], true);
        if ($notification->outcome === VerifiedNotification::FAILED && $attemptOpen) {
            if ($this->payments->markFailedByNotification($attemptId, $now) !== 1) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không ghi được failed.');
            }
            $this->notifications->markProcessed($notificationId, 'failed_by_gateway', $now);
            return new ApplyOutcome(ApplyOutcome::FAILED, (string) $booking['public_code'], $attemptId);
        }
        if (
            $notification->outcome === VerifiedNotification::CAPTURED && $attempt['status'] === 'succeeded'
            && $notification->amountVnd === (int) $attempt['captured_amount_vnd']
            && ($notification->gatewayTransactionId === null || $attempt['gateway_transaction_id'] === null
                || $notification->gatewayTransactionId === $attempt['gateway_transaction_id'])
        ) {
            $this->notifications->markProcessed($notificationId, 'replayed', $now);
            return new ApplyOutcome(ApplyOutcome::REPLAYED, (string) $booking['public_code'], $attemptId);
        }
        if ($notification->outcome === VerifiedNotification::CAPTURED && $attempt['status'] === 'succeeded') {
            $reviewId = $this->recordReview($attemptId, ApplyOutcome::UNKNOWN_OUTCOME, $now);
            $this->notifications->markProcessed($notificationId, ApplyOutcome::UNKNOWN_OUTCOME, $now);
            return new ApplyOutcome(ApplyOutcome::UNKNOWN_OUTCOME, (string) $booking['public_code'], $attemptId, $reviewId);
        }
        if ($notification->outcome === VerifiedNotification::FAILED && in_array($attempt['status'], ['succeeded', 'failed', 'expired'], true)) {
            $this->notifications->markProcessed($notificationId, ApplyOutcome::IGNORED, $now);
            return new ApplyOutcome(ApplyOutcome::IGNORED, (string) $booking['public_code'], $attemptId);
        }
        if ($notification->outcome !== VerifiedNotification::CAPTURED) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Outcome/trạng thái attempt chưa hỗ trợ.');
        }

        // Bước 1: luôn ghi tiền thật trước khi phân loại theo booking; mọi bước chung một tx.
        $changed = $attemptOpen
            ? $this->payments->markSucceeded($attemptId, $notification->amountVnd, $notification->gatewayTransactionId, $notification->providerPaidAt, $now)
            : $this->payments->markSucceededFromTerminal($attemptId, $notification->amountVnd, $notification->gatewayTransactionId, $notification->providerPaidAt, $now);
        if ($changed !== 1) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không ghi nhận được capture.');
        }
        // Tiền đã ghi cho incoming; local close cửa sổ còn lại trước khi đụng allocation.
        $activeIds = [];
        foreach ($this->payments->lockByBookingId((int) $booking['id']) as $other) {
            if (in_array($other['status'], ['creating', 'pending', 'unknown'], true)) {
                $activeIds[] = (int) $other['id'];
            }
        }
        if ($this->payments->closeActive($activeIds, $now) !== count($activeIds)) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không đóng đủ attempt còn active.');
        }

        // Bước 2: chỉ nhánh confirm kiểm tập ghế; ghế đơn đã đóng có thể được phân bổ lại.
        if ($notification->amountVnd !== (int) $attempt['amount_vnd']) {
            if ($booking['status'] === 'pending_payment') {
                $this->closePendingBookingAndReleaseSeats($booking, 'cancelled', $now);
            }
            return $this->recordReviewAndRefund($notification, $notificationId, $booking, $attempt, ApplyOutcome::AMOUNT_MISMATCH, $now);
        }
        if ($booking['status'] === 'confirmed') {
            return $this->recordReviewAndRefund($notification, $notificationId, $booking, $attempt, ApplyOutcome::DUPLICATE_CAPTURE, $now);
        }
        if (in_array($booking['status'], ['expired', 'cancelled'], true)) {
            return $this->recordReviewAndRefund($notification, $notificationId, $booking, $attempt, ApplyOutcome::LATE_CAPTURE, $now);
        }
        if ($booking['status'] !== 'pending_payment') {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Trạng thái booking không hỗ trợ capture.');
        }
        if (
            $this->utc($now) >= $this->utc((string) $booking['expires_at'])
            || $this->utc($now) >= $this->utc((string) $showtime['sales_close_at'])
        ) {
            $this->closePendingBookingAndReleaseSeats($booking, 'expired', $now);
            return $this->recordReviewAndRefund($notification, $notificationId, $booking, $attempt, ApplyOutcome::LATE_CAPTURE, $now);
        }
        return $this->confirm($notificationId, $booking, $attempt, $showtime, $now);
    }

    /** Đóng đơn và chỉ thả allocation còn thuộc đúng đơn dưới khóa showtime/booking. */
    private function closePendingBookingAndReleaseSeats(array $booking, string $toStatus, string $now): void
    {
        $showtimeId = (int) $booking['showtime_id'];
        $bookingId = (int) $booking['id'];
        $seatIds = $this->seats->lockByBooking($showtimeId, $bookingId);
        if ($seatIds !== [] && $this->seats->releasePending($showtimeId, $seatIds, $bookingId, $now) !== count($seatIds)) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không thả đủ allocation của đơn.');
        }
        if ($this->bookings->markStatus($bookingId, 'pending_payment', $toStatus, $now) !== 1) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không đóng được booking pending.');
        }
    }

    /** Tái dùng review/refund dưới khóa attempt; không ghi raw payload vào notes. */
    private function recordReviewAndRefund(
        VerifiedNotification $notification,
        int $notificationId,
        array $booking,
        array $attempt,
        string $reason,
        string $now
    ): ApplyOutcome {
        $reviewId = $this->recordReview((int) $attempt['id'], $reason, $now);
        $refund = (new Refund($this->database))->lockByReviewId($reviewId);
        $refundId = $refund === null
            ? (new RefundService($this->database))->requestCompensation(
                (int) $attempt['id'], $reviewId, $notification->amountVnd,
                (string) $attempt['provider'], (string) $attempt['merchant_account_code'], $reason . ': capture compensation', $now
            )
            : (int) $refund['id'];
        $this->notifications->markProcessed($notificationId, $reason, $now);
        return new ApplyOutcome($reason, (string) $booking['public_code'], (int) $attempt['id'], $reviewId, $refundId);
    }

    private function recordReview(int $attemptId, string $reason, string $now, ?string $notes = null): int
    {
        $reviews = new PaymentReview($this->database);
        try {
            return $reviews->insert(['transactionId' => $attemptId, 'reason' => $reason, 'notes' => $notes ?? $reason, 'now' => $now]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062 || !str_contains($e->getMessage(), 'uq_payment_reviews_tx_reason')) {
                throw $e;
            }
            $existing = $reviews->lockByTransactionAndReason($attemptId, $reason);
            if ($existing === null) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Review trùng nhưng không đọc lại được.');
            }
            return (int) $existing['id'];
        }
    }

    /** @param array<string,mixed> $booking @param array<string,mixed> $attempt @param array<string,mixed> $showtime */
    private function confirm(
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
        // U1: kiểm dưới khóa trước mutation confirm; giữ tiền thật khi allocation lệch.
        $itemSeatIds = array_column((new BookingItem($this->database))->findSeatIdsByBooking($bookingId), 'seatId');
        if ($seatIds === [] || $itemSeatIds !== $seatIds) {
            $this->closePendingBookingAndReleaseSeats($booking, 'cancelled', $now);
            $reviewId = $this->recordReview($attemptId, ApplyOutcome::UNKNOWN_OUTCOME, $now, 'allocation_integrity');
            if ($this->payments->setReconciliation($attemptId, 'manual_review', null, $now) !== 1) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không ghi được trạng thái đối soát integrity.');
            }
            $this->notifications->markProcessed($notificationId, ApplyOutcome::UNKNOWN_OUTCOME, $now);
            return new ApplyOutcome(ApplyOutcome::UNKNOWN_OUTCOME, (string) $booking['public_code'], $attemptId, $reviewId);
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
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $this->rollbackOrReport($pdo, $e, ['provider' => $provider]);
            }
            if (!$e instanceof PDOException || !$this->isProviderEventDuplicate($e)) {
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
                $connection = PdoConnection::borrow($this->database->pdo());
                (new IdempotencyService($connection))->complete(
                    $connection,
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
        if ($this->utc((string) $booking['expires_at']) < $this->utc($now)->modify('+' . self::MIN_SECONDS_REMAINING . ' seconds')) {
            throw PaymentException::of(
                PaymentException::PAYMENT_WINDOW_TOO_SHORT,
                'Thời gian tới hạn dưới ngưỡng ' . self::MIN_SECONDS_REMAINING . 's.'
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
        $preAttempt = $this->payments->findById($attemptId);
        $preBooking = $preAttempt === null ? null : $this->bookings->findById((int) $preAttempt['booking_id']);
        if ($preBooking === null) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không tìm thấy booking của attempt vừa tạo.');
        }
        $bookingId = (int) $preBooking['id'];
        $showtimeId = (int) $preBooking['showtime_id'];
        $context = ['attempt_id' => $attemptId];

        return $this->transaction($context, function () use ($attemptId, $result, $bookingId, $showtimeId): array {
            $showtime = $this->showtimes->lockById($showtimeId);
            $now = (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            $booking = $this->bookings->lockById($bookingId);
            $attempt = null;
            foreach ($this->payments->lockByBookingId($bookingId) as $lockedAttempt) {
                if ((int) $lockedAttempt['id'] === $attemptId) {
                    $attempt = $lockedAttempt;
                }
            }
            if ($showtime === null || $booking === null || $attempt === null || (int) $booking['showtime_id'] !== $showtimeId) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Showtime/booking/attempt biến mất giữa lúc khóa create result.');
            }
            $redirectUrl = null;
            // IPN/expiry có thể thắng trong lúc gateway chưa trả; không encrypt URL terminal.
            if ($attempt['status'] === 'creating') {
                $this->writesAttempted = true;
                if (
                    $booking['status'] !== 'pending_payment'
                    || $this->utc($now) >= $this->utc((string) $booking['expires_at'])
                    || $this->utc($now) >= $this->utc((string) $showtime['sales_close_at'])
                ) {
                    // Local close không chứng minh provider chưa thu; giữ ref để đối soát D3/D4.
                    $changed = $this->payments->closeActive([$attemptId], $now);
                } elseif ($result === null || $result->outcome === CreateResult::UNKNOWN) {
                    $changed = $this->payments->markUnknown($attemptId, $now);
                } elseif ($result->outcome === CreateResult::REJECTED) {
                    $changed = $this->payments->markFailed($attemptId, $now);
                } else {
                    ['ciphertext' => $ciphertext, 'keyId' => $keyId] = $this->tokenVault->encrypt($result->redirectUrl);
                    $changed = $this->payments->markPending($attemptId, $ciphertext, $keyId, $result->gatewayTransactionId, $now);
                    $redirectUrl = $result->redirectUrl;
                }
                if ($changed !== 1) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không ghi được create result dưới khóa.');
                }
                $attempt = $this->payments->findById($attemptId);
            }

            return [
                'outcome' => $attempt['status'],
                'paymentCode' => (string) $attempt['public_code'],
                'redirectUrl' => $redirectUrl,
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
     * Ném exception thì rollback; trả exception làm giá trị thì commit trước khi ném
     * (giữ hợp đồng transaction từ M2a/M2b). applyVerified M2c không còn deferred_review mới.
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
