<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\SeatHold;
use App\Models\Showtime;
use App\Models\ShowtimeSeat;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * Giữ ghế thật cho một session trên một suất (bước 6 `docs/integration-plan.md`).
 *
 * Mỗi thao tác là một transaction khóa theo thứ tự chuẩn: hàng `showtimes` (mutex
 * suất) → `seat_holds` → `showtime_seats` theo `seat_id` tăng dần. Mốc thời gian là
 * `UTC_TIMESTAMP(6)` đọc SAU khi khóa suất; hold tới hạn được thu hồi ngay trong
 * transaction (HoldExpiry) nên không phụ thuộc cron.
 *
 * Owner là `user_sessions.id` do caller lấy từ session server — không bao giờ từ
 * request body. Thời hạn theo D2 (`docs/architecture.md`): giữ 5 phút, trần 15 phút,
 * cả hai không vượt `sales_close_at`; tối đa 8 ghế; không gia hạn.
 */
final class HoldService
{
    public const HOLD_SECONDS = 300;
    public const HARD_SECONDS = 900;
    public const MAX_SEATS = 8;

    public const CREATED = 'created';
    public const EXISTING = 'existing';

    private const SQL_DATETIME = 'Y-m-d H:i:s.u';

    private readonly SeatHold $holds;
    private readonly Showtime $showtimes;
    private readonly ShowtimeSeat $seats;
    private readonly HoldExpiry $expiry;

    /** Đặt true ngay TRƯỚC mỗi lệnh ghi: execute() có thể đã gửi lệnh rồi mới ném lỗi. */
    private bool $writesAttempted = false;

    public function __construct(private readonly Database $database)
    {
        $this->holds = new SeatHold($database);
        $this->showtimes = new Showtime($database);
        $this->seats = new ShowtimeSeat($database);
        $this->expiry = new HoldExpiry($database);
    }

    /**
     * Giữ tập ghế cho session. Gửi lại đúng tập ghế của hold đang active trả lại
     * chính hold đó (`existing`, không gia hạn); tập khác ⇒ ACTIVE_HOLD_EXISTS.
     *
     * @param array<mixed> $seatIds
     * @return array{publicCode:string,showtimeId:int,seatIds:list<int>,status:string,
     *               expiresAt:string,hardExpiresAt:string,serverNow:string,outcome:string}
     */
    public function create(int $sessionId, int $showtimeId, array $seatIds): array
    {
        $this->assertPositive($sessionId, 'sessionId');
        $this->assertPositive($showtimeId, 'showtimeId');
        $seatIds = $this->normalizeSeatIds($seatIds);
        $context = ['session_id' => $sessionId, 'showtime_id' => $showtimeId];

        return $this->transaction($context, function () use ($sessionId, $showtimeId, $seatIds): array {
            [$showtime, $now] = $this->lockOnSaleShowtime($showtimeId);
            $this->expireDue($showtimeId, $now);

            $active = $this->holds->lockActiveBySessionShowtime($sessionId, $showtimeId);
            if ($active !== null) {
                $heldSeatIds = $this->seats->lockByHold($showtimeId, (int) $active['id']);
                if ($heldSeatIds !== $seatIds) {
                    throw HoldException::of(
                        HoldException::ACTIVE_HOLD_EXISTS,
                        "Session {$sessionId} đã có hold active trên suất {$showtimeId}.",
                        ['public_code' => (string) $active['public_code'], 'seat_ids' => $heldSeatIds]
                    );
                }
                return $this->view($active, $heldSeatIds, $now, self::EXISTING);
            }

            $this->assertSeatsAvailable($showtimeId, $seatIds);

            $nowAt = $this->utc($now);
            $salesClose = $this->utc((string) $showtime['sales_close_at']);
            $hardExpiresAt = min($nowAt->modify('+' . self::HARD_SECONDS . ' seconds'), $salesClose);
            $expiresAt = min($nowAt->modify('+' . self::HOLD_SECONDS . ' seconds'), $hardExpiresAt);
            $row = [
                'publicCode' => bin2hex(random_bytes(24)),
                'sessionId' => $sessionId,
                'showtimeId' => $showtimeId,
                'expiresAt' => $expiresAt->format(self::SQL_DATETIME),
                'hardExpiresAt' => $hardExpiresAt->format(self::SQL_DATETIME),
                'now' => $now,
            ];

            $this->writesAttempted = true;
            $holdId = $this->holds->insertActive($row);
            $assigned = $this->seats->assignHeld($showtimeId, $seatIds, $holdId, $row['expiresAt'], $now);
            if ($assigned !== count($seatIds)) {
                throw HoldException::of(
                    HoldException::INCONSISTENT_STATE,
                    "Chỉ gán được {$assigned}/" . count($seatIds) . ' ghế dù đã khóa và kiểm available.',
                    ['seat_ids' => $seatIds]
                );
            }

            return $this->view([
                'public_code' => $row['publicCode'],
                'showtime_id' => $showtimeId,
                'status' => 'active',
                'expires_at' => $row['expiresAt'],
                'hard_expires_at' => $row['hardExpiresAt'],
            ], $seatIds, $now, self::CREATED);
        });
    }

    /**
     * Khóa suất, đọc DB now sau khóa, kiểm suất đang bán.
     *
     * @return array{0:array<string,mixed>,1:string}
     */
    private function lockOnSaleShowtime(int $showtimeId): array
    {
        $showtime = $this->showtimes->lockById($showtimeId);
        $now = $this->dbNow();

        $onSale = $showtime !== null
            && $showtime['status'] === 'open'
            && $showtime['sales_open_at'] !== null
            && $showtime['sales_close_at'] !== null
            // Cùng định dạng DATETIME(6) nên so chuỗi đúng thứ tự thời gian.
            && (string) $showtime['sales_open_at'] <= $now
            && (string) $showtime['sales_close_at'] > $now
            && (string) $showtime['starts_at'] > $now;
        if (!$onSale) {
            throw HoldException::of(
                HoldException::SHOWTIME_NOT_ON_SALE,
                "Suất {$showtimeId} không tồn tại hoặc không trong thời gian bán.",
                ['showtime_id' => $showtimeId, 'status' => $showtime['status'] ?? null]
            );
        }

        return [$showtime, $now];
    }

    private function expireDue(int $showtimeId, string $now): void
    {
        // Ghi trước khi biết có hold tới hạn hay không: coi như đã thử ghi để phân loại lỗi commit đúng.
        $this->writesAttempted = true;
        $this->expiry->expireDue($showtimeId, $now);
    }

    /** @param list<int> $seatIds */
    private function assertSeatsAvailable(int $showtimeId, array $seatIds): void
    {
        $rows = $this->seats->lockSeats($showtimeId, $seatIds);
        $found = array_column($rows, 'seat_id');
        if ($found !== $seatIds) {
            throw HoldException::of(
                HoldException::INVALID_SEATS,
                "Có ghế không thuộc suất {$showtimeId}.",
                ['seat_ids' => array_values(array_diff($seatIds, $found))]
            );
        }

        $busy = array_values(array_map(
            static fn (array $row): int => $row['seat_id'],
            array_filter($rows, static fn (array $row): bool => $row['status'] !== 'available')
        ));
        if ($busy !== []) {
            throw HoldException::of(
                HoldException::SEATS_UNAVAILABLE,
                'Có ghế không còn trống.',
                ['seat_ids' => $busy]
            );
        }
    }

    /**
     * Số nguyên dương, không trùng, 1..MAX_SEATS; trả bản đã sắp tăng dần.
     *
     * @param array<mixed> $seatIds
     * @return list<int>
     */
    private function normalizeSeatIds(array $seatIds): array
    {
        $count = count($seatIds);
        $valid = $count >= 1 && $count <= self::MAX_SEATS;
        foreach ($seatIds as $seatId) {
            $valid = $valid && is_int($seatId) && $seatId > 0;
        }
        $seatIds = array_values($seatIds);
        if ($valid && count(array_unique($seatIds)) !== $count) {
            $valid = false;
        }
        if (!$valid) {
            throw HoldException::of(
                HoldException::INVALID_SEATS,
                'Tập ghế phải có 1–' . self::MAX_SEATS . ' seat_id nguyên dương, không trùng.',
                ['count' => $count]
            );
        }

        sort($seatIds);
        return $seatIds;
    }

    /**
     * @param array<string,mixed> $hold
     * @param list<int> $seatIds
     * @return array{publicCode:string,showtimeId:int,seatIds:list<int>,status:string,
     *               expiresAt:string,hardExpiresAt:string,serverNow:string,outcome:string}
     */
    private function view(array $hold, array $seatIds, string $now, string $outcome): array
    {
        return [
            'publicCode' => (string) $hold['public_code'],
            'showtimeId' => (int) $hold['showtime_id'],
            'seatIds' => $seatIds,
            'status' => (string) $hold['status'],
            'expiresAt' => (string) $hold['expires_at'],
            'hardExpiresAt' => (string) $hold['hard_expires_at'],
            'serverNow' => $now,
            'outcome' => $outcome,
        ];
    }

    /**
     * Chạy `$work` trong transaction của service; phân loại lỗi commit/rollback như ShowtimeCanceller.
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
            throw HoldException::of(
                HoldException::CALLER_TRANSACTION,
                'HoldService sở hữu transaction nên không chạy được trong transaction của caller.',
                $context
            );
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
            throw HoldException::of(
                $writes ? HoldException::COMMIT_OUTCOME_UNKNOWN : HoldException::TRANSACTION_CLOSE_FAILED,
                $writes
                    ? 'Commit giữ ghế không xác nhận được; chưa biết thay đổi đã ghi hay chưa. '
                        . 'KHÔNG retry và KHÔNG dùng lại connection này để phân giải.'
                    : 'Không đóng được transaction chỉ đọc. Dữ liệu không đổi; KHÔNG dùng lại connection này.',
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
            throw HoldException::of(
                HoldException::ROLLBACK_FAILED,
                'Rollback giữ ghế thất bại. Commit chưa được gọi; loại bỏ connection và kiểm tra bằng connection khác.',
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

    private function dbNow(): string
    {
        return (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
    }

    private function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function assertPositive(int $value, string $name): void
    {
        if ($value <= 0) {
            throw new InvalidArgumentException("{$name} phải là số nguyên dương.");
        }
    }
}
