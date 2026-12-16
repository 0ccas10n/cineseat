<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\GeneratesMerchantRef;
use App\Contracts\Payment\PacesQueries;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\RecordsCreateMetadata;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\Payment\InvalidSignature;
use App\Contracts\PaymentGateway;
use App\Database\OwnedTransaction;
use App\Database\TransactionCleanupFailed;
use App\Services\BookingAccessPolicy;
use App\Services\Audit\AuditActor;
use App\Services\Audit\AuditLogger;
use App\Services\BookingQueries;
use App\Services\Crypto\TokenVault;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyService;
use App\Services\SeatAllocationQueries;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use PDO;
use JsonException;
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

    private readonly BookingQueries $bookings;
    private readonly PaymentQueries $payments;
    private readonly PaymentRecordQueries $records;
    private readonly SeatAllocationQueries $seats;
    private readonly TicketIssuer $ticketIssuer;
    private readonly BookingAccessTokenIssuer $accessTokenIssuer;
    private readonly BookingMailQueue $bookingMail;
    /** Ghi trước execute(): lỗi có thể xảy ra sau khi server đã nhận lệnh. */
    private bool $writesAttempted = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly PaymentGatewayRegistry $registry,
        private readonly TokenVault $tokenVault
    ) {
        $this->bookings = new BookingQueries($connection);
        $this->payments = new PaymentQueries($connection);
        $this->records = new PaymentRecordQueries($connection);
        $this->seats = new SeatAllocationQueries($connection);
        $this->ticketIssuer = new TicketIssuer($connection, $tokenVault);
        $this->accessTokenIssuer = new BookingAccessTokenIssuer($connection, $tokenVault);
        $this->bookingMail = new BookingMailQueue($connection);
    }

    /**
     * @return array{outcome:string, paymentCode:string, redirectUrl:?string, status:string}
     */
    public function startAttempt(
        string $bookingCode,
        string $provider,
        ?int $userId,
        int $sessionId,
        ?IdempotencyClaim $claim = null,
        ?string $clientIp = null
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

        [$attemptId, $bookingId, $merchantRef, $amountVnd, $createdAt, $expiresAt]
            = $this->createAttempt($bookingCode, $provider, $userId, $sessionId, $claim);

        $gateway = $this->registry->forProvider($provider);
        $result = $this->callGatewayOutsideTransaction($gateway, new PaymentRequest(
            $bookingId,
            $merchantRef,
            $amountVnd,
            "Thanh toán đơn {$merchantRef}",
            $bookingCode,
            $createdAt,
            $expiresAt,
            $clientIp
        ));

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
        $attempt = OwnedTransaction::read(fn (): ?array => $this->payments->replaySnapshot($attemptId));
        if ($attempt === null || !BookingAccessPolicy::canAccess($attempt, $userId, $sessionId)) {
            throw $this->notFound();
        }
        return [
            'outcome' => $attempt['status'], 'paymentCode' => $attempt['public_code'],
            'redirectUrl' => $this->openLink($attempt)['url'] ?? null, 'status' => $attempt['status'],
        ];
    }

    /**
     * Link và thông tin chuyển khoản của lượt đang chờ trả của đơn, cho trang chờ tự hiện QR. Null khi khách không
     * sở hữu đơn hoặc lượt không còn được trả (cùng điều kiện với replay).
     *
     * @return array{url:string, transfer:?array<string,mixed>}|null
     */
    public function openPaymentLink(?int $userId, int $sessionId, string $bookingCode): ?array
    {
        $attempt = OwnedTransaction::read(fn (): ?array => $this->payments->activeSnapshot($bookingCode));
        if ($attempt === null || !BookingAccessPolicy::canAccess($attempt, $userId, $sessionId)) {
            return null;
        }

        return $this->openLink($attempt);
    }

    /**
     * @param array<string,mixed> $attempt dòng từ `replaySnapshot`/`activeSnapshot`
     * @return array{url:string, transfer:?array<string,mixed>}|null
     */
    private function openLink(array $attempt): ?array
    {
        // Còn khoản thu chưa xác định trên đơn thì không đưa khách sang cổng nữa.
        if (!($attempt['status'] === 'pending' && $attempt['booking_status'] === 'pending_payment' && !$attempt['unresolved_review']
            && $attempt['booking_expires_at'] > $attempt['server_now'] && $attempt['sales_close_at'] > $attempt['server_now']
            && ($attempt['gateway_expires_at'] === null || $attempt['gateway_expires_at'] > $attempt['server_now'])
            && $attempt['payment_url_ciphertext'] !== null && $this->registry->serves($attempt))) {
            return null;
        }
        $plain = $this->tokenVault->decrypt($attempt['payment_url_ciphertext'], $attempt['encryption_key_id']);
        // Lượt có thông tin chuyển khoản lưu JSON; lượt cũ chỉ lưu URL.
        $decoded = str_starts_with($plain, '{') ? json_decode($plain, true, 4) : null;
        if (is_array($decoded) && is_string($decoded['url'] ?? null)) {
            return ['url' => $decoded['url'], 'transfer' => is_array($decoded['transfer'] ?? null) ? $decoded['transfer'] : null];
        }

        return ['url' => $plain, 'transfer' => null];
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
                    || $this->connection->transactionLevel() !== 0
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
        $preAttempt = OwnedTransaction::read(fn (): ?array => $notification instanceof QueryResult
            ? $this->payments->find((int) $queryAttemptId)
            : $this->payments->findByMerchantRef($provider, $merchantAccountCode, $notification->merchantRef));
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
        $preBooking = OwnedTransaction::read(fn (): ?array => $this->bookings->find($bookingId));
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
            $pdo = $this->connection->getPdo();
            $previousWait = null;
            try {
                if ($notification instanceof QueryResult) {
                    // Query đã tốn I/O: tranh khóa thì hoãn theo lease, không chờ thêm ngoài budget run.
                    $previousWait = (int) $pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
                    $pdo->exec('SET SESSION innodb_lock_wait_timeout=0');
                }
                $showtime = $this->seats->lockShowtime($showtimeId);
                $now = $this->seats->dbNow();
                $booking = $this->bookings->lockById($bookingId);
                $attempt = null;
                foreach ($this->payments->lockByBooking($bookingId) as $lockedAttempt) {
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
                $notificationId = $this->records->insertNotification([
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
                $existing = $this->records->lockNotification($provider, $notification->eventKey);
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

            $outcome = $this->branchAndApply($notification, $notificationId, $booking, $attempt, $showtime, $now);
            if ($notification->outcome !== VerifiedNotification::IGNORED) {
                $this->settleAfterNotification($attemptId, $notification->outcome, $now);
            }

            return $outcome;
        });
    }

    /** @param array<string,mixed> $attempt */
    private function leaseLive(array $attempt, string $now): bool
    {
        return $attempt['reconcile_locked_until'] !== null
            && $this->utc((string) $attempt['reconcile_locked_until']) > $this->utc($now);
    }

    /**
     * Dừng hỏi cổng, chờ người đối soát. Đang có query thì không đụng: query đó (hoặc lượt sau, nếu nó không ghi
     * được kết quả) thấy review còn mở và tự chuyển.
     */
    private function sendToManualReview(int $attemptId, string $now): void
    {
        if ($this->leaseLive($this->payments->find($attemptId), $now)) {
            return;
        }
        if ($this->payments->setReconciliation($attemptId, 'manual_review', null, $now) !== 1) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không chuyển được attempt sang đối soát tay.');
        }
    }

    /**
     * Thông báo đã chốt kết quả thì thôi hỏi cổng ngay trong cùng transaction: còn review chưa xong ⇒ chờ người đối
     * soát; đã thu hoặc thất bại chắc chắn ⇒ `settled`. Lượt đang được hỏi (lease còn hạn) thì để đường query
     * tự chốt: xóa lease sẽ bỏ mất kết quả đã thu tiền mà query sắp mang về.
     */
    private function settleAfterNotification(int $attemptId, string $observed, string $now): void
    {
        $current = $this->payments->find($attemptId);
        if ($this->leaseLive($current, $now)) {
            return;
        }
        if ($this->records->hasUnresolvedReview($attemptId)) {
            $state = 'manual_review';
        } elseif ($current['reconciliation_state'] !== 'manual_review'
            && ($current['status'] === 'succeeded' || $observed === VerifiedNotification::FAILED)) {
            $state = 'settled';
        } else {
            return;
        }
        if ($current['reconciliation_state'] === $state && $current['next_reconcile_at'] === null
            && $current['reconcile_locked_by'] === null) {
            // Không đổi gì: giữ nguyên `version`.
            return;
        }
        if ($this->payments->setReconciliation($attemptId, $state, null, $now) !== 1) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không chốt được trạng thái đối soát.');
        }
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
        if ($this->records->hasDeferredReview($id)) {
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
        $safe = ['status' => $query->status, 'captured_amount_vnd' => $query->capturedAmountVnd]
            + $this->queryEvidence($query->rawSafe);
        $identity = ['query', $attempt['provider'], $attempt['merchant_account_code'],
            $attempt['merchant_ref'], $query->status, $query->capturedAmountVnd, $query->gatewayTransactionId];
        $mismatch = $query->observedAmountVnd !== null && $query->observedAmountVnd !== (int) $attempt['amount_vnd'];
        if ($mismatch) {
            $identity[] = $query->observedAmountVnd;
        }
        $evidence = $this->queryEvidence($query->rawSafe);
        if ($query->status !== 'captured' && $evidence !== []) {
            // Mã cổng khác nhau là bằng chứng đối soát khác nhau, phải lưu cả hai. Đã thu thì định danh theo tiền.
            $identity[] = $evidence;
        }
        $key = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR), true);
        // Kết quả có hệ quả: đã thu, thất bại, nghi ngờ, hoặc bất kỳ kết quả nào báo sai số tiền.
        $decisive = in_array($query->status, ['captured', 'failed', 'suspect'], true) || $mismatch;
        $existing = $this->records->lockNotification((string) $attempt['provider'], $key);
        $outcome = $ignored;
        if ($transportFailure) {
            $outcome = $ignored;
        } elseif ($existing === null) {
            $notificationId = $this->records->insertNotification([
                'provider' => $attempt['provider'], 'eventKey' => $key, 'merchantRef' => $attempt['merchant_ref'],
                'transactionId' => $id, 'source' => 'query',
                'observedAmountVnd' => $query->capturedAmountVnd ?? $query->observedAmountVnd,
                // `not_found`, `unknown` không đổi được tiền nên adapter không đòi chữ ký cho chúng.
                'signatureValid' => !in_array($query->status, ['not_found', 'unknown'], true),
                'payloadHash' => hash('sha256', json_encode($safe, JSON_THROW_ON_ERROR), true),
                'safePayload' => json_encode($safe, JSON_THROW_ON_ERROR), 'now' => $now,
            ]);
            if ($decisive) {
                // Trạng thái query trùng giá trị `VerifiedNotification`; `pending` chỉ tới đây khi lệch tiền.
                $normalized = new VerifiedNotification((string) $attempt['merchant_ref'], $query->gatewayTransactionId,
                    $query->capturedAmountVnd ?? $query->observedAmountVnd ?? 0, $query->status, $key,
                    $query->providerPaidAt, $safe);
                $outcome = $this->branchAndApply($normalized, $notificationId, $booking, $attempt, $showtime, $now);
            } else {
                if ($this->records->markNotificationProcessed($notificationId, ApplyOutcome::IGNORED, $now) !== 1) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không ghi được audit query.');
                }
            }
        } else {
            if ((int) $existing['transaction_id'] !== $id) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Query dedupe không thuộc attempt.');
            }
            $outcome = $decisive
                ? new ApplyOutcome(ApplyOutcome::REPLAYED, (string) $booking['public_code'], $id) : $ignored;
        }
        // Lệch tiền thì giữ nguyên trạng thái lượt như đường IPN, kể cả lượt còn `creating`.
        if ($attempt['status'] === 'creating' && !$mismatch) {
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
        $current = $this->payments->find($id);
        $unresolved = $this->records->hasUnresolvedReview($id);
        // Query lỗi hay chưa ngã ngũ (đang chờ, không thấy, bị coi là trùng) chưa mang về kết luận nào: review mở
        // chưa đủ để thôi hỏi (mốc 24 giờ vẫn chốt).
        $retry = !$decisive && $unresolved && $current['reconciliation_state'] === 'pending';
        $state = match (true) {
            $retry => 'pending',
            $current['reconciliation_state'] === 'manual_review' || $unresolved => 'manual_review',
            $current['status'] === 'succeeded' || $query->status === 'failed' => 'settled',
            default => 'pending',
        };
        // Mốc 24 giờ chỉ chốt sau một lượt đã hỏi cổng: hết budget không được dừng đối soát một khoản có thể đã thu.
        if ($state === 'pending' && $queryAttempted
            && $this->utc((string) $current['created_at'])->modify('+24 hours') <= $this->utc($now)) {
            $this->recordReview($id, ApplyOutcome::UNKNOWN_OUTCOME, $now, 'reconcile_horizon');
            $state = 'manual_review';
        }
        // U1 có thể đã kết thúc lease trong cùng transaction sau khi kiểm owner ở trên.
        if ($current['reconcile_locked_by'] === $owner) {
            // Chưa kịp hỏi (hết budget) thì thử lại sớm, kể cả với cổng hỏi thưa.
            $delay = $queryAttempted ? $this->requeryDelaySeconds((string) $attempt['provider']) : 30;
            $next = $state === 'pending' ? $this->utc($now)->modify('+' . $delay . ' seconds')->format('Y-m-d H:i:s.u') : null;
            if ($this->payments->finishReconcile($id, $owner, $state, $next, $now) !== 1) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không kết thúc được lease query.');
            }
        } elseif ($current['reconciliation_state'] !== 'manual_review') {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Lease query thay đổi trong pipeline.');
        }
        return $outcome;
    }

    private function requeryDelaySeconds(string $provider): int
    {
        $gateway = $this->registry->forProvider($provider);

        return $gateway instanceof PacesQueries ? $gateway->requeryDelaySeconds() : 30;
    }

    /** Cổng hỏi thưa: lần đầu chờ khách kịp trả, thay vì tốn một lượt hỏi ngay sau khi tạo. */
    private function scheduleFirstQuery(int $attemptId, string $provider, string $now): void
    {
        $gateway = $this->registry->forProvider($provider);
        if ($gateway instanceof PacesQueries) {
            $this->payments->scheduleFirstQuery($attemptId, $gateway->firstQueryDelaySeconds(), $now);
        }
    }

    /**
     * Mã của cổng cần cho người đối soát; mọi field khác của adapter không được lưu.
     * @param array<string,mixed> $rawSafe
     * @return array<string,string>
     */
    private function queryEvidence(array $rawSafe): array
    {
        $allowed = [
            'vnp_ResponseCode' => '/\A[0-9]{1,15}\z/D',
            'vnp_TransactionStatus' => '/\A[0-9]{1,15}\z/D',
            'vnp_TransactionType' => '/\A[0-9]{1,15}\z/D',
            'vnp_TransactionNo' => '/\A[0-9]{1,15}\z/D',
            'payos_code' => '/\A[0-9]{1,4}\z/D',
            'payos_status' => '/\A[A-Z_]{1,20}\z/D',
        ];

        return array_filter(
            array_intersect_key($rawSafe, $allowed),
            static fn (mixed $value, string $key): bool => is_string($value) && preg_match($allowed[$key], $value) === 1,
            ARRAY_FILTER_USE_BOTH
        );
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
        // "Chưa thanh toán" không phải bằng chứng gì, kể cả về số tiền.
        if ($notification->outcome === VerifiedNotification::IGNORED) {
            $this->records->markNotificationProcessed($notificationId, ApplyOutcome::IGNORED, $now);
            return new ApplyOutcome(ApplyOutcome::IGNORED, (string) $booking['public_code'], $attemptId);
        }
        // Kết quả không thu tiền mà sai số tiền thì không dùng để đổi trạng thái. Query thất bại không mang số tiền.
        if ($notification->outcome !== VerifiedNotification::CAPTURED && $notification->amountVnd > 0
            && $notification->amountVnd !== (int) $attempt['amount_vnd']) {
            return $this->holdForReview(
                $notificationId,
                $booking,
                $attemptId,
                ApplyOutcome::AMOUNT_MISMATCH,
                'amount_mismatch_without_capture',
                $now,
                // Lượt đã thu mà lại báo không thu là tín hiệu mâu thuẫn (D11): không mở lại review tiền, có
                // thể đã hoàn đủ và đóng. Phản hồi cho cổng vẫn là lệch tiền.
                $attempt['status'] === 'succeeded' ? ApplyOutcome::UNKNOWN_OUTCOME : null
            );
        }
        // Cổng báo có thể đã trừ tiền: giữ đơn, ghế và attempt (còn mở thì vẫn chặn lượt mới), chờ người đối soát.
        if ($notification->outcome === VerifiedNotification::SUSPECT) {
            return $this->holdForReview(
                $notificationId,
                $booking,
                $attemptId,
                ApplyOutcome::UNKNOWN_OUTCOME,
                'provider_suspect',
                $now
            );
        }
        if ($notification->outcome === VerifiedNotification::FAILED && $attemptOpen) {
            if ($this->payments->markFailedByNotification($attemptId, $now) !== 1) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không ghi được failed.');
            }
            $this->records->markNotificationProcessed($notificationId, 'failed_by_gateway', $now);
            return new ApplyOutcome(ApplyOutcome::FAILED, (string) $booking['public_code'], $attemptId);
        }
        // Mã này đã được ghi thu tay cho lượt khác: ghi tiếp ở đây thì một khoản tiền thành hai yêu cầu hoàn.
        // shortcut: hai suất khóa riêng nên ghi tay và thông báo đến đúng cùng lúc vẫn lọt (cần unique index).
        if ($notification->outcome === VerifiedNotification::CAPTURED && $notification->gatewayTransactionId !== null
            && $this->records->gatewayIdRecordedByHandElsewhere($attempt, $notification->gatewayTransactionId)) {
            return $this->holdForReview($notificationId, $booking, $attemptId, ApplyOutcome::UNKNOWN_OUTCOME,
                'gateway_transaction_reused', $now);
        }
        if (
            $notification->outcome === VerifiedNotification::CAPTURED && $attempt['status'] === 'succeeded'
            && $notification->amountVnd === (int) $attempt['captured_amount_vnd']
            && ($notification->gatewayTransactionId === null || $attempt['gateway_transaction_id'] === null
                || $notification->gatewayTransactionId === $attempt['gateway_transaction_id'])
        ) {
            // Chỉ lượt ghi tay: lượt cổng tự báo thu giữ nguyên luật replay cũ.
            if ($notification->gatewayTransactionId !== null && $attempt['gateway_transaction_id'] === null
                && $this->records->isRecordedByHand($attemptId)) {
                try {
                    $this->payments->adoptGatewayTransactionId($attemptId, $notification->gatewayTransactionId, $now);
                } catch (PDOException $e) {
                    if (!$this->isGatewayTransactionReuse($e)) {
                        throw $e;
                    }
                    // Mã đã thuộc lượt khác: không phải cùng một khoản tiền.
                    return $this->holdForReview($notificationId, $booking, $attemptId, ApplyOutcome::UNKNOWN_OUTCOME,
                        'gateway_transaction_reuse', $now);
                }
            }
            $this->records->markNotificationProcessed($notificationId, 'replayed', $now);
            return new ApplyOutcome(ApplyOutcome::REPLAYED, (string) $booking['public_code'], $attemptId);
        }
        if ($notification->outcome === VerifiedNotification::CAPTURED && $attempt['status'] === 'succeeded') {
            $reviewId = $this->recordReview($attemptId, ApplyOutcome::UNKNOWN_OUTCOME, $now);
            $this->records->markNotificationProcessed($notificationId, ApplyOutcome::UNKNOWN_OUTCOME, $now);
            return new ApplyOutcome(ApplyOutcome::UNKNOWN_OUTCOME, (string) $booking['public_code'], $attemptId, $reviewId);
        }
        if ($notification->outcome === VerifiedNotification::FAILED && in_array($attempt['status'], ['succeeded', 'failed', 'expired'], true)) {
            $this->records->markNotificationProcessed($notificationId, ApplyOutcome::IGNORED, $now);
            return new ApplyOutcome(ApplyOutcome::IGNORED, (string) $booking['public_code'], $attemptId);
        }
        if ($notification->outcome !== VerifiedNotification::CAPTURED) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Outcome/trạng thái attempt chưa hỗ trợ.');
        }

        // Bước 1: luôn ghi tiền thật trước khi phân loại theo booking; mọi bước chung một tx.
        try {
            $changed = $attemptOpen
                ? $this->payments->markSucceeded($attemptId, $notification->amountVnd, $notification->gatewayTransactionId, $notification->providerPaidAt, $now)
                : $this->payments->markSucceededFromTerminal($attemptId, $notification->amountVnd, $notification->gatewayTransactionId, $notification->providerPaidAt, $now);
        } catch (PDOException $e) {
            if (!$this->isGatewayTransactionReuse($e)) {
                throw $e;
            }
            // Lỗi trùng khóa chỉ hủy câu lệnh: vẫn commit audit, không ghi cùng một giao dịch cổng lần hai.
            return $this->holdForReview(
                $notificationId,
                $booking,
                $attemptId,
                ApplyOutcome::UNKNOWN_OUTCOME,
                'gateway_transaction_reused',
                $now
            );
        }
        if ($changed !== 1) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không ghi nhận được capture.');
        }
        // Tiền đã ghi cho incoming; local close cửa sổ còn lại trước khi đụng allocation.
        $activeIds = [];
        foreach ($this->payments->lockByBooking((int) $booking['id']) as $other) {
            if (in_array($other['status'], ['creating', 'pending', 'unknown'], true)) {
                $activeIds[] = (int) $other['id'];
            }
        }
        if ($this->bookings->closeAttempts($activeIds, $now) !== count($activeIds)) {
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

    /** @param array<string,mixed> $booking */
    private function holdForReview(
        int $notificationId,
        array $booking,
        int $attemptId,
        string $reason,
        string $notes,
        string $now,
        ?string $reviewReason = null
    ): ApplyOutcome {
        $reviewId = $this->recordReview($attemptId, $reviewReason ?? $reason, $now, $notes);
        $this->sendToManualReview($attemptId, $now);
        $this->records->markNotificationProcessed($notificationId, $reason, $now);

        return new ApplyOutcome($reason, (string) $booking['public_code'], $attemptId, $reviewId);
    }

    /** Đóng đơn và chỉ thả allocation còn thuộc đúng đơn dưới khóa showtime/booking. */
    private function closePendingBookingAndReleaseSeats(array $booking, string $toStatus, string $now): void
    {
        $showtimeId = (int) $booking['showtime_id'];
        $bookingId = (int) $booking['id'];
        $seatIds = $this->seats->lockSeatIdsOfBooking($showtimeId, $bookingId);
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
        $refund = $this->records->lockRefundByReview($reviewId);
        $refundId = $refund === null
            ? (new RefundService($this->connection))->requestCompensation(
                (int) $attempt['id'], $reviewId, $notification->amountVnd,
                (string) $attempt['provider'], (string) $attempt['merchant_account_code'], $reason . ': capture compensation', $now
            )
            : (int) $refund['id'];
        $this->records->markNotificationProcessed($notificationId, $reason, $now);
        return new ApplyOutcome($reason, (string) $booking['public_code'], (int) $attempt['id'], $reviewId, $refundId);
    }

    private function recordReview(int $attemptId, string $reason, string $now, ?string $notes = null): int
    {
        try {
            return $this->records->insertReview(['transactionId' => $attemptId, 'reason' => $reason, 'notes' => $notes ?? $reason, 'now' => $now]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062 || !str_contains($e->getMessage(), 'uq_payment_reviews_tx_reason')) {
                throw $e;
            }
            $existing = $this->records->lockReview($attemptId, $reason);
            if ($existing === null) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Review trùng nhưng không đọc lại được.');
            }
            if ($existing['status'] === 'resolved') {
                $this->reopenReview($existing, $now);
            }
            return (int) $existing['id'];
        }
    }

    /**
     * Bằng chứng mới cho một review đã đóng: mở lại để nó chặn thu tiếp, không gắn lặng vào dòng đã đóng.
     * Chạy trong transaction đang giữ khóa attempt.
     *
     * @param array<string,mixed> $review
     */
    private function reopenReview(array $review, string $now): void
    {
        $reviewId = (int) $review['id'];
        if ($this->records->reopenReview($reviewId, $now) !== 1) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không mở lại được review.');
        }
        (new AuditLogger(PaymentReviewResolver::AUDIT_FIELDS))->record(
            $this->connection->getPdo(),
            new AuditActor('system', null, null, null),
            'payment_review.reopened',
            'payment_review',
            $reviewId,
            array_intersect_key($review, array_flip(PaymentReviewResolver::AUDIT_FIELDS['payment_review'])),
            ['status' => 'open']
        );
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

        $seatIds = $this->seats->lockSeatIdsOfBooking($showtimeId, $bookingId);
        // U1: kiểm dưới khóa trước mutation confirm; giữ tiền thật khi allocation lệch.
        $itemSeatIds = array_column($this->records->bookingItemSeats($bookingId), 'seatId');
        if ($seatIds === [] || $itemSeatIds !== $seatIds) {
            $this->closePendingBookingAndReleaseSeats($booking, 'cancelled', $now);
            $reviewId = $this->recordReview($attemptId, ApplyOutcome::UNKNOWN_OUTCOME, $now, 'allocation_integrity');
            $this->sendToManualReview($attemptId, $now);
            $this->records->markNotificationProcessed($notificationId, ApplyOutcome::UNKNOWN_OUTCOME, $now);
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

        $this->queueConfirmationMail($bookingId, [
            'bookingCode' => (string) $booking['public_code'],
            'tickets' => $tickets,
            'accessToken' => $accessToken,
        ]);

        $this->records->markNotificationProcessed($notificationId, 'confirmed', $now);

        return new ApplyOutcome(ApplyOutcome::CONFIRMED, (string) $booking['public_code'], $attemptId);
    }

    /**
     * Đẩy email xác nhận trong CÙNG transaction với confirm; payload chứa raw token nên chỉ rời service ở dạng
     * mã hóa.
     *
     * @param array<string,mixed> $payload
     */
    private function queueConfirmationMail(int $bookingId, array $payload): void
    {
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không encode được payload email xác nhận.', [], $e);
        }
        ['ciphertext' => $ciphertext, 'keyId' => $keyId] = $this->tokenVault->encrypt($json);
        $this->bookingMail->push($bookingId, $ciphertext, $keyId);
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
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw PaymentException::of(PaymentException::CALLER_TRANSACTION, 'PaymentService phải sở hữu transaction.');
        }
        $context = ['provider' => $provider];
        $this->writesAttempted = true;
        $pdo = $this->begin($context);
        try {
            $now = $this->seats->dbNow();
            $notificationId = $this->records->insertNotification([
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
            $this->records->markNotificationProcessed($notificationId, 'transaction_not_found', $now);
        } catch (Throwable $e) {
            $e = OwnedTransaction::driverError($e);
            $this->rollbackOrReport($pdo, $e, $context);
            if (!$e instanceof PDOException || !$this->isProviderEventDuplicate($e)) {
                throw $e;
            }

            // Đã ghi từ lần gọi trước (replay của chính ca "không khớp") — không cần ghi lại.
            return;
        }
        $this->commitOrReport($pdo, $context);
    }

    private function isGatewayTransactionReuse(PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062
            && str_contains($e->getMessage(), 'uq_payment_transactions_provider_gateway_tx');
    }

    private function isProviderEventDuplicate(PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062
            && str_contains($e->getMessage(), 'uq_payment_notifications_provider_event');
    }

    /** @return array{0:int,1:int,2:string,3:int,4:string,5:string} attemptId, bookingId, merchantRef, amountVnd, giờ tạo, hạn đơn */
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

            // Lượt đã đóng nhưng đang được hỏi (lease còn hạn) có thể sắp báo đã thu: chưa mở link thứ hai.
            foreach ($this->payments->lockByBooking($bookingId) as $previous) {
                if ($this->leaseLive($previous, $now)) {
                    throw PaymentException::of(
                        PaymentException::ATTEMPT_IN_PROGRESS,
                        'Booking có một lượt thanh toán đang được đối soát.'
                    );
                }
            }

            if ($this->payments->lockActiveByBooking($bookingId) !== null) {
                throw PaymentException::of(
                    PaymentException::ATTEMPT_IN_PROGRESS,
                    'Booking đã có một attempt thanh toán đang xử lý.'
                );
            }

            // Lượt đã đóng vẫn có thể đã trừ tiền: chờ đối soát xong mới được thu lượt khác.
            if ($this->records->hasUnresolvedCaptureReview($bookingId)) {
                throw PaymentException::of(
                    PaymentException::ATTEMPT_IN_PROGRESS,
                    'Booking còn khoản thu chưa xác định, chờ đối soát.'
                );
            }

            $this->writesAttempted = true;
            $gatewayConfig = $this->registry->forProvider($provider);
            $merchantRef = $gatewayConfig instanceof GeneratesMerchantRef
                ? $gatewayConfig->newMerchantRef()
                : bin2hex(random_bytes(24));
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
                    // Ghi trước khi gọi cổng: IPN tới sớm hay tiến trình chết vẫn còn dữ liệu đối soát.
                ] + ($gatewayConfig instanceof RecordsCreateMetadata
                    ? $gatewayConfig->createMetadata($now, (string) $booking['expires_at'])
                    : []));
            } catch (PDOException $e) {
                // Lớp chặn cuối dưới DB (UQ active_booking_id) — pre-check trên đã khóa booking
                // nên đường này chỉ tới nếu có bug/đường ghi khác bỏ qua khóa; dịch thành lỗi
                // nghiệp vụ rõ ràng, không để lộ 23000/1062 trần.
                if ($this->isActiveBookingUniqueViolation($e)) {
                    throw PaymentException::of(
                        PaymentException::ATTEMPT_IN_PROGRESS,
                        'Booking đã có một attempt thanh toán đang xử lý.',
                        [],
                        OwnedTransaction::driverError($e)
                    );
                }
                throw $e;
            }

            if ($claim !== null) {
                (new IdempotencyService($this->connection))->complete(
                    $this->connection,
                    (int) $claim->id,
                    (string) $claim->leaseToken,
                    'payment_transaction',
                    $attemptId,
                    201
                );
            }

            return [
                $attemptId,
                $bookingId,
                $merchantRef,
                (int) $booking['total_vnd'],
                $now,
                (string) $booking['expires_at'],
            ];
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
        $pre = $this->bookings->findByCode($bookingCode);
        if ($pre === null) {
            throw $this->notFound();
        }
        // Khóa showtime để giữ đúng thứ tự chuẩn (database-design.md dòng 128) và là chốt
        // tuần tự hóa THẬT giữa hai lần gọi cùng booking (xem test race) — KHÔNG gọi
        // lockOnSaleShowtime()-equivalent: một booking pending_payment chỉ tồn tại khi suất
        // đã publish (không còn draft nên không bị hủy — xem ShowtimeCanceller), và cửa sổ
        // bán đã được chốt vào booking.expires_at từ lúc tạo đơn (≤ sales_close_at); không có
        // gì mới để re-validate ở đây.
        $this->seats->lockShowtime((int) $pre['showtime_id']);
        $now = $this->seats->dbNow();

        $booking = $this->bookings->lockByCode($bookingCode);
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
    private function callGatewayOutsideTransaction(PaymentGateway $gateway, PaymentRequest $request): ?CreateResult
    {
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw PaymentException::of(
                PaymentException::INCONSISTENT_STATE,
                'Gọi gateway khi transaction DB còn mở — vi phạm thiết kế, không được xảy ra.'
            );
        }
        try {
            return $gateway->createPayment($request);
        } catch (Throwable) {
            // Không biết gateway đã nhận yêu cầu chưa ⇒ coi như unknown, không giả định rejected.
            return null;
        }
    }

    /** @return array{outcome:string, paymentCode:string, redirectUrl:?string, status:string} */
    private function applyCreateResult(int $attemptId, ?CreateResult $result): array
    {
        $preBooking = OwnedTransaction::read(function () use ($attemptId): ?array {
            $preAttempt = $this->payments->find($attemptId);

            return $preAttempt === null ? null : $this->bookings->find((int) $preAttempt['booking_id']);
        });
        if ($preBooking === null) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không tìm thấy booking của attempt vừa tạo.');
        }
        $bookingId = (int) $preBooking['id'];
        $showtimeId = (int) $preBooking['showtime_id'];
        $context = ['attempt_id' => $attemptId];

        return $this->transaction($context, function () use ($attemptId, $result, $bookingId, $showtimeId): array {
            $showtime = $this->seats->lockShowtime($showtimeId);
            $now = $this->seats->dbNow();
            $booking = $this->bookings->lockById($bookingId);
            $attempt = null;
            foreach ($this->payments->lockByBooking($bookingId) as $lockedAttempt) {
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
                    $changed = $this->bookings->closeAttempts([$attemptId], $now);
                } elseif ($result === null || $result->outcome === CreateResult::UNKNOWN) {
                    $changed = $this->payments->markUnknown($attemptId, $now);
                } elseif ($result->outcome === CreateResult::REJECTED) {
                    $changed = $this->payments->markFailed($attemptId, $now);
                } else {
                    ['ciphertext' => $ciphertext, 'keyId' => $keyId] = $this->tokenVault->encrypt($result->transfer === null
                        ? $result->redirectUrl
                        : json_encode(['url' => $result->redirectUrl, 'transfer' => $result->transfer], JSON_THROW_ON_ERROR));
                    $changed = $this->payments->markPending($attemptId, $ciphertext, $keyId, $result->gatewayTransactionId, $now);
                    // Như nhánh replay: URL quá hạn gửi cho cổng, hoặc đơn còn khoản thu chưa xác định, thì không trả.
                    if (!$this->records->hasUnresolvedCaptureReview($bookingId) && ($attempt['gateway_expires_at'] === null
                        || $this->utc((string) $attempt['gateway_expires_at']) > $this->utc($now))) {
                        $redirectUrl = $result->redirectUrl;
                    }
                }
                if ($changed !== 1) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không ghi được create result dưới khóa.');
                }
                $this->scheduleFirstQuery($attemptId, (string) $attempt['provider'], $now);
                $attempt = $this->payments->find($attemptId);
            }
            if ($result?->outcome === CreateResult::REJECTED) {
                $this->settleRejected($attemptId, $now);
            }

            return [
                'outcome' => $attempt['status'],
                'paymentCode' => (string) $attempt['public_code'],
                'redirectUrl' => $redirectUrl,
                'status' => (string) $attempt['status'],
            ];
        });
    }

    /**
     * Cổng nói không tạo giao dịch: không có gì để hỏi (và mã trùng có thể là giao dịch của đơn khác), kể cả khi
     * job hết hạn đã đóng lượt trước. Không đụng lượt đang được hỏi, đã có tiền hoặc còn review.
     */
    private function settleRejected(int $attemptId, string $now): void
    {
        $current = $this->payments->find($attemptId);
        if (!in_array($current['status'], ['failed', 'expired'], true) || $current['reconciliation_state'] !== 'pending'
            || $this->leaseLive($current, $now) || $this->records->hasUnresolvedReview($attemptId)) {
            return;
        }
        $this->writesAttempted = true;
        if ($this->payments->setReconciliation($attemptId, 'settled', null, $now) !== 1) {
            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không chốt được lượt bị từ chối.');
        }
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
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw PaymentException::of(PaymentException::CALLER_TRANSACTION, 'PaymentService phải sở hữu transaction.', $context);
        }
        $this->writesAttempted = false;
        $pdo = $this->begin($context);
        try {
            $result = $work();
        } catch (Throwable $e) {
            $e = OwnedTransaction::driverError($e);
            $this->rollbackOrReport($pdo, $e, $context);
            throw $e;
        }
        $this->commitOrReport($pdo, $context);
        if ($result instanceof PaymentException) {
            throw $result;
        }
        return $result;
    }

    /** @param array<string,mixed> $context */
    private function begin(array $context): PDO
    {
        try {
            return OwnedTransaction::begin($this->connection);
        } catch (TransactionCleanupFailed $cleanup) {
            throw $this->rollbackFailed($context, $cleanup->original, $cleanup->getPrevious() ?? $cleanup);
        }
    }

    /** @param array<string,mixed> $context */
    private function commitOrReport(PDO $pdo, array $context): void
    {
        try {
            OwnedTransaction::commit($this->connection, $pdo);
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

    /**
     * Đưa connection về level 0 sau lỗi. Không còn gì để rollback (DB đã tự rollback, PDO đã đổi) không
     * phải lỗi: connection đã bị bỏ và lần dùng sau nối lại.
     *
     * @param array<string,mixed> $context
     */
    private function rollbackOrReport(PDO $pdo, Throwable $original, array $context): void
    {
        try {
            OwnedTransaction::rollBack($this->connection, $pdo);
        } catch (Throwable $rollbackFailure) {
            throw $this->rollbackFailed($context, $original, $rollbackFailure);
        }
        // Sau gói lỗi 1213, PDO MySQL có thể vẫn báo còn transaction dù DB đã rollback: bỏ hẳn kết nối đó,
        // dù còn retry hay không (Q-P8-3).
        if ($original instanceof PDOException && (int) ($original->errorInfo[1] ?? 0) === 1213) {
            $this->connection->disconnect();
        }
    }

    /** @param array<string,mixed> $context */
    private function rollbackFailed(array $context, Throwable $original, Throwable $rollbackFailure): PaymentException
    {
        return PaymentException::of(
            PaymentException::ROLLBACK_FAILED,
            'Rollback payment thất bại; loại bỏ connection và kiểm tra bằng connection khác.',
            $context + ['writes_attempted' => $this->writesAttempted, 'rollback_error' => $rollbackFailure->getMessage()],
            $rollbackFailure,
            $original
        );
    }
}
