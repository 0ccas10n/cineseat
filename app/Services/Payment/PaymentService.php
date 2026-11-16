<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\PaymentGateway;
use App\Core\Database;
use App\Models\Booking;
use App\Models\PaymentTransaction;
use App\Models\Showtime;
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
 * Tạo attempt thanh toán từ một booking `pending_payment` (M2a, `startAttempt`).
 *
 * Hai tx ngắn + một lời gọi gateway NGOÀI transaction (database-design.md dòng 128: khóa
 * showtime → booking → payment attempt). `applyVerified` (xác nhận IPN) là M2b, chưa có ở
 * class này.
 */
final class PaymentService
{
    /** D2 roadmap (03/11/2026): còn < 120 giây tới hạn thì không mở cổng thanh toán mới. */
    private const MIN_SECONDS_REMAINING = 120;

    private readonly Booking $bookings;
    private readonly PaymentTransaction $payments;
    private readonly Showtime $showtimes;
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
     * Ném exception thì rollback; trả exception thì commit phần thu hồi rồi mới ném (khuôn
     * BookingService::transaction — không dùng ở đây vì PaymentService chưa có nhánh
     * "commit trước khi báo lỗi", nhưng giữ cùng cấu trúc report lỗi commit/rollback).
     *
     * @template T
     * @param array<string,mixed> $context
     * @param callable():T $work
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
