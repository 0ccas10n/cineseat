<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * Câu truy vấn khóa/ghi của luồng giữ ghế và đặt vé (`showtimes`, `seat_holds`, `showtime_seats`) trên một
 * connection. Chỉ truy vấn; điều kiện nghiệp vụ nằm ở service.
 *
 * Quy tắc:
 * - Method `lock*` là locking read (`FOR UPDATE`), chỉ có nghĩa trong transaction của service, theo thứ tự
 *   chuẩn: hàng `showtimes` (mutex suất) → `seat_holds` → `showtime_seats` theo `seat_id` tăng dần.
 * - Mốc thời gian do caller truyền vào (DB now đọc sau khi khóa suất), không dùng đồng hồ PHP.
 * - Không xóa hàng; UPDATE luôn kèm điều kiện trạng thái cũ và trả số hàng đổi để caller đối chiếu.
 * - Đọc chuỗi thô của DB (không Eloquent, không cast); danh sách cột tường minh.
 */
final class SeatAllocationQueries
{
    private const SHOWTIME_COLUMNS = [
        'id', 'room_id', 'movie_id', 'status', 'starts_at', 'ends_at', 'occupied_until', 'sales_open_at',
        'sales_close_at', 'movie_title_snapshot', 'duration_minutes_snapshot', 'cleanup_minutes',
        'layout_version', 'format', 'language', 'updated_at',
    ];
    private const HOLD_COLUMNS = [
        'id', 'public_code', 'session_id', 'showtime_id', 'status', 'expires_at', 'hard_expires_at',
        'created_at', 'updated_at',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /** DB now dạng `Y-m-d H:i:s.u` UTC. */
    public function dbNow(): string
    {
        return (string) $this->connection->selectOne('SELECT UTC_TIMESTAMP(6) AS db_now', [], false)->db_now;
    }

    /** @return array<string,mixed>|null */
    public function lockShowtime(int $showtimeId): ?array
    {
        return self::row($this->connection->table('showtimes')
            ->select(self::SHOWTIME_COLUMNS)
            ->where('id', $showtimeId)
            ->lockForUpdate()
            ->first());
    }

    // ==============================================================
    // seat_holds
    // ==============================================================

    /** @param array{publicCode:string,sessionId:int,showtimeId:int,expiresAt:string,hardExpiresAt:string,now:string} $row */
    public function insertActiveHold(array $row): int
    {
        return (int) $this->connection->table('seat_holds')->insertGetId([
            'public_code' => $row['publicCode'],
            'session_id' => $row['sessionId'],
            'showtime_id' => $row['showtimeId'],
            'status' => 'active',
            'expires_at' => $row['expiresAt'],
            'hard_expires_at' => $row['hardExpiresAt'],
            'created_at' => $row['now'],
            'updated_at' => $row['now'],
        ]);
    }

    /**
     * Hold active của session trên suất (tối đa một nhờ UQ `active_session_id`).
     *
     * @return array<string,mixed>|null
     */
    public function lockActiveHold(int $sessionId, int $showtimeId): ?array
    {
        return self::row($this->holds()
            ->where('showtime_id', $showtimeId)
            ->where('active_session_id', $sessionId)
            ->lockForUpdate()
            ->first());
    }

    /**
     * Đọc không khóa theo mã công khai — chỉ để biết suất cần khóa trước; caller phải đọc lại bằng
     * `lockHold` sau khi khóa suất.
     *
     * @return array<string,mixed>|null
     */
    public function findHold(string $publicCode): ?array
    {
        return self::row($this->holds()->where('public_code', $publicCode)->first());
    }

    /** @return array<string,mixed>|null */
    public function lockHold(string $publicCode): ?array
    {
        return self::row($this->holds()->where('public_code', $publicCode)->lockForUpdate()->first());
    }

    /**
     * Hold active còn hạn của session trên suất; đọc không khóa, không ghi.
     *
     * @return array<string,mixed>|null
     */
    public function currentHold(int $sessionId, int $showtimeId, string $now): ?array
    {
        return self::row($this->holds()
            ->where('showtime_id', $showtimeId)
            ->where('active_session_id', $sessionId)
            ->where('expires_at', '>', $now)
            ->first());
    }

    /**
     * Ảnh chụp replay idempotency (F1a) của hold thuộc session, đọc không khóa trong MỘT statement nên
     * hold, `db_now`, trạng thái hiệu lực và ghế đang `held` cùng một consistent read view — release/expiry
     * commit đồng thời không thể làm kết quả bị trộn trước/sau. `effective_status` = `expired` khi hold
     * `active` đã quá `expires_at`; `seat_ids` là CSV tăng dần hoặc NULL.
     *
     * @return array<string,mixed>|null
     */
    public function holdReplaySnapshot(int $holdId, int $sessionId): ?array
    {
        return self::row($this->connection->selectOne(
            "SELECT h.public_code, h.showtime_id, h.expires_at, h.hard_expires_at,
                    snap.db_now,
                    CASE WHEN h.status = 'active' AND h.expires_at <= snap.db_now THEN 'expired' ELSE h.status END
                        AS effective_status,
                    (SELECT GROUP_CONCAT(ss.seat_id ORDER BY ss.seat_id SEPARATOR ',')
                     FROM showtime_seats ss
                     WHERE ss.showtime_id = h.showtime_id AND ss.hold_id = h.id AND ss.status = 'held') AS seat_ids
             FROM seat_holds h
             CROSS JOIN (SELECT UTC_TIMESTAMP(6) AS db_now) snap
             WHERE h.id = ? AND h.session_id = ?
             LIMIT 1",
            [$holdId, $sessionId],
            false
        ));
    }

    /**
     * Hold active đã tới hạn của suất, id tăng dần (thứ tự khóa chuẩn).
     *
     * @return list<int>
     */
    public function lockDueHoldIds(int $showtimeId, string $now): array
    {
        return self::ids($this->holds()
            ->where('showtime_id', $showtimeId)
            ->where('status', 'active')
            ->where('expires_at', '<=', $now)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->all(), 'id');
    }

    /**
     * Suất đang có hold active tới hạn — đọc không khóa, chỉ để CLI biết suất nào cần khóa; việc thu hồi
     * đọc lại dưới khóa suất.
     *
     * @return list<int>
     */
    public function showtimesWithDueHolds(string $now, int $limit): array
    {
        return self::ids($this->connection->table('seat_holds')
            ->distinct()
            ->select('showtime_id')
            ->where('status', 'active')
            ->where('expires_at', '<=', $now)
            ->orderBy('showtime_id')
            ->limit($limit)
            ->get()
            ->all(), 'showtime_id');
    }

    /** Đổi trạng thái nếu hàng còn ở `$from`; trả số hàng đổi (0 hoặc 1). */
    public function markHold(int $holdId, string $from, string $to, string $now): int
    {
        return $this->connection->table('seat_holds')
            ->where('id', $holdId)
            ->where('status', $from)
            ->update(['status' => $to, 'updated_at' => $now]);
    }

    // ==============================================================
    // showtime_seats
    // ==============================================================

    /**
     * Khóa các ghế yêu cầu của suất. Ghế không thuộc suất không có trong kết quả.
     *
     * @param list<int> $seatIds đã sắp tăng dần, không trùng
     * @return list<array{seat_id:int,status:string,hold_id:?int}>
     */
    public function lockSeats(int $showtimeId, array $seatIds): array
    {
        $rows = $this->seats($showtimeId, $seatIds)
            ->select(['seat_id', 'status', 'hold_id'])
            ->orderBy('seat_id')
            ->lockForUpdate()
            ->get();

        return array_values(array_map(static fn (object $row): array => [
            'seat_id' => (int) $row->seat_id,
            'status' => (string) $row->status,
            'hold_id' => $row->hold_id === null ? null : (int) $row->hold_id,
        ], $rows->all()));
    }

    /**
     * Khóa và trả `seat_id` các ghế đang `held` bởi hold, tăng dần.
     *
     * @return list<int>
     */
    public function lockSeatIdsOfHold(int $showtimeId, int $holdId): array
    {
        return self::ids($this->heldBy($showtimeId, $holdId)->lockForUpdate()->get()->all(), 'seat_id');
    }

    /**
     * Ghế đang `held` bởi hold, đọc không khóa (hiển thị hold hiện tại).
     *
     * @return list<int>
     */
    public function seatIdsOfHold(int $showtimeId, int $holdId): array
    {
        return self::ids($this->heldBy($showtimeId, $holdId)->get()->all(), 'seat_id');
    }

    /**
     * `available` → `held` cho hold; trả số ghế đã đổi (caller so với số ghế yêu cầu).
     *
     * @param list<int> $seatIds
     */
    public function assignHeld(int $showtimeId, array $seatIds, int $holdId, string $expiresAt, string $now): int
    {
        return $this->seats($showtimeId, $seatIds)
            ->where('status', 'available')
            ->increment('version', 1, [
                'status' => 'held',
                'hold_id' => $holdId,
                'expires_at' => $expiresAt,
                'updated_at' => $now,
            ]);
    }

    /**
     * `held` của đúng hold → `available`; trả số ghế đã đổi.
     *
     * @param list<int> $seatIds
     */
    public function releaseHeld(int $showtimeId, array $seatIds, int $holdId, string $now): int
    {
        return $this->seats($showtimeId, $seatIds)
            ->where('status', 'held')
            ->where('hold_id', $holdId)
            ->increment('version', 1, [
                'status' => 'available',
                'hold_id' => null,
                'expires_at' => null,
                'updated_at' => $now,
            ]);
    }

    /** @return list<array{seat_id:int,seat_code:string,seat_type:string,price_vnd:int}> ghế đang `held`, đã khóa */
    public function lockHeldSeatDetails(int $showtimeId, int $holdId): array
    {
        $rows = $this->heldBy($showtimeId, $holdId)
            ->select(['seat_id', 'seat_code_snapshot', 'seat_type_snapshot', 'price_vnd'])
            ->lockForUpdate()
            ->get();

        return array_values(array_map(static fn (object $row): array => [
            'seat_id' => (int) $row->seat_id,
            'seat_code' => (string) $row->seat_code_snapshot,
            'seat_type' => (string) $row->seat_type_snapshot,
            'price_vnd' => (int) $row->price_vnd,
        ], $rows->all()));
    }

    /**
     * `held` của đúng hold → `pending_payment` của đơn; trả số ghế đã đổi.
     *
     * @param list<int> $seatIds
     */
    public function markPendingPayment(
        int $showtimeId,
        array $seatIds,
        int $holdId,
        int $bookingId,
        string $expiresAt,
        string $now
    ): int {
        return $this->seats($showtimeId, $seatIds)
            ->where('status', 'held')
            ->where('hold_id', $holdId)
            ->increment('version', 1, [
                'status' => 'pending_payment',
                'booking_id' => $bookingId,
                'expires_at' => $expiresAt,
                'updated_at' => $now,
            ]);
    }

    /** @return list<int> ghế `pending_payment` của đơn, đã khóa, tăng dần */
    public function lockSeatIdsOfBooking(int $showtimeId, int $bookingId): array
    {
        return self::ids($this->connection->table('showtime_seats')
            ->select('seat_id')
            ->where('showtime_id', $showtimeId)
            ->where('booking_id', $bookingId)
            ->where('status', 'pending_payment')
            ->orderBy('seat_id')
            ->lockForUpdate()
            ->get()
            ->all(), 'seat_id');
    }

    /**
     * `pending_payment` của đúng đơn → `available`; trả số ghế đã đổi.
     *
     * @param list<int> $seatIds
     */
    public function releasePending(int $showtimeId, array $seatIds, int $bookingId, string $now): int
    {
        return $this->seats($showtimeId, $seatIds)
            ->where('status', 'pending_payment')
            ->where('booking_id', $bookingId)
            ->increment('version', 1, [
                'status' => 'available',
                'hold_id' => null,
                'booking_id' => null,
                'expires_at' => null,
                'updated_at' => $now,
            ]);
    }

    /**
     * `pending_payment` của đúng đơn → `sold`; trả số ghế đã đổi.
     *
     * @param list<int> $seatIds
     */
    public function markSold(int $showtimeId, array $seatIds, int $bookingId, string $now): int
    {
        return $this->seats($showtimeId, $seatIds)
            ->where('status', 'pending_payment')
            ->where('booking_id', $bookingId)
            ->increment('version', 1, ['status' => 'sold', 'expires_at' => null, 'updated_at' => $now]);
    }

    private function holds(): Builder
    {
        return $this->connection->table('seat_holds')->select(self::HOLD_COLUMNS);
    }

    private function heldBy(int $showtimeId, int $holdId): Builder
    {
        return $this->connection->table('showtime_seats')
            ->select('seat_id')
            ->where('showtime_id', $showtimeId)
            ->where('hold_id', $holdId)
            ->where('status', 'held')
            ->orderBy('seat_id');
    }

    /** @param list<int> $seatIds */
    private function seats(int $showtimeId, array $seatIds): Builder
    {
        // `whereIn` rỗng chỉ lặng lẽ không khớp: caller truyền tập rỗng là lỗi lập trình.
        if ($seatIds === []) {
            throw new InvalidArgumentException('Danh sách seat_id rỗng.');
        }

        return $this->connection->table('showtime_seats')
            ->where('showtime_id', $showtimeId)
            ->whereIn('seat_id', $seatIds);
    }

    /** @return array<string,mixed>|null */
    private static function row(?object $row): ?array
    {
        return $row === null ? null : (array) $row;
    }

    /**
     * @param array<int,object> $rows
     * @return list<int>
     */
    private static function ids(array $rows, string $column): array
    {
        return array_values(array_map(static fn (object $row): int => (int) $row->{$column}, $rows));
    }
}
