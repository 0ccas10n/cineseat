<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Legacy\Models\SeatHold;
use App\Legacy\Models\Showtime;
use App\Legacy\Models\ShowtimeSeat;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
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
    public const REPLACED = 'replaced';
    public const UNCHANGED = 'unchanged';
    public const CURRENT = 'current';

    private const SQL_DATETIME = 'Y-m-d H:i:s.u';
    /** `public_code` do service sinh: 24 byte ngẫu nhiên dạng hex thường. */
    private const PUBLIC_CODE_PATTERN = '/\A[0-9a-f]{48}\z/D';

    private readonly SeatHold $holds;
    private readonly Showtime $showtimes;
    private readonly ShowtimeSeat $seats;
    private readonly HoldExpiry $expiry;
    private readonly BookingExpiry $bookingExpiry;
    /** Cùng Database (cùng PDO) với service ⇒ completion idempotency nằm trong cùng commit với hold. */
    private readonly IdempotencyService $idempotency;

    /** Đặt true ngay TRƯỚC mỗi lệnh ghi: execute() có thể đã gửi lệnh rồi mới ném lỗi. */
    private bool $writesAttempted = false;

    public function __construct(private readonly Database $database)
    {
        $this->holds = new SeatHold($database);
        $this->showtimes = new Showtime($database);
        $this->seats = new ShowtimeSeat($database);
        $this->expiry = new HoldExpiry($database);
        $this->bookingExpiry = new BookingExpiry($database);
        $this->idempotency = new IdempotencyService($database);
    }

    /**
     * Giữ tập ghế cho session. Gửi lại đúng tập ghế của hold đang active trả lại
     * chính hold đó (`existing`, không gia hạn); tập khác ⇒ ACTIVE_HOLD_EXISTS.
     *
     * `$claim` (F1a) phải là `claimed`: hoàn tất key là câu ghi CUỐI trong cùng transaction, sau mọi
     * khóa nghiệp vụ; lease đã bị tiếp quản ⇒ StaleIdempotencyLease và rollback cả hold.
     *
     * @param array<mixed> $seatIds
     * @return array{publicCode:string,showtimeId:int,seatIds:list<int>,status:string,
     *               expiresAt:string,hardExpiresAt:string,serverNow:string,outcome:string}
     */
    public function create(int $sessionId, int $showtimeId, array $seatIds, ?IdempotencyClaim $claim = null): array
    {
        $this->assertPositive($sessionId, 'sessionId');
        $this->assertPositive($showtimeId, 'showtimeId');
        if ($claim !== null && $claim->outcome !== IdempotencyClaim::CLAIMED) {
            throw new LogicException("create() chỉ nhận claim 'claimed', nhận '{$claim->outcome}'.");
        }
        $seatIds = $this->normalizeSeatIds($seatIds);
        $context = ['session_id' => $sessionId, 'showtime_id' => $showtimeId];

        return $this->transaction($context, function () use ($sessionId, $showtimeId, $seatIds, $claim): array {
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
                $this->completeClaim($claim, (int) $active['id'], self::EXISTING);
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

            $this->completeClaim($claim, $holdId, self::CREATED);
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
     * Thay toàn bộ tập ghế của hold đang active, giữ nguyên hạn. Một ghế mới bận ⇒
     * giữ nguyên tập cũ. Tập rỗng không hợp lệ (bỏ giữ dùng `release`).
     *
     * @param array<mixed> $seatIds
     * @return array{publicCode:string,showtimeId:int,seatIds:list<int>,status:string,
     *               expiresAt:string,hardExpiresAt:string,serverNow:string,outcome:string}
     */
    public function replace(int $sessionId, string $publicCode, array $seatIds): array
    {
        $this->assertPositive($sessionId, 'sessionId');
        $pre = $this->ownedHold($sessionId, $publicCode);
        $seatIds = $this->normalizeSeatIds($seatIds);
        $showtimeId = (int) $pre['showtime_id'];
        $context = ['session_id' => $sessionId, 'showtime_id' => $showtimeId];

        return $this->transaction($context, function () use ($sessionId, $publicCode, $showtimeId, $seatIds) {
            [, $now] = $this->lockOnSaleShowtime($showtimeId);
            $this->expireDue($showtimeId, $now);
            $hold = $this->lockOwnedActiveHold($sessionId, $publicCode, $showtimeId);
            if ($hold instanceof HoldException) {
                return $hold;
            }

            $holdId = (int) $hold['id'];
            $oldSeatIds = $this->seats->lockByHold($showtimeId, $holdId);
            if ($oldSeatIds === $seatIds) {
                return $this->view($hold, $oldSeatIds, $now, self::UNCHANGED);
            }

            $rows = $this->seats->lockSeats($showtimeId, $this->sortedUnion($oldSeatIds, $seatIds));
            $byId = array_column($rows, null, 'seat_id');
            $missing = array_values(array_diff($seatIds, array_keys($byId)));
            if ($missing !== []) {
                throw HoldException::of(HoldException::INVALID_SEATS, "Có ghế không thuộc suất {$showtimeId}.", ['seat_ids' => $missing]);
            }
            $busy = array_values(array_filter(
                $seatIds,
                static fn (int $id): bool => $byId[$id]['status'] !== 'available'
                    && !($byId[$id]['status'] === 'held' && $byId[$id]['hold_id'] === $holdId)
            ));
            if ($busy !== []) {
                throw HoldException::of(HoldException::SEATS_UNAVAILABLE, 'Có ghế không còn trống.', ['seat_ids' => $busy]);
            }

            $toRelease = array_values(array_diff($oldSeatIds, $seatIds));
            $toAssign = array_values(array_diff($seatIds, $oldSeatIds));
            $this->writesAttempted = true;
            if ($toRelease !== [] && $this->seats->releaseHeld($showtimeId, $toRelease, $holdId, $now) !== count($toRelease)) {
                throw HoldException::of(HoldException::INCONSISTENT_STATE, 'Không thả đủ ghế bỏ ra khỏi hold.', ['seat_ids' => $toRelease]);
            }
            // Ghế thêm dùng đúng hạn cũ của hold: đổi tập không gia hạn.
            if (
                $toAssign !== []
                && $this->seats->assignHeld($showtimeId, $toAssign, $holdId, (string) $hold['expires_at'], $now) !== count($toAssign)
            ) {
                throw HoldException::of(HoldException::INCONSISTENT_STATE, 'Không gán đủ ghế thêm vào hold.', ['seat_ids' => $toAssign]);
            }

            return $this->view($hold, $seatIds, $now, self::REPLACED);
        });
    }

    /**
     * Bỏ giữ: thả mọi ghế `held` của hold và đánh dấu `released`. Lặp lại trên hold đã
     * released trả kết quả như lần đầu, không ghi. Không đòi suất còn đang bán.
     *
     * @return array{publicCode:string,status:string}
     */
    public function release(int $sessionId, string $publicCode): array
    {
        $this->assertPositive($sessionId, 'sessionId');
        $pre = $this->ownedHold($sessionId, $publicCode);
        $showtimeId = (int) $pre['showtime_id'];
        $context = ['session_id' => $sessionId, 'showtime_id' => $showtimeId];
        $released = ['publicCode' => $publicCode, 'status' => 'released'];

        return $this->transaction($context, function () use ($sessionId, $publicCode, $showtimeId, $released) {
            if ($this->showtimes->lockById($showtimeId) === null) {
                throw HoldException::of(HoldException::INCONSISTENT_STATE, "Hold trỏ tới suất {$showtimeId} không còn tồn tại.");
            }
            $now = $this->dbNow();
            $this->expireDue($showtimeId, $now);

            $hold = $this->holds->lockByPublicCode($publicCode);
            if ($hold !== null && (int) $hold['session_id'] === $sessionId && $hold['status'] === 'released') {
                return $released;
            }
            $hold = $this->lockOwnedActiveHold($sessionId, $publicCode, $showtimeId, $hold);
            if ($hold instanceof HoldException) {
                return $hold;
            }

            $holdId = (int) $hold['id'];
            $seatIds = $this->seats->lockByHold($showtimeId, $holdId);
            $this->writesAttempted = true;
            if ($seatIds !== [] && $this->seats->releaseHeld($showtimeId, $seatIds, $holdId, $now) !== count($seatIds)) {
                throw HoldException::of(HoldException::INCONSISTENT_STATE, 'Không thả đủ ghế của hold.', ['seat_ids' => $seatIds]);
            }
            if ($this->holds->markStatus($holdId, 'active', 'released', $now) !== 1) {
                throw HoldException::of(HoldException::INCONSISTENT_STATE, "Hold {$holdId} không chuyển được sang released.");
            }

            return $released;
        });
    }

    /**
     * Hold active còn hạn của session trên suất, hoặc null. Chỉ đọc: không khóa, không
     * thu hồi; hai lần đọc không cùng snapshot nên chỉ dùng để hiển thị.
     *
     * @return array{publicCode:string,showtimeId:int,seatIds:list<int>,status:string,
     *               expiresAt:string,hardExpiresAt:string,serverNow:string,outcome:string}|null
     */
    public function current(int $sessionId, int $showtimeId): ?array
    {
        $this->assertPositive($sessionId, 'sessionId');
        $this->assertPositive($showtimeId, 'showtimeId');
        $now = $this->dbNow();
        $hold = $this->holds->findCurrent($sessionId, $showtimeId, $now);
        if ($hold === null) {
            return null;
        }

        return $this->view($hold, $this->seats->seatIdsOfHold($showtimeId, (int) $hold['id']), $now, self::CURRENT);
    }

    /**
     * Dựng lại kết quả của request idempotency đã hoàn tất từ trạng thái HIỆN TẠI của hold (F1a, D5).
     * Chỉ đọc: không khóa, không ghi, không thu hồi hạn. `status` là trạng thái hiệu lực — `expired`
     * khi DB `expired` hoặc `active` mà đã quá `expires_at`; `seatIds` là ghế đang gán (có thể rỗng).
     * `outcome` lấy từ status HTTP đã lưu; quyết định HTTP thuộc controller.
     *
     * @return array{publicCode:string,showtimeId:int,seatIds:list<int>,status:string,
     *               expiresAt:string,hardExpiresAt:string,serverNow:string,outcome:string}
     */
    public function replay(int $sessionId, int $holdId, int $httpStatus): array
    {
        $this->assertPositive($sessionId, 'sessionId');
        $this->assertPositive($holdId, 'holdId');
        $outcome = match ($httpStatus) {
            201 => self::CREATED,
            200 => self::EXISTING,
            default => throw new LogicException("Replay hold không hỗ trợ http_status {$httpStatus}."),
        };
        // Một statement duy nhất ⇒ hold, DB now, trạng thái hiệu lực và ghế cùng một snapshot (không bị xé
        // khi release/expiry commit đồng thời).
        $snapshot = $this->holds->findReplaySnapshot($holdId, $sessionId);
        if ($snapshot === null) {
            throw HoldException::of(
                HoldException::INCONSISTENT_STATE,
                "Key idempotency trỏ tới hold {$holdId} không thuộc session {$sessionId}.",
                ['session_id' => $sessionId]
            );
        }

        $seatIds = $snapshot['seat_ids'] === null
            ? []
            : array_map('intval', explode(',', (string) $snapshot['seat_ids']));

        return $this->view(
            ['status' => (string) $snapshot['effective_status']] + $snapshot,
            $seatIds,
            (string) $snapshot['db_now'],
            $outcome
        );
    }

    /**
     * Thu hồi hold tới hạn của một suất trong transaction riêng (dùng cho CLI dọn định kỳ).
     * Suất không còn tồn tại ⇒ 0. Trả số hold đã chuyển sang `expired`.
     */
    public function expireDueHolds(int $showtimeId): int
    {
        $this->assertPositive($showtimeId, 'showtimeId');

        return $this->transaction(['showtime_id' => $showtimeId], function () use ($showtimeId): int {
            if ($this->showtimes->lockById($showtimeId) === null) {
                return 0;
            }
            $now = $this->dbNow();
            $this->writesAttempted = true;
            return $this->expiry->expireDue($showtimeId, $now);
        });
    }

    /** DB now dạng `Y-m-d H:i:s.u` UTC, để caller ngoài service chọn ứng viên cùng đồng hồ. */
    public function serverNow(): string
    {
        return $this->dbNow();
    }

    /**
     * Đọc không khóa hold theo mã và kiểm chủ; mã sai dạng, không tồn tại hay của
     * session khác đều là HOLD_NOT_FOUND (không lộ sự tồn tại).
     *
     * @return array<string,mixed>
     */
    private function ownedHold(int $sessionId, string $publicCode): array
    {
        $hold = preg_match(self::PUBLIC_CODE_PATTERN, $publicCode) === 1
            ? $this->holds->findByPublicCode($publicCode)
            : null;
        if ($hold === null || (int) $hold['session_id'] !== $sessionId) {
            throw $this->notFound();
        }

        return $hold;
    }

    /**
     * Đọc lại hold dưới khóa (sau khi đã khóa suất và thu hồi hạn). Hold hết hạn trả về
     * exception để `transaction()` commit phần thu hồi rồi mới ném.
     *
     * @param array<string,mixed>|null $locked hold đã khóa sẵn (tránh khóa lại)
     * @return array<string,mixed>|HoldException
     */
    private function lockOwnedActiveHold(int $sessionId, string $publicCode, int $showtimeId, ?array $locked = null): array|HoldException
    {
        $hold = $locked ?? $this->holds->lockByPublicCode($publicCode);
        if ($hold === null || (int) $hold['session_id'] !== $sessionId || (int) $hold['showtime_id'] !== $showtimeId) {
            throw $this->notFound();
        }

        return match ((string) $hold['status']) {
            'active' => $hold,
            'expired' => HoldException::of(HoldException::HOLD_EXPIRED, 'Hold đã hết hạn.', ['public_code' => $publicCode]),
            default => throw HoldException::of(
                HoldException::HOLD_NOT_ACTIVE,
                "Hold đang ở trạng thái '{$hold['status']}'.",
                ['public_code' => $publicCode, 'status' => (string) $hold['status']]
            ),
        };
    }

    private function notFound(): HoldException
    {
        return HoldException::of(HoldException::HOLD_NOT_FOUND, 'Không tìm thấy hold.');
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     * @return list<int>
     */
    private function sortedUnion(array $a, array $b): array
    {
        $union = array_values(array_unique(array_merge($a, $b)));
        sort($union);
        return $union;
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

    /** Câu ghi cuối của create khi có claim: hoàn tất key trong cùng transaction (khóa key sau mọi khóa nghiệp vụ). */
    private function completeClaim(?IdempotencyClaim $claim, int $holdId, string $outcome): void
    {
        if ($claim === null) {
            return;
        }
        $this->writesAttempted = true;
        $this->idempotency->complete(
            $this->database->pdo(),
            (int) $claim->id,
            (string) $claim->leaseToken,
            'seat_hold',
            $holdId,
            $outcome === self::CREATED ? 201 : 200
        );
    }

    private function expireDue(int $showtimeId, string $now): void
    {
        // Ghi trước khi biết có hold tới hạn hay không: coi như đã thử ghi để phân loại lỗi commit đúng.
        $this->writesAttempted = true;
        $this->expiry->expireDue($showtimeId, $now);
        $this->bookingExpiry->expireDue($showtimeId, $now);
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
     * `$work` ném HoldException ⇒ rollback. `$work` TRẢ VỀ HoldException ⇒ commit (giữ phần thu
     * hồi hạn đã làm) rồi mới ném — dùng khi từ chối vì chính hold đã hết hạn.
     *
     * @template T
     * @param array<string,mixed> $context
     * @param callable():(T|HoldException) $work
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
        if ($result instanceof HoldException) {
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
