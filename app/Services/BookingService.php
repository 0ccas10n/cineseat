<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\SeatHold;
use App\Models\Showtime;
use App\Models\ShowtimeSeat;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PDOException;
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

    private readonly Booking $bookings;
    private readonly BookingItem $items;
    private readonly SeatHold $holds;
    private readonly Showtime $showtimes;
    private readonly ShowtimeSeat $seats;
    private readonly User $users;
    private readonly HoldExpiry $holdExpiry;
    private readonly BookingExpiry $bookingExpiry;
    /** Ghi trước execute(): lỗi có thể xảy ra sau khi server đã nhận lệnh. */
    private bool $writesAttempted = false;

    public function __construct(private readonly Database $database)
    {
        $this->bookings = new Booking($database);
        $this->items = new BookingItem($database);
        $this->holds = new SeatHold($database);
        $this->showtimes = new Showtime($database);
        $this->seats = new ShowtimeSeat($database);
        $this->users = new User($database);
        $this->holdExpiry = new HoldExpiry($database);
        $this->bookingExpiry = new BookingExpiry($database);
    }

    /**
     * @return array{outcome:string,code:string,status:string,expiresAt:string,subtotalVnd:int,
     *               discountVnd:int,totalVnd:int,items:list<array{seatCode:string,seatType:string,priceVnd:int}>,
     *               serverNow:string}
     */
    public function createFromHold(int $sessionId, int $userId, string $holdCode): array
    {
        if ($sessionId <= 0 || $userId <= 0) {
            throw new InvalidArgumentException('sessionId và userId phải dương.');
        }
        $pre = preg_match(self::PUBLIC_CODE_PATTERN, $holdCode) === 1
            ? $this->holds->findByPublicCode($holdCode)
            : null;
        if ($pre === null || (int) $pre['session_id'] !== $sessionId) {
            throw $this->notFound();
        }
        $user = $this->users->findById($userId);
        if ($user === null) {
            throw BookingException::of(BookingException::LOGIN_REQUIRED, 'Cần đăng nhập để tạo đơn.');
        }
        $showtimeId = (int) $pre['showtime_id'];
        $context = ['session_id' => $sessionId, 'user_id' => $userId, 'showtime_id' => $showtimeId];

        return $this->transaction($context, function () use ($sessionId, $userId, $holdCode, $user, $showtimeId): array|BookingException {
            [$showtime, $now] = $this->lockOnSaleShowtime($showtimeId);
            $this->writesAttempted = true;
            try {
                $this->holdExpiry->expireDue($showtimeId, $now);
            } catch (HoldException $e) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Thu hồi hold không nhất quán.', $e->context(), $e);
            }
            $this->bookingExpiry->expireDue($showtimeId, $now);
            $hold = $this->holds->lockByPublicCode($holdCode);
            if ($hold === null || (int) $hold['session_id'] !== $sessionId || (int) $hold['showtime_id'] !== $showtimeId) {
                throw $this->notFound();
            }
            $holdId = (int) $hold['id'];
            if ($hold['status'] === 'consumed') {
                $booking = $this->bookings->lockByHoldId($holdId);
                if ($booking === null) {
                    throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Hold consumed không có booking.');
                }
                if ((int) $booking['session_id'] !== $sessionId || (int) $booking['user_id'] !== $userId) {
                    throw $this->notFound();
                }
                return $this->view($booking, $now, self::EXISTING);
            }
            if ($hold['status'] === 'expired') {
                // Trả exception để transaction commit phần thu hồi trước khi báo hết hạn.
                return BookingException::of(BookingException::HOLD_EXPIRED, 'Hold đã hết hạn.');
            }
            if ($hold['status'] !== 'active') {
                throw BookingException::of(BookingException::HOLD_NOT_ACTIVE, 'Hold không còn active.');
            }

            $rows = $this->seats->lockHeldDetailsByHold($showtimeId, $holdId);
            if ($rows === []) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Hold active không có ghế held.');
            }
            $subtotal = array_sum(array_column($rows, 'price_vnd'));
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
                'customerName' => $user['full_name'],
                'customerEmail' => $user['email'],
                'customerPhone' => $user['phone'],
                'subtotalVnd' => $subtotal,
                'expiresAt' => $expiresAt,
                'now' => $now,
            ];
            $this->writesAttempted = true;
            $bookingId = $this->bookings->insertPending($row);
            $count = count($rows);
            if ($this->items->insertMany($bookingId, $showtimeId, $rows, $now) !== $count) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không ghi đủ booking items.');
            }
            $seatIds = array_column($rows, 'seat_id');
            if ($this->seats->markPendingPayment($showtimeId, $seatIds, $holdId, $bookingId, $expiresAt, $now) !== $count) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không chuyển đủ ghế sang pending_payment.');
            }
            if ($this->holds->markStatus($holdId, 'active', 'consumed', $now) !== 1) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không chuyển được hold sang consumed.');
            }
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
     * @return array{code:string,status:string,expiresAt:string,subtotalVnd:int,discountVnd:int,totalVnd:int,
     *               items:list<array{seatCode:string,seatType:string,priceVnd:int}>,serverNow:string}
     */
    public function current(int $userId, string $bookingCode): array
    {
        $booking = $this->ownedBooking($userId, $bookingCode);
        $now = (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        // Trạng thái hiệu lực chỉ phục vụ đọc; thu hồi allocation thuộc transaction create/cancel.
        if ($booking['status'] === 'pending_payment' && (string) $booking['expires_at'] <= $now) {
            $booking['status'] = 'expired';
        }
        return $this->view($booking, $now);
    }

    /** @return array{outcome:string,code:string,status:string} */
    public function cancelPending(int $userId, string $bookingCode): array
    {
        $pre = $this->ownedBooking($userId, $bookingCode);
        $showtimeId = (int) $pre['showtime_id'];
        $context = ['user_id' => $userId, 'showtime_id' => $showtimeId];

        return $this->transaction($context, function () use ($userId, $bookingCode, $showtimeId): array|BookingException {
            // Khách vẫn phải hủy được sau khi đóng bán: chỉ khóa suất, không kiểm đang bán.
            if ($this->showtimes->lockById($showtimeId) === null) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Không tìm thấy suất của booking.');
            }
            $now = (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            $this->writesAttempted = true;
            try {
                $this->holdExpiry->expireDue($showtimeId, $now);
            } catch (HoldException $e) {
                throw BookingException::of(BookingException::INCONSISTENT_STATE, 'Thu hồi hold không nhất quán.', $e->context(), $e);
            }
            $this->bookingExpiry->expireDue($showtimeId, $now);
            $booking = $this->bookings->lockByPublicCode($bookingCode);
            if ($booking === null || (int) $booking['user_id'] !== $userId) {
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
            $seatIds = $this->seats->lockByBooking($showtimeId, $bookingId);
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
            if ($this->showtimes->lockById($showtimeId) === null) {
                return 0;
            }
            $now = (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            $this->writesAttempted = true;
            return $this->bookingExpiry->expireDue($showtimeId, $now);
        });
    }

    /** DB now dạng `Y-m-d H:i:s.u` UTC, để caller ngoài service (CLI) chọn ứng viên cùng đồng hồ. */
    public function serverNow(): string
    {
        return (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
    }

    /** @return array<string,mixed> */
    private function ownedBooking(int $userId, string $bookingCode): array
    {
        $booking = $userId > 0 && preg_match(self::PUBLIC_CODE_PATTERN, $bookingCode) === 1
            ? $this->bookings->findByPublicCode($bookingCode)
            : null;
        if ($booking === null || (int) $booking['user_id'] !== $userId) {
            throw BookingException::of(BookingException::BOOKING_NOT_FOUND, 'Không tìm thấy booking.');
        }
        return $booking;
    }

    /** @return array{0:array<string,mixed>,1:string} */
    private function lockOnSaleShowtime(int $showtimeId): array
    {
        $showtime = $this->showtimes->lockById($showtimeId);
        $now = (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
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
     * @param array<string,mixed> $booking
     * @return array{code:string,status:string,expiresAt:string,subtotalVnd:int,discountVnd:int,totalVnd:int,
     *               items:list<array{seatCode:string,seatType:string,priceVnd:int}>,serverNow:string,outcome?:string}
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
            'items' => $this->items->findByBooking((int) $booking['id']),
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
        $pdo = $this->database->pdo();
        if ($pdo->inTransaction()) {
            throw BookingException::of(BookingException::CALLER_TRANSACTION, 'BookingService phải sở hữu transaction.', $context);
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
        if ($result instanceof BookingException) {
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
    private function rollbackOrReport(PDO $pdo, Throwable $original, array $context): void
    {
        try {
            if ($pdo->rollBack() !== true) {
                throw new PDOException('PDO::rollBack() returned false.');
            }
        } catch (Throwable $rollbackFailure) {
            throw BookingException::of(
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
    }

    private function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
