<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\OwnedTransaction;
use App\Database\TransactionCleanupFailed;
use App\Support\PhoneNumber;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;
use PDO;
use Throwable;

/** Mutex suất bảo vệ chuyển allocation từ hold sang booking trong một transaction. */
final class BookingService
{
    public const PAYMENT_SECONDS = 600;
    public const CREATED = 'created';
    public const EXISTING = 'existing';
    public const CANCELLED = 'cancelled';
    public const ALREADY_CLOSED = 'already_closed';

    private const SQL_DATETIME = 'Y-m-d H:i:s.u';
    private const PUBLIC_CODE_PATTERN = '/\A[0-9a-f]{48}\z/D';
    private const MAX_CONCESSION_LINES = 10;
    private const EMAIL_PATTERN_MAX = 254;

    private readonly BookingQueries $bookings;
    private readonly SeatAllocationQueries $seats;
    private readonly HoldExpiry $holdExpiry;
    private readonly BookingExpiry $bookingExpiry;
    /** Ghi trước execute(): lỗi có thể xảy ra sau khi server đã nhận lệnh. */
    private bool $writesAttempted = false;

    public function __construct(private readonly Connection $connection)
    {
        $this->bookings = new BookingQueries($connection);
        $this->seats = new SeatAllocationQueries($connection);
        $this->holdExpiry = new HoldExpiry($connection);
        $this->bookingExpiry = new BookingExpiry($connection);
    }

    /**
     * @param array<string,mixed> $contact
     * @param list<array<string,mixed>> $concessions
     * @return array{outcome:string,code:string,status:string,expiresAt:string,subtotalVnd:int,
     *               discountVnd:int,totalVnd:int,items:list<array{seatCode:string,seatType:string,priceVnd:int}>,
     *               concessions:list<array{name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}>,
     *               serverNow:string}
     */
    public function createFromHold(
        int $sessionId,
        ?int $userId,
        string $holdCode,
        array $contact = [],
        array $concessions = [],
        ?IdempotencyClaim $claim = null
    ): array {
        if ($sessionId <= 0 || ($userId !== null && $userId <= 0)) {
            throw new InvalidArgumentException('sessionId và userId phải dương.');
        }
        $pre = preg_match(self::PUBLIC_CODE_PATTERN, $holdCode) === 1
            ? OwnedTransaction::read(fn (): ?array => $this->seats->findHold($holdCode))
            : null;
        if ($pre === null || (int) $pre['session_id'] !== $sessionId) {
            throw $this->notFound();
        }
        $user = null;
        if ($userId !== null) {
            $user = OwnedTransaction::read(fn (): ?array => $this->bookings->findContactDefaults($userId));
            if ($user === null) {
                throw BookingException::of(BookingException::LOGIN_REQUIRED, 'Cần đăng nhập để tạo đơn.');
            }
        }
        $resolvedContact = $this->resolveContact($contact, $user);
        $normalizedConcessions = $this->validateConcessionsShape($concessions);
        $showtimeId = (int) $pre['showtime_id'];
        $context = ['session_id' => $sessionId, 'user_id' => $userId, 'showtime_id' => $showtimeId];

        return $this->transaction($context, function () use (
            $sessionId,
            $userId,
            $holdCode,
            $resolvedContact,
            $normalizedConcessions,
            $showtimeId,
            $claim
        ): array|BookingException {
            [$showtime, $now] = $this->lockOnSaleShowtime($showtimeId);
            $this->writesAttempted = true;
            try {
                $this->holdExpiry->expireDue($showtimeId, $now);
            } catch (HoldException $e) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Thu hồi hold không nhất quán.', $e->context(), $e);
            }
            $this->bookingExpiry->expireDue($showtimeId, $now);
            $hold = $this->seats->lockHold($holdCode);
            if ($hold === null || (int) $hold['session_id'] !== $sessionId || (int) $hold['showtime_id'] !== $showtimeId) {
                throw $this->notFound();
            }
            $holdId = (int) $hold['id'];
            if ($hold['status'] === 'consumed') {
                $booking = $this->bookings->lockByHold($holdId);
                if ($booking === null) {
                    throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Hold consumed không có booking.');
                }
                if (!BookingAccessPolicy::canAccess($booking, $userId, $sessionId)) {
                    throw $this->notFound();
                }
                $this->completeClaim($claim, (int) $booking['id'], self::EXISTING);
                return $this->view($booking, $now, self::EXISTING);
            }
            if ($hold['status'] === 'expired') {
                // Trả exception để transaction commit phần thu hồi trước khi báo hết hạn.
                return BookingException::of(BookingException::HOLD_EXPIRED, 'Hold đã hết hạn.');
            }
            if ($hold['status'] !== 'active') {
                throw BookingException::of(BookingException::HOLD_NOT_ACTIVE, 'Hold không còn active.');
            }

            $rows = $this->seats->lockHeldSeatDetails($showtimeId, $holdId);
            if ($rows === []) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Hold active không có ghế held.');
            }
            $concessionRows = $this->lockAndPriceConcessions($normalizedConcessions);
            $seatSubtotal = array_sum(array_column($rows, 'price_vnd'));
            $concessionSubtotal = array_sum(array_column($concessionRows, 'lineTotalVnd'));
            $subtotal = $seatSubtotal + $concessionSubtotal;
            $expiresAt = min(
                $this->utc($now)->modify('+' . self::PAYMENT_SECONDS . ' seconds')->format(self::SQL_DATETIME),
                (string) $hold['hard_expires_at'],
                (string) $showtime['sales_close_at']
            );
            $row = [
                'publicCode' => bin2hex(random_bytes(24)),
                'userId' => $userId,
                'sessionId' => $sessionId,
                'showtimeId' => $showtimeId,
                'holdId' => $holdId,
                'customerName' => $resolvedContact['name'],
                'customerEmail' => $resolvedContact['email'],
                'customerPhone' => $resolvedContact['phone'],
                'subtotalVnd' => $subtotal,
                'expiresAt' => $expiresAt,
                'now' => $now,
            ];
            $this->writesAttempted = true;
            $bookingId = $this->bookings->insertPending($row);
            $count = count($rows);
            if ($this->bookings->insertItems($bookingId, $showtimeId, $rows, $now) !== $count) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không ghi đủ booking items.');
            }
            if ($concessionRows !== [] && $this->bookings->insertConcessions($bookingId, $concessionRows, $now) !== count($concessionRows)) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không ghi đủ booking concessions.');
            }
            $seatIds = array_column($rows, 'seat_id');
            if ($this->seats->markPendingPayment($showtimeId, $seatIds, $holdId, $bookingId, $expiresAt, $now) !== $count) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không chuyển đủ ghế sang pending_payment.');
            }
            if ($this->seats->markHold($holdId, 'active', 'consumed', $now) !== 1) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không chuyển được hold sang consumed.');
            }
            $this->completeClaim($claim, $bookingId, self::CREATED);
            return $this->view([
                'id' => $bookingId,
                'public_code' => $row['publicCode'],
                'status' => 'pending_payment',
                'expires_at' => $expiresAt,
                'subtotal_vnd' => $subtotal,
                'discount_vnd' => 0,
                'total_vnd' => $subtotal,
            ], $now, self::CREATED);
        });
    }

    /**
     * Dựng lại kết quả của request idempotency đã hoàn tất từ trạng thái HIỆN TẠI của booking
     * (khuôn `HoldService::replay`, F1a D5). Không khóa, không transaction.
     *
     * @return array{outcome:string,code:string,status:string,expiresAt:string,subtotalVnd:int,
     *               discountVnd:int,totalVnd:int,items:list<array{seatCode:string,seatType:string,priceVnd:int}>,
     *               concessions:list<array{name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}>,
     *               serverNow:string}
     */
    public function replay(?int $userId, int $sessionId, int $bookingId, int $httpStatus): array
    {
        $outcome = match ($httpStatus) {
            201 => self::CREATED,
            200 => self::EXISTING,
            default => throw new LogicException("Replay booking không hỗ trợ http_status {$httpStatus}."),
        };
        $booking = OwnedTransaction::read(fn (): ?array => $this->bookings->find($bookingId));
        if ($booking === null || !BookingAccessPolicy::canAccess($booking, $userId, $sessionId)) {
            throw BookingException::of(
                BookingException::INCONSISTENT_STATE,
                "Key idempotency trỏ tới booking {$bookingId} không thuộc session {$sessionId}."
            );
        }
        $now = $this->serverNow();
        // Trạng thái hiệu lực như current(): retry sau expires_at không được báo lại pending_payment.
        if ($booking['status'] === 'pending_payment' && (string) $booking['expires_at'] <= $now) {
            $booking['status'] = 'expired';
        }
        return OwnedTransaction::read(fn (): array => $this->view($booking, $now, $outcome));
    }

    /** Câu ghi cuối của create khi có claim: hoàn tất key trong cùng transaction (khóa key sau mọi khóa nghiệp vụ). */
    private function completeClaim(?IdempotencyClaim $claim, int $bookingId, string $outcome): void
    {
        if ($claim === null) {
            return;
        }
        $this->writesAttempted = true;
        // Cùng connection với service ⇒ completion nằm trong cùng commit với đơn.
        (new IdempotencyService($this->connection))->complete(
            $this->connection,
            (int) $claim->id,
            (string) $claim->leaseToken,
            'booking',
            $bookingId,
            $outcome === self::CREATED ? 201 : 200
        );
    }

    /**
     * @return array{code:string,status:string,expiresAt:string,subtotalVnd:int,discountVnd:int,totalVnd:int,
     *               items:list<array{seatCode:string,seatType:string,priceVnd:int}>,
     *               concessions:list<array{name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}>,serverNow:string}
     */
    public function current(?int $userId, int $sessionId, string $bookingCode): array
    {
        $booking = $this->ownedBooking($userId, $sessionId, $bookingCode);
        $now = $this->serverNow();
        // Trạng thái hiệu lực chỉ phục vụ đọc; thu hồi allocation thuộc transaction create/cancel.
        if ($booking['status'] === 'pending_payment' && (string) $booking['expires_at'] <= $now) {
            $booking['status'] = 'expired';
        }
        return OwnedTransaction::read(fn (): array => $this->view($booking, $now));
    }

    /** @return array{outcome:string,code:string,status:string} */
    public function cancelPending(?int $userId, int $sessionId, string $bookingCode): array
    {
        $pre = $this->ownedBooking($userId, $sessionId, $bookingCode);
        $showtimeId = (int) $pre['showtime_id'];
        $context = ['user_id' => $userId, 'session_id' => $sessionId, 'showtime_id' => $showtimeId];

        return $this->transaction($context, function () use ($userId, $sessionId, $bookingCode, $showtimeId): array|BookingException {
            // Khách vẫn phải hủy được sau khi đóng bán: chỉ khóa suất, không kiểm đang bán.
            if ($this->seats->lockShowtime($showtimeId) === null) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không tìm thấy suất của booking.');
            }
            $now = $this->seats->dbNow();
            $this->writesAttempted = true;
            try {
                $this->holdExpiry->expireDue($showtimeId, $now);
            } catch (HoldException $e) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Thu hồi hold không nhất quán.', $e->context(), $e);
            }
            $this->bookingExpiry->expireDue($showtimeId, $now);
            $booking = $this->bookings->lockByCode($bookingCode);
            if ($booking === null || !BookingAccessPolicy::canAccess($booking, $userId, $sessionId)) {
                throw BookingException::of(BookingException::BOOKING_NOT_FOUND, 'Không tìm thấy booking.');
            }
            if ((int) $booking['showtime_id'] !== $showtimeId) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Suất của booking đã thay đổi.');
            }
            if ($booking['status'] === 'cancelled') {
                return ['outcome' => self::ALREADY_CLOSED, 'code' => $bookingCode, 'status' => 'cancelled'];
            }
            if ($booking['status'] === 'expired') {
                // Giữ phần thu hồi đã làm dù thao tác hủy trả lỗi hết hạn.
                return BookingException::of(BookingException::BOOKING_EXPIRED, 'Booking đã hết hạn.');
            }
            if ($booking['status'] === 'confirmed') {
                throw BookingException::of(BookingException::BOOKING_NOT_CANCELLABLE, 'Booking đã xác nhận không thể hủy.');
            }
            if ($booking['status'] !== 'pending_payment') {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Trạng thái booking không hợp lệ.');
            }
            $bookingId = (int) $booking['id'];
            $activeIds = [];
            foreach ($this->bookings->lockAttempts([$bookingId]) as $attempt) {
                if (in_array($attempt['status'], ['creating', 'pending', 'unknown'], true)) {
                    $activeIds[] = $attempt['id'];
                }
            }
            if ($this->bookings->closeAttempts($activeIds, $now) !== count($activeIds)) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không đóng đủ attempt khi hủy đơn.');
            }
            $seatIds = $this->seats->lockSeatIdsOfBooking($showtimeId, $bookingId);
            if ($seatIds === [] || $this->seats->releasePending($showtimeId, $seatIds, $bookingId, $now) !== count($seatIds)) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không thả đủ ghế khi hủy booking.');
            }
            if ($this->bookings->markStatus($bookingId, 'pending_payment', 'cancelled', $now) !== 1) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không chuyển được booking sang cancelled.');
            }
            return ['outcome' => self::CANCELLED, 'code' => $bookingCode, 'status' => 'cancelled'];
        });
    }

    /** Dọn đơn pending_payment tới hạn của một suất, không cần request nào (CLI/scheduler). */
    public function expireDueBookings(int $showtimeId): int
    {
        if ($showtimeId <= 0) {
            throw new InvalidArgumentException('showtimeId phải dương.');
        }

        return $this->transaction(['showtime_id' => $showtimeId], function () use ($showtimeId): int {
            if ($this->seats->lockShowtime($showtimeId) === null) {
                return 0;
            }
            $now = $this->seats->dbNow();
            $this->writesAttempted = true;
            return $this->bookingExpiry->expireDue($showtimeId, $now);
        });
    }

    /** DB now dạng `Y-m-d H:i:s.u` UTC, để caller ngoài service (CLI) chọn ứng viên cùng đồng hồ. */
    public function serverNow(): string
    {
        return OwnedTransaction::read(fn (): string => $this->seats->dbNow());
    }

    /** @return array<string,mixed> */
    private function ownedBooking(?int $userId, int $sessionId, string $bookingCode): array
    {
        $booking = $sessionId > 0 && preg_match(self::PUBLIC_CODE_PATTERN, $bookingCode) === 1
            ? OwnedTransaction::read(fn (): ?array => $this->bookings->findByCode($bookingCode))
            : null;
        if ($booking === null || !BookingAccessPolicy::canAccess($booking, $userId, $sessionId)) {
            throw BookingException::of(BookingException::BOOKING_NOT_FOUND, 'Không tìm thấy booking.');
        }
        return $booking;
    }

    /** @return array{0:array<string,mixed>,1:string} */
    private function lockOnSaleShowtime(int $showtimeId): array
    {
        $showtime = $this->seats->lockShowtime($showtimeId);
        $now = $this->seats->dbNow();
        if (
            $showtime === null || $showtime['status'] !== 'open'
            || $showtime['sales_open_at'] === null || $showtime['sales_close_at'] === null
            || (string) $showtime['sales_open_at'] > $now || (string) $showtime['sales_close_at'] <= $now
            || (string) $showtime['starts_at'] <= $now
        ) {
            throw BookingException::of(BookingException::SHOWTIME_NOT_ON_SALE, 'Suất không đang mở bán.');
        }
        return [$showtime, $now];
    }

    private function notFound(): BookingException
    {
        return BookingException::of(BookingException::HOLD_NOT_FOUND, 'Không tìm thấy hold.');
    }

    /**
     * `name`/`email` thiếu (khóa vắng hoặc `null`) lấy mặc định từ `$user` (user đăng nhập);
     * gửi chuỗi rỗng KHÔNG lấy mặc định — bị validate format từ chối ngay (còn `$user === null`
     * tức guest thì không có mặc định, thiếu là lỗi). `phone` nullable nên chuỗi rỗng coi như
     * "không gửi" (khóa vắng, `null` hoặc `''` đều lấy mặc định) để tránh ghi đè số điện thoại
     * thật trong profile bằng chuỗi rỗng khi form gửi field trống. Validate format trước khi mở transaction.
     *
     * @param array<string,mixed> $contact
     * @param array<string,mixed>|null $user
     * @return array{name:string,email:string,phone:?string}
     */
    private function resolveContact(array $contact, ?array $user): array
    {
        $name = $contact['name'] ?? $user['full_name'] ?? null;
        $email = $contact['email'] ?? $user['email'] ?? null;
        $phoneProvided = array_key_exists('phone', $contact) && $contact['phone'] !== null && $contact['phone'] !== '';
        $phone = $phoneProvided ? $contact['phone'] : ($user['phone'] ?? null);

        if (!is_string($name) || mb_strlen(trim($name)) < 1 || mb_strlen(trim($name)) > 150) {
            throw BookingException::of(BookingException::INVALID_BOOKING, 'Tên liên hệ phải 1-150 ký tự.', ['field' => 'name']);
        }
        if (
            !is_string($email) || strlen($email) > self::EMAIL_PATTERN_MAX
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw BookingException::of(BookingException::INVALID_BOOKING, 'Email liên hệ không hợp lệ.', ['field' => 'email']);
        }
        // Chỉ kiểm định dạng số khách vừa nhập: SĐT cũ trong hồ sơ (trước QA-02) không được chặn đặt vé.
        if (
            $phone !== null
            && (!is_string($phone) || strlen($phone) > 20 || ($phoneProvided && !PhoneNumber::isValid($phone)))
        ) {
            throw BookingException::of(
                BookingException::INVALID_BOOKING,
                'Số điện thoại không hợp lệ (ví dụ 0901234567).',
                ['field' => 'phone']
            );
        }

        return ['name' => trim($name), 'email' => $email, 'phone' => $phone];
    }

    /**
     * Shape/range/trùng — thuần, không chạm DB; tồn tại + is_active kiểm dưới khóa
     * trong transaction (`lockAndPriceConcessions`).
     *
     * @param list<array<string,mixed>> $concessions
     * @return list<array{concessionId:int,quantity:int}>
     */
    private function validateConcessionsShape(array $concessions): array
    {
        if (count($concessions) > self::MAX_CONCESSION_LINES) {
            throw BookingException::of(
                BookingException::INVALID_BOOKING,
                'Tối đa ' . self::MAX_CONCESSION_LINES . ' dòng đồ ăn.',
                ['field' => 'concessions']
            );
        }
        $seen = [];
        $normalized = [];
        foreach ($concessions as $line) {
            if (
                !is_array($line) || !isset($line['concession_id'], $line['quantity'])
                || !is_int($line['concession_id']) || $line['concession_id'] <= 0
            ) {
                throw BookingException::of(BookingException::INVALID_BOOKING, 'Dòng đồ ăn không hợp lệ.', ['field' => 'concessions']);
            }
            $quantity = $line['quantity'];
            if (!is_int($quantity) || $quantity < 1 || $quantity > 20) {
                throw BookingException::of(BookingException::INVALID_BOOKING, 'Số lượng đồ ăn phải 1-20.', ['field' => 'quantity']);
            }
            $concessionId = $line['concession_id'];
            if (isset($seen[$concessionId])) {
                throw BookingException::of(BookingException::INVALID_BOOKING, 'Trùng concession_id.', ['field' => 'concession_id']);
            }
            $seen[$concessionId] = true;
            $normalized[] = ['concessionId' => $concessionId, 'quantity' => $quantity];
        }
        return $normalized;
    }

    /**
     * Khóa `FOR SHARE` dưới transaction; id thiếu hoặc ngừng bán ⇒ throw (rollback toàn bộ,
     * kể cả phần thu hồi đã làm trong cùng lượt — D7 M1b).
     *
     * @param list<array{concessionId:int,quantity:int}> $normalized
     * @return list<array{concessionId:int,sku:string,name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}>
     */
    private function lockAndPriceConcessions(array $normalized): array
    {
        if ($normalized === []) {
            return [];
        }
        $ids = array_column($normalized, 'concessionId');
        $locked = [];
        foreach ($this->bookings->lockConcessions($ids) as $row) {
            $locked[$row['id']] = $row;
        }
        $priced = [];
        foreach ($normalized as $line) {
            $row = $locked[$line['concessionId']] ?? null;
            if ($row === null || !$row['isActive']) {
                throw BookingException::of(
                    BookingException::INVALID_BOOKING,
                    'Đồ ăn không tồn tại hoặc đã ngừng bán.',
                    ['field' => 'concession_id']
                );
            }
            $priced[] = [
                'concessionId' => $row['id'],
                'sku' => $row['sku'],
                'name' => $row['name'],
                'quantity' => $line['quantity'],
                'unitPriceVnd' => $row['priceVnd'],
                'lineTotalVnd' => $line['quantity'] * $row['priceVnd'],
            ];
        }
        return $priced;
    }

    /**
     * @param array<string,mixed> $booking
     * @return array{code:string,status:string,expiresAt:string,subtotalVnd:int,discountVnd:int,totalVnd:int,
     *               items:list<array{seatCode:string,seatType:string,priceVnd:int}>,
     *               concessions:list<array{name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}>,
     *               serverNow:string,outcome?:string}
     */
    private function view(array $booking, string $now, ?string $outcome = null): array
    {
        $view = [
            'code' => (string) $booking['public_code'],
            'status' => (string) $booking['status'],
            'expiresAt' => (string) $booking['expires_at'],
            'subtotalVnd' => (int) $booking['subtotal_vnd'],
            'discountVnd' => (int) $booking['discount_vnd'],
            'totalVnd' => (int) $booking['total_vnd'],
            'items' => $this->bookings->itemsOf((int) $booking['id']),
            'concessions' => $this->bookings->concessionsOf((int) $booking['id']),
            'serverNow' => $now,
        ];
        if ($outcome !== null) {
            $view['outcome'] = $outcome;
        }
        return $view;
    }

    /**
     * Ném exception thì rollback; trả exception thì commit phần thu hồi rồi mới ném.
     *
     * @template T
     * @param array<string,mixed> $context
     * @param callable():(T|BookingException) $work
     * @return T
     */
    private function transaction(array $context, callable $work): mixed
    {
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw BookingException::of(BookingException::CALLER_TRANSACTION, 'BookingService phải sở hữu transaction.', $context);
        }
        $this->writesAttempted = false;
        try {
            $pdo = OwnedTransaction::begin($this->connection);
        } catch (TransactionCleanupFailed $cleanup) {
            throw $this->rollbackFailed($context, $cleanup->original, $cleanup->getPrevious() ?? $cleanup);
        }
        try {
            $result = $work();
        } catch (Throwable $e) {
            $e = OwnedTransaction::driverError($e);
            try {
                OwnedTransaction::rollBack($this->connection, $pdo);
            } catch (Throwable $rollbackFailure) {
                throw $this->rollbackFailed($context, $e, $rollbackFailure);
            }
            throw $e;
        }
        $this->commitOrReport($pdo, $context);
        if ($result instanceof BookingException) {
            throw $result;
        }
        return $result;
    }

    /** @param array<string,mixed> $context */
    private function commitOrReport(PDO $pdo, array $context): void
    {
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable $commitFailure) {
            $writes = $this->writesAttempted;
            throw BookingException::of(
                $writes ? BookingException::COMMIT_OUTCOME_UNKNOWN : BookingException::TRANSACTION_CLOSE_FAILED,
                $writes
                    ? 'Commit booking không xác nhận được; KHÔNG retry hoặc dùng lại connection để phân giải.'
                    : 'Không đóng được transaction chỉ đọc; KHÔNG dùng lại connection này.',
                $context + ['has_writes' => $writes, 'commit_error' => $commitFailure->getMessage()],
                $commitFailure
            );
        }
    }

    /** @param array<string,mixed> $context */
    private function rollbackFailed(array $context, Throwable $original, Throwable $rollbackFailure): BookingException
    {
        return BookingException::of(
            BookingException::ROLLBACK_FAILED,
            'Rollback booking thất bại; loại bỏ connection và kiểm tra bằng connection khác.',
            $context + [
                'writes_attempted' => $this->writesAttempted,
                'rollback_error' => $rollbackFailure->getMessage(),
                'original_error' => $original->getMessage(),
            ],
            $rollbackFailure,
            $original
        );
    }

    private function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
