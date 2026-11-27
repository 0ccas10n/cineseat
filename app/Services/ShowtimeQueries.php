<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * Câu SQL dùng chung của vòng đời suất chiếu (Creator, Updater, Publisher, Canceller) trên connection
 * được tiêm — thay 1:1 các method của `Legacy\Models\{Showtime,Room,Movie}` (P6 T8–T9).
 *
 * Không mở/đóng transaction: service sở hữu transaction và quyết định thứ tự khóa. Ghi bằng query
 * builder cơ sở nên Laravel không tự đặt `updated_at`. Cột tường minh, không `SELECT *`; dòng trả về
 * dạng mảng như model cũ, kiểu số theo driver (caller tự ép).
 */
final class ShowtimeQueries
{
    /** Cột của dòng suất đã khóa: đủ cho validate, overlap, snapshot và token. */
    private const SHOWTIME_LOCK_COLUMNS = [
        'id', 'room_id', 'movie_id', 'status',
        'starts_at', 'ends_at', 'occupied_until',
        'sales_open_at', 'sales_close_at',
        'movie_title_snapshot', 'duration_minutes_snapshot',
        'cleanup_minutes', 'layout_version', 'format', 'language',
        'updated_at',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Pre-read suất chỉ để biết khóa phòng nào; chạy NGOÀI transaction, không khóa. Mọi quyết định
     * thật đọc lại dưới khóa ở `lockShowtime()`.
     *
     * @return array<string,mixed>|null
     */
    public function findRoomId(int $showtimeId): ?array
    {
        return $this->one($this->connection->table('showtimes')->select(['id', 'room_id'])->where('id', $showtimeId));
    }

    /**
     * Khóa dòng phòng `FOR UPDATE` (mutex xếp lịch). Truy vấn riêng, không JOIN.
     *
     * @return array<string,mixed>|null
     */
    public function lockRoom(int $roomId): ?array
    {
        return $this->one($this->connection->table('rooms')
            ->select(['id', 'cinema_id', 'code', 'row_count', 'col_count', 'layout_version', 'is_active'])
            ->where('id', $roomId)
            ->lockForUpdate());
    }

    /**
     * Khóa dòng suất `FOR UPDATE`; không JOIN để không khóa thêm ngoài thứ tự của service.
     *
     * @return array<string,mixed>|null
     */
    public function lockShowtime(int $showtimeId): ?array
    {
        return $this->one($this->connection->table('showtimes')
            ->select(self::SHOWTIME_LOCK_COLUMNS)
            ->where('id', $showtimeId)
            ->lockForUpdate());
    }

    /**
     * Rạp của phòng, đọc thường không khóa.
     *
     * @return array<string,mixed>|null
     */
    public function findCinema(int $cinemaId): ?array
    {
        return $this->one($this->connection->table('cinemas')->select(['id', 'timezone', 'is_active'])->where('id', $cinemaId));
    }

    /**
     * Phim theo id bất kể status, đọc thường không khóa (Updater: suất draft tồn tại thì archive phim
     * đã bị chặn).
     *
     * @return array<string,mixed>|null
     */
    public function findMovie(int $movieId): ?array
    {
        return $this->one($this->movieSnapshot($movieId));
    }

    /**
     * Phim cho snapshot của suất mới, khóa `FOR SHARE` tới hết transaction (sau khóa phòng, thứ tự
     * room → movie) để archive/sửa phim không chen giữa lúc kiểm `published` và lúc INSERT.
     *
     * @return array<string,mixed>|null
     */
    public function lockMovieForSnapshot(int $movieId): ?array
    {
        return $this->one($this->movieSnapshot($movieId)->lock('for share'));
    }

    /** Đồng hồ DB `Y-m-d H:i:s.uuuuuu` UTC, đọc bằng statement mới (sau khi đã có khóa). */
    public function dbNow(): string
    {
        return (string) $this->connection->selectOne('select UTC_TIMESTAMP(6) as now_utc')->now_utc;
    }

    /**
     * Suất khác trùng khoảng chiếm trong cùng phòng, nửa mở:
     * `other.starts_at < occupiedUntil AND other.occupied_until > startsAt`, mọi status trừ `cancelled`.
     * Plain SELECT dưới READ COMMITTED; tuần tự hóa nhờ khóa phòng bên ngoài.
     *
     * @return list<array<string,mixed>>
     */
    public function findOverlapping(int $showtimeId, int $roomId, string $occupiedUntil, string $startsAt): array
    {
        return $this->all($this->connection->table('showtimes')
            ->select(['id', 'status', 'starts_at', 'occupied_until'])
            ->where('room_id', $roomId)
            ->where('id', '<>', $showtimeId)
            ->where('status', '<>', 'cancelled')
            ->where('starts_at', '<', $occupiedUntil)
            ->where('occupied_until', '>', $startsAt)
            ->orderBy('starts_at')
            ->orderBy('id'));
    }

    public function countInventory(int $showtimeId): int
    {
        return $this->connection->table('showtime_seats')->where('showtime_id', $showtimeId)->count();
    }

    public function countHolds(int $showtimeId): int
    {
        return $this->connection->table('seat_holds')->where('showtime_id', $showtimeId)->count();
    }

    public function countBookings(int $showtimeId): int
    {
        return $this->connection->table('bookings')->where('showtime_id', $showtimeId)->count();
    }

    /**
     * Chèn một suất `draft` (status ghi tường minh), trả id mới. Mốc thời gian đã là UTC DATETIME(6).
     *
     * @param array<string,mixed> $row
     */
    public function insertDraft(array $row): int
    {
        $now = $this->connection->raw('UTC_TIMESTAMP(6)');

        return (int) $this->connection->table('showtimes')->insertGetId([
            'movie_id' => $row['movie_id'],
            'room_id' => $row['room_id'],
            'starts_at' => $row['starts_at'],
            'ends_at' => $row['ends_at'],
            'occupied_until' => $row['occupied_until'],
            'sales_open_at' => $row['sales_open_at'],
            'sales_close_at' => $row['sales_close_at'],
            'movie_title_snapshot' => $row['movie_title_snapshot'],
            'duration_minutes_snapshot' => $row['duration_minutes_snapshot'],
            'cleanup_minutes' => $row['cleanup_minutes'],
            'layout_version' => $row['layout_version'],
            'format' => $row['format'],
            'language' => $row['language'],
            'status' => 'draft',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Ghi lịch mới cho suất `draft` khi token còn khớp. Token mới
     * `GREATEST(UTC_TIMESTAMP(6), updated_at + 1µs)` luôn lớn hơn token cũ nên khớp dòng là đổi dòng.
     *
     * @param array{starts_at:string,ends_at:string,occupied_until:string,sales_open_at:string,
     *              sales_close_at:string,format:string,language:string,cleanup_minutes:int} $row
     */
    public function updateDraftSchedule(int $showtimeId, int $roomId, string $expectedUpdatedAt, array $row): int
    {
        return $this->connection->table('showtimes')
            ->where('id', $showtimeId)
            ->where('room_id', $roomId)
            ->where('status', 'draft')
            ->where('updated_at', $expectedUpdatedAt)
            ->update([
                'starts_at' => $row['starts_at'],
                'ends_at' => $row['ends_at'],
                'occupied_until' => $row['occupied_until'],
                'sales_open_at' => $row['sales_open_at'],
                'sales_close_at' => $row['sales_close_at'],
                'format' => $row['format'],
                'language' => $row['language'],
                'cleanup_minutes' => $row['cleanup_minutes'],
                'updated_at' => $this->connection->raw('GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND)'),
            ]);
    }

    private function movieSnapshot(int $movieId): Builder
    {
        return $this->connection->table('movies')->select(['id', 'title', 'duration_minutes', 'status'])->where('id', $movieId);
    }

    /** @return array<string,mixed>|null */
    private function one(Builder $query): ?array
    {
        $row = $query->first();

        return $row === null ? null : (array) $row;
    }

    /** @return list<array<string,mixed>> */
    private function all(Builder $query): array
    {
        return array_map(static fn (object $row): array => (array) $row, $query->get()->all());
    }
}
