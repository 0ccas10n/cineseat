<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Legacy\Models\Movie;
use App\Legacy\Models\Room;
use App\Legacy\Models\Showtime;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Throwable;

/**
 * ShowtimeUpdater — sửa lịch của một suất `draft` chưa có inventory/hold/booking.
 *
 * Chỉ sáu trường được thay toàn bộ: `starts_at`, `sales_open_at`,
 * `sales_close_at`, `format`, `language`, `cleanup_minutes`. `ends_at` và
 * `occupied_until` tính lại từ `duration_minutes_snapshot` đã chụp lúc tạo;
 * phim, phòng, status và các snapshot khác giữ nguyên.
 *
 * Optimistic concurrency: caller gửi lại `updated_at` (DATETIME(6)) đã đọc.
 * Token được so với dòng ĐÃ KHÓA; UPDATE còn ràng `updated_at = token` để
 * writer ngoài protocol cũng không lọt. Lần sửa có đổi dữ liệu luôn sinh token
 * mới lớn hơn token cũ; request không đổi giá trị nào là no-op: không DML, giữ
 * token.
 *
 * Protocol khóa giống Publisher/Canceller: room → showtime, READ COMMITTED,
 * service sở hữu transaction. Phim/rạp đọc thường không khóa như Creator.
 *
 * shortcut: các kiểm tra input/lịch/phim/rạp lặp lại phần tối thiểu của
 * ShowtimeCreator (đang private), cần tách helper chung khi sửa Creator lần tới.
 */
final class ShowtimeUpdater
{
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';

    /** Format bind cho cột DATETIME(6) — giữ microsecond. */
    private const SQL_DATETIME = 'Y-m-d H:i:s.u';
    private const TOKEN_PATTERN = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}\z/D';

    // Cùng giới hạn cột với ShowtimeCreator.
    private const MAX_FORMAT_LENGTH = 20;
    private const MAX_LANGUAGE_LENGTH = 20;
    private const MAX_CLEANUP_MINUTES = 65535;
    private const MAX_DURATION_MINUTES = 65535;

    private readonly Showtime $showtimes;
    private readonly Room $rooms;
    private readonly Movie $movies;

    public function __construct(private readonly Database $database)
    {
        $this->showtimes = new Showtime($database);
        $this->rooms = new Room($database);
        $this->movies = new Movie($database);
    }

    /**
     * @param string $expectedUpdatedAt Token `Y-m-d H:i:s.uuuuuu` (UTC) caller đã đọc.
     *
     * @return array{outcome:string,showtimeId:int,updatedAt:string} `updatedAt` là
     *         token hiện hành sau lời gọi, cùng định dạng đầu vào.
     *
     * @throws UpdateShowtimeException Nghiệp vụ từ chối hoặc kết quả transaction không xác nhận được.
     * @throws PDOException            Lỗi storage trước commit, đã rollback.
     */
    public function updateDraft(
        int $showtimeId,
        string $expectedUpdatedAt,
        DateTimeImmutable $startsAt,
        DateTimeImmutable $salesOpenAt,
        DateTimeImmutable $salesCloseAt,
        string $format,
        string $language,
        int $cleanupMinutes
    ): array {
        if ($showtimeId <= 0) {
            throw new \InvalidArgumentException('showtimeId phải là số nguyên dương.');
        }

        // Input sai chặn trước mọi SQL.
        $this->assertToken($expectedUpdatedAt);
        $this->assertColumnFits('format', $format, self::MAX_FORMAT_LENGTH);
        $this->assertColumnFits('language', $language, self::MAX_LANGUAGE_LENGTH);
        $this->assertCleanupMinutes($cleanupMinutes);

        $pdo = $this->database->pdo();
        if ($pdo->inTransaction()) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::CALLER_TRANSACTION,
                'ShowtimeUpdater sở hữu transaction nên không chạy được trong transaction của caller.',
                ['showtime_id' => $showtimeId]
            );
        }

        $pre = $this->showtimes->findRoomId($showtimeId);
        if ($pre === null) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::NOT_FOUND,
                "Suất chiếu {$showtimeId} không tồn tại.",
                ['showtime_id' => $showtimeId]
            );
        }
        $initialRoomId = (int) $pre['room_id'];

        $startsAtUtc = $this->toUtc($startsAt);
        $salesOpenUtc = $this->toUtc($salesOpenAt);
        $salesCloseUtc = $this->toUtc($salesCloseAt);

        $this->begin($pdo, $showtimeId);

        $opened = true;
        $dmlAttempted = false;
        try {
            $room = $this->rooms->lockById($initialRoomId);
            $showtime = $this->showtimes->lockById($showtimeId);

            if ($showtime === null) {
                throw UpdateShowtimeException::of(
                    UpdateShowtimeException::NOT_FOUND,
                    "Suất chiếu {$showtimeId} không còn tồn tại khi đã khóa.",
                    ['showtime_id' => $showtimeId]
                );
            }

            if ($room === null || (int) $showtime['room_id'] !== $initialRoomId) {
                throw UpdateShowtimeException::of(
                    UpdateShowtimeException::ROOM_CHANGED,
                    "Suất {$showtimeId} đã đổi phòng trong lúc chuẩn bị sửa.",
                    [
                        'showtime_id' => $showtimeId,
                        'locked_room_id' => $initialRoomId,
                        'current_room_id' => (int) $showtime['room_id'],
                    ]
                );
            }

            $status = (string) $showtime['status'];
            if ($status !== 'draft') {
                throw UpdateShowtimeException::of(
                    UpdateShowtimeException::NOT_EDITABLE,
                    "Suất {$showtimeId} có trạng thái '{$status}', chỉ draft mới được sửa.",
                    ['showtime_id' => $showtimeId, 'status' => $status]
                );
            }

            $currentToken = $this->storedMoment($showtime['updated_at'], $showtimeId, 'updated_at');
            if ($currentToken === null) {
                // Không có token thì không thể chứng minh caller đã đọc bản mới nhất.
                throw UpdateShowtimeException::of(
                    UpdateShowtimeException::INCONSISTENT_STATE,
                    "Suất {$showtimeId} không có updated_at nên không kiểm được token đồng thời.",
                    ['showtime_id' => $showtimeId]
                );
            }
            if ($currentToken !== $expectedUpdatedAt) {
                throw UpdateShowtimeException::of(
                    UpdateShowtimeException::STALE,
                    "Suất {$showtimeId} đã được sửa sau lần đọc của caller.",
                    ['showtime_id' => $showtimeId]
                );
            }

            $this->assertNoDependents($showtimeId);

            $durationMinutes = (int) $showtime['duration_minutes_snapshot'];
            if ($durationMinutes <= 0 || $durationMinutes > self::MAX_DURATION_MINUTES) {
                throw UpdateShowtimeException::of(
                    UpdateShowtimeException::INCONSISTENT_STATE,
                    "Suất {$showtimeId} có duration_minutes_snapshot = {$durationMinutes} không dùng được.",
                    ['showtime_id' => $showtimeId, 'duration_minutes_snapshot' => $durationMinutes]
                );
            }

            $this->assertSourcesUsable($room, (int) $showtime['movie_id'], $showtimeId);

            $endsAtUtc = $startsAtUtc->modify("+{$durationMinutes} minutes");
            $occupiedUntilUtc = $endsAtUtc->modify("+{$cleanupMinutes} minutes");
            $this->assertOccupiedWindow($startsAtUtc, $endsAtUtc, $occupiedUntilUtc, $salesOpenUtc, $salesCloseUtc);
            $this->assertStartsInFuture($startsAtUtc);
            $this->assertRoomFree($showtimeId, $initialRoomId, $startsAtUtc, $occupiedUntilUtc);

            $next = [
                'starts_at' => $startsAtUtc->format(self::SQL_DATETIME),
                'ends_at' => $endsAtUtc->format(self::SQL_DATETIME),
                'occupied_until' => $occupiedUntilUtc->format(self::SQL_DATETIME),
                'sales_open_at' => $salesOpenUtc->format(self::SQL_DATETIME),
                'sales_close_at' => $salesCloseUtc->format(self::SQL_DATETIME),
                'format' => $format,
                'language' => $language,
                'cleanup_minutes' => $cleanupMinutes,
            ];

            if ($next === $this->currentSchedule($showtime, $showtimeId)) {
                $opened = false;
                $this->commitOrReport($pdo, $showtimeId, false);

                return ['outcome' => self::UNCHANGED, 'showtimeId' => $showtimeId, 'updatedAt' => $currentToken];
            }

            // Ghi nhận TRƯỚC lời gọi DML vì execute() có thể đã gửi UPDATE rồi mới ném lỗi.
            $dmlAttempted = true;
            $affected = $this->showtimes->updateDraftSchedule($showtimeId, $initialRoomId, $currentToken, $next);
            if ($affected !== 1) {
                throw UpdateShowtimeException::of(
                    UpdateShowtimeException::INCONSISTENT_STATE,
                    "Suất {$showtimeId} không cập nhật được chính xác một dòng dưới khóa (ảnh hưởng {$affected}).",
                    ['showtime_id' => $showtimeId, 'affected' => $affected]
                );
            }

            // Đọc lại trong cùng transaction để trả đúng token đã ghi, không đoán từ đồng hồ.
            $written = $this->showtimes->lockById($showtimeId);
            $newToken = $written === null ? null : $this->storedMoment($written['updated_at'], $showtimeId, 'updated_at');
            if ($newToken === null || !($newToken > $currentToken) || (string) $written['status'] !== 'draft') {
                throw UpdateShowtimeException::of(
                    UpdateShowtimeException::INCONSISTENT_STATE,
                    "Suất {$showtimeId} không có token mới hợp lệ sau khi cập nhật.",
                    ['showtime_id' => $showtimeId]
                );
            }

            $opened = false;
            $this->commitOrReport($pdo, $showtimeId, true);

            return ['outcome' => self::UPDATED, 'showtimeId' => $showtimeId, 'updatedAt' => $newToken];
        } catch (Throwable $e) {
            if ($opened && $pdo->inTransaction()) {
                $this->rollbackOrReport($pdo, $e, $showtimeId, $dmlAttempted);
            }

            throw $e;
        }
    }

    // ==============================================================
    // Validate — input
    // ==============================================================

    private function assertToken(string $token): void
    {
        $parsed = preg_match(self::TOKEN_PATTERN, $token) === 1
            ? DateTimeImmutable::createFromFormat('!' . self::SQL_DATETIME, $token, new DateTimeZone('UTC'))
            : false;
        if ($parsed === false || $parsed->format(self::SQL_DATETIME) !== $token) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::INVALID_INPUT,
                'expected_updated_at phải là DATETIME(6) UTC dạng Y-m-d H:i:s.uuuuuu.',
                ['column' => 'expected_updated_at']
            );
        }
    }

    private function assertColumnFits(string $column, string $value, int $max): void
    {
        $length = mb_strlen($value);
        if ($length === 0 || $length > $max) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::INVALID_INPUT,
                "{$column} phải dài 1..{$max} ký tự; nhận {$length}.",
                ['column' => $column, 'length' => $length, 'max' => $max]
            );
        }
    }

    private function assertCleanupMinutes(int $cleanupMinutes): void
    {
        if ($cleanupMinutes < 0 || $cleanupMinutes > self::MAX_CLEANUP_MINUTES) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::INVALID_INPUT,
                "cleanupMinutes phải trong 0.." . self::MAX_CLEANUP_MINUTES . "; nhận {$cleanupMinutes}.",
                ['cleanup_minutes' => $cleanupMinutes]
            );
        }
    }

    // ==============================================================
    // Validate — dưới khóa
    // ==============================================================

    /** Draft hợp lệ chưa từng sinh inventory, hold hay booking. */
    private function assertNoDependents(int $showtimeId): void
    {
        $dependents = [
            'inventory' => $this->showtimes->countInventory($showtimeId),
            'holds' => $this->showtimes->countHolds($showtimeId),
            'bookings' => $this->showtimes->countBookings($showtimeId),
        ];

        if (array_sum($dependents) > 0) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::INCONSISTENT_STATE,
                "Suất {$showtimeId} là draft nhưng đã có dữ liệu phụ thuộc; không sửa lịch.",
                ['showtime_id' => $showtimeId] + $dependents
            );
        }
    }

    /** @param array<string,mixed> $room */
    private function assertSourcesUsable(array $room, int $movieId, int $showtimeId): void
    {
        $cinema = $this->readCinema((int) $room['cinema_id']);
        if ($cinema === null || (int) $cinema['is_active'] !== 1) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::CINEMA_INACTIVE,
                "Rạp của phòng {$room['id']} không tồn tại hoặc inactive.",
                ['showtime_id' => $showtimeId, 'room_id' => (int) $room['id']]
            );
        }

        if ((int) $room['is_active'] !== 1) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::ROOM_INACTIVE,
                "Phòng {$room['id']} đang inactive.",
                ['showtime_id' => $showtimeId, 'room_id' => (int) $room['id']]
            );
        }

        $movie = $this->movies->findById($movieId);
        if ($movie === null) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::MOVIE_NOT_FOUND,
                "Phim {$movieId} không tồn tại.",
                ['showtime_id' => $showtimeId, 'movie_id' => $movieId]
            );
        }
        if ((string) $movie['status'] !== 'published') {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::MOVIE_NOT_PUBLISHED,
                "Phim {$movieId} có status '{$movie['status']}', không phải published.",
                ['showtime_id' => $showtimeId, 'movie_id' => $movieId, 'status' => (string) $movie['status']]
            );
        }
    }

    /** @return array<string,mixed>|null */
    private function readCinema(int $cinemaId): ?array
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT id, is_active
             FROM cinemas
             WHERE id = ?
             LIMIT 1'
        );
        $statement->execute([$cinemaId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** `startsAt < endsAt <= occupiedUntil` và `salesOpenAt < salesCloseAt <= startsAt`. */
    private function assertOccupiedWindow(
        DateTimeImmutable $startsAt,
        DateTimeImmutable $endsAt,
        DateTimeImmutable $occupiedUntil,
        DateTimeImmutable $salesOpenAt,
        DateTimeImmutable $salesCloseAt
    ): void {
        $violation = match (true) {
            !($startsAt < $endsAt) => 'starts_at >= ends_at',
            !($endsAt <= $occupiedUntil) => 'ends_at > occupied_until',
            !($salesOpenAt < $salesCloseAt) => 'sales_open_at >= sales_close_at',
            !($salesCloseAt <= $startsAt) => 'sales_close_at > starts_at',
            default => null,
        };

        if ($violation !== null) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::INVALID_TIME_WINDOW,
                "Cửa sổ thời gian không hợp lệ: {$violation}.",
                [
                    'starts_at' => $startsAt->format(self::SQL_DATETIME),
                    'sales_open_at' => $salesOpenAt->format(self::SQL_DATETIME),
                    'sales_close_at' => $salesCloseAt->format(self::SQL_DATETIME),
                ]
            );
        }
    }

    /** Đồng hồ DB đọc bằng statement mới SAU khi đã có khóa. */
    private function assertStartsInFuture(DateTimeImmutable $startsAt): void
    {
        $nowRow = $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6) AS now_utc')->fetch(PDO::FETCH_ASSOC);
        $nowUtc = new DateTimeImmutable((string) $nowRow['now_utc'], new DateTimeZone('UTC'));

        if (!($nowUtc < $startsAt)) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::STARTS_IN_PAST,
                'starts_at <= DB now — không đặt suất vào quá khứ.',
                [
                    'starts_at' => $startsAt->format(self::SQL_DATETIME),
                    'db_now' => $nowUtc->format(self::SQL_DATETIME),
                ]
            );
        }
    }

    /** Overlap dùng đúng query của Creator/Publisher, loại trừ chính suất đang sửa. */
    private function assertRoomFree(
        int $showtimeId,
        int $roomId,
        DateTimeImmutable $startsAt,
        DateTimeImmutable $occupiedUntil
    ): void {
        $conflicts = $this->showtimes->findOverlapping(
            $showtimeId,
            $roomId,
            $occupiedUntil->format(self::SQL_DATETIME),
            $startsAt->format(self::SQL_DATETIME)
        );

        if ($conflicts !== []) {
            $ids = array_map(static fn (array $c): int => (int) $c['id'], $conflicts);
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::ROOM_BUSY,
                "Phòng {$roomId} đang bận: lịch mới trùng với suất " . implode(', ', $ids) . '.',
                ['showtime_id' => $showtimeId, 'room_id' => $roomId, 'conflicting_showtime_ids' => $ids]
            );
        }
    }

    // ==============================================================
    // Chuẩn hoá
    // ==============================================================

    /**
     * Sáu cột sửa được + hai cột dẫn xuất của dòng đã khóa, cùng dạng với `$next`.
     *
     * @param array<string,mixed> $showtime
     * @return array<string,string|int|null>
     */
    private function currentSchedule(array $showtime, int $showtimeId): array
    {
        return [
            'starts_at' => $this->storedMoment($showtime['starts_at'], $showtimeId, 'starts_at'),
            'ends_at' => $this->storedMoment($showtime['ends_at'], $showtimeId, 'ends_at'),
            'occupied_until' => $this->storedMoment($showtime['occupied_until'], $showtimeId, 'occupied_until'),
            'sales_open_at' => $this->storedMoment($showtime['sales_open_at'], $showtimeId, 'sales_open_at'),
            'sales_close_at' => $this->storedMoment($showtime['sales_close_at'], $showtimeId, 'sales_close_at'),
            'format' => (string) $showtime['format'],
            'language' => (string) $showtime['language'],
            'cleanup_minutes' => (int) $showtime['cleanup_minutes'],
        ];
    }

    /** Chuẩn hoá giá trị DATETIME(6) đọc từ DB sang `Y-m-d H:i:s.uuuuuu`. */
    private function storedMoment(mixed $value, int $showtimeId, string $column): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            foreach (['!Y-m-d H:i:s.u', '!Y-m-d H:i:s'] as $format) {
                $moment = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
                $errors = DateTimeImmutable::getLastErrors();
                if ($moment !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                    return $moment->format(self::SQL_DATETIME);
                }
            }
        }

        throw UpdateShowtimeException::of(
            UpdateShowtimeException::INCONSISTENT_STATE,
            "Suất {$showtimeId} có {$column} sai định dạng DATETIME.",
            ['showtime_id' => $showtimeId, 'column' => $column]
        );
    }

    private function toUtc(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTimezone(new DateTimeZone('UTC'));
    }

    // ==============================================================
    // Transaction
    // ==============================================================

    private function begin(PDO $pdo, int $showtimeId): void
    {
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            if ($pdo->beginTransaction() !== true) {
                throw new PDOException('PDO::beginTransaction() returned false.');
            }
        } catch (Throwable $beginFailure) {
            // Không có DML nào; nếu driver vẫn báo transaction mở thì đóng lại trước khi báo lỗi.
            if ($pdo->inTransaction()) {
                $this->rollbackOrReport($pdo, $beginFailure, $showtimeId, false);
            }

            throw UpdateShowtimeException::of(
                UpdateShowtimeException::TRANSACTION_BEGIN_FAILED,
                "Không mở được transaction sửa suất {$showtimeId}; dữ liệu không đổi.",
                ['showtime_id' => $showtimeId, 'begin_error' => $beginFailure->getMessage()],
                $beginFailure
            );
        }
    }

    private function commitOrReport(PDO $pdo, int $showtimeId, bool $hasWrites): void
    {
        try {
            if ($pdo->commit() !== true) {
                throw new PDOException('PDO::commit() returned false.');
            }
        } catch (Throwable $commitFailure) {
            throw UpdateShowtimeException::of(
                $hasWrites
                    ? UpdateShowtimeException::COMMIT_OUTCOME_UNKNOWN
                    : UpdateShowtimeException::TRANSACTION_CLOSE_FAILED,
                $hasWrites
                    ? "Commit sửa suất {$showtimeId} không xác nhận được; chưa biết lịch mới đã được ghi hay chưa. "
                        . 'KHÔNG retry và KHÔNG dùng lại connection này để phân giải.'
                    : "Không đóng được transaction no-op của suất {$showtimeId}. Không có DML nên dữ liệu không đổi; "
                        . 'KHÔNG dùng lại connection này.',
                [
                    'showtime_id' => $showtimeId,
                    'has_writes' => $hasWrites,
                    'data_unchanged' => !$hasWrites,
                    'commit_error' => $commitFailure->getMessage(),
                ],
                $commitFailure
            );
        }
    }

    private function rollbackOrReport(PDO $pdo, Throwable $original, int $showtimeId, bool $dmlAttempted): void
    {
        try {
            if ($pdo->rollBack() !== true) {
                throw new PDOException('PDO::rollBack() returned false.');
            }
        } catch (Throwable $rollbackFailure) {
            throw UpdateShowtimeException::of(
                UpdateShowtimeException::ROLLBACK_FAILED,
                'Rollback sửa suất thất bại. Commit chưa được gọi; loại bỏ connection và kiểm tra bằng connection khác.',
                [
                    'showtime_id' => $showtimeId,
                    'dml_attempted' => $dmlAttempted,
                    'rollback_error' => $rollbackFailure->getMessage(),
                    'original_error' => $original->getMessage(),
                ],
                $rollbackFailure,
                $original
            );
        }
    }
}
