<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * Câu SQL dùng chung của vòng đời suất chiếu (Creator, Updater, Publisher, Canceller) trên connection
 * được tiêm — thay 1:1 các method của model PDO suất chiếu, phòng và phim cũ (P6 T8–T9).
 *
 * Không mở/đóng transaction: service sở hữu transaction và quyết định thứ tự khóa. Ghi bằng query
 * builder cơ sở nên Laravel không tự đặt `updated_at`. Cột tường minh, không `SELECT *`; dòng trả về
 * dạng mảng như model cũ, kiểu số theo driver (caller tự ép). Kèm các câu đọc cho trang/API quản trị suất.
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

    /** 11 tham số mỗi dòng inventory ⇒ 11.000 placeholder mỗi câu, dưới giới hạn 65.535 của native prepare. */
    public const INVENTORY_CHUNK_ROWS = 1000;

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

    /**
     * Khóa dòng rạp `FOR UPDATE` (Publisher: room → showtime → cinema → movie).
     *
     * @return array<string,mixed>|null
     */
    public function lockCinema(int $cinemaId): ?array
    {
        return $this->one($this->connection->table('cinemas')
            ->select(['id', 'timezone', 'is_active'])
            ->where('id', $cinemaId)
            ->lockForUpdate());
    }

    /**
     * Khóa dòng phim `FOR UPDATE` (sau rạp).
     *
     * @return array<string,mixed>|null
     */
    public function lockMovie(int $movieId): ?array
    {
        return $this->one($this->connection->table('movies')->select(['id', 'status'])->where('id', $movieId)->lockForUpdate());
    }

    /**
     * Toàn bộ ghế của phòng (kể cả inactive), theo `id`; cột số ép int một chỗ để mọi quyết định sau đó
     * không phụ thuộc driver.
     *
     * @return list<array<string,mixed>>
     */
    public function seatsOfRoom(int $roomId): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'room_id' => (int) $row['room_id'],
            'seat_type_id' => (int) $row['seat_type_id'],
            'code' => (string) $row['code'],
            'row_label' => (string) $row['row_label'],
            'row_index' => (int) $row['row_index'],
            'col_index' => (int) $row['col_index'],
            'is_active' => (int) $row['is_active'],
        ], $this->all($this->connection->table('seats')
            ->select(['id', 'room_id', 'seat_type_id', 'code', 'row_label', 'row_index', 'col_index', 'is_active'])
            ->where('room_id', $roomId)
            ->orderBy('id')));
    }

    /**
     * Loại ghế theo id (một statement cho mọi loại).
     *
     * @param list<int> $ids
     * @return list<array<string,mixed>>
     */
    public function seatTypes(array $ids): array
    {
        return $this->all($this->connection->table('seat_types')->select(['id', 'name', 'is_active'])->whereIn('id', $ids));
    }

    /**
     * Chèn inventory bằng câu INSERT nhiều dòng, chia lô `INVENTORY_CHUNK_ROWS`; trả tổng số dòng đã chèn. available/blocked: `hold_id`/`booking_id`/`expires_at`
     * NULL và `version` 1 ghi literal trong mỗi tuple. Đọc theo TÊN cột nên lệch thứ tự key không làm lệch cột.
     *
     * @param list<array<string,mixed>> $rows
     */
    public function insertInventory(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $columns = [
            'showtime_id', 'seat_id', 'room_id', 'seat_type_id',
            'seat_code_snapshot', 'row_label_snapshot', 'col_index_snapshot',
            'row_index_snapshot', 'seat_type_snapshot', 'price_vnd', 'status',
        ];
        $tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ', 1, NULL, NULL, NULL, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))';
        $sql = 'insert into `showtime_seats` (`' . implode('`, `', $columns) . '`, `version`, `hold_id`, `booking_id`, `expires_at`, `created_at`, `updated_at`) values ';

        // Native prepare giới hạn 65.535 placeholder mỗi câu: chia lô, vẫn trong transaction của caller.
        $inserted = 0;
        foreach (array_chunk($rows, self::INVENTORY_CHUNK_ROWS) as $chunk) {
            $params = [];
            foreach ($chunk as $row) {
                foreach ($columns as $column) {
                    if (!array_key_exists($column, $row)) {
                        throw new InvalidArgumentException("insertInventory thiếu cột '{$column}'.");
                    }
                    $params[] = $row[$column];
                }
            }
            $inserted += $this->connection->affectingStatement($sql . implode(', ', array_fill(0, count($chunk), $tuple)), $params);
        }

        return $inserted;
    }

    /** `draft` → `open`; số dòng bị ảnh hưởng (0 = không còn draft). Dòng đã khóa X ở `lockShowtime()`. */
    public function markOpen(int $showtimeId): int
    {
        return $this->setStatusFromDraft($showtimeId, 'open');
    }

    /** `draft` → `cancelled`; số dòng bị ảnh hưởng. */
    public function markCancelled(int $showtimeId): int
    {
        return $this->setStatusFromDraft($showtimeId, 'cancelled');
    }

    // ==============================================================
    // Đọc cho trang/API quản trị (không khóa)
    // ==============================================================

    /**
     * Trang danh sách suất quản trị, không áp dụng điều kiện bán/public.
     *
     * @return list<array<string,mixed>>
     */
    public function adminPage(int $limit, int $offset): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new InvalidArgumentException('Admin showtime pagination is outside the supported range.');
        }

        return $this->all($this->adminRows()
            ->orderByDesc('s.starts_at')
            ->orderByDesc('s.id')
            ->limit($limit)
            ->offset($offset));
    }

    /**
     * Chi tiết một suất cho quản trị.
     *
     * @return array<string,mixed>|null
     */
    public function adminDetail(int $showtimeId): ?array
    {
        return $this->one($this->adminRows()
            ->addSelect(['s.duration_minutes_snapshot', 's.cleanup_minutes', 's.layout_version', 's.created_at'])
            ->where('s.id', $showtimeId));
    }

    /**
     * Phim chọn được trong form tạo suất: chỉ `published`, đúng điều kiện Creator chấp nhận.
     * shortcut: không phân trang, cần nâng cấp khi danh mục phim lên vài trăm.
     *
     * @return list<array<string,mixed>>
     */
    public function publishedMoviesForAdmin(): array
    {
        return $this->all($this->connection->table('movies')
            ->select(['id', 'title', 'duration_minutes'])
            ->where('status', 'published')
            ->orderBy('title')
            ->orderBy('id'));
    }

    /**
     * Phòng chọn được trong form tạo suất: phòng active thuộc rạp active.
     * shortcut: không phân trang, cần nâng cấp khi số phòng lên vài trăm.
     *
     * @return list<array<string,mixed>>
     */
    public function activeRoomsForAdmin(): array
    {
        return $this->all($this->connection->table('rooms as r')
            ->join('cinemas as c', 'c.id', '=', 'r.cinema_id')
            ->select(['r.id', 'r.code', 'c.name as cinema_name'])
            ->where('r.is_active', 1)
            ->where('c.is_active', 1)
            ->orderBy('c.name')
            ->orderBy('r.code')
            ->orderBy('r.id'));
    }

    /**
     * Suất mọi trạng thái của một rạp chiếm phòng trong nửa mở [`$fromUtc`, `$toUtc`), kể cả suất bắt đầu trước
     * `$fromUtc` còn lấn sang; sắp theo phòng rồi giờ bắt đầu.
     *
     * @return list<array<string,mixed>>
     */
    public function adminDay(int $cinemaId, string $fromUtc, string $toUtc): array
    {
        return $this->all($this->adminRows()
            ->where('r.cinema_id', $cinemaId)
            ->where('s.starts_at', '<', $toUtc)
            ->where('s.occupied_until', '>', $fromUtc)
            ->orderBy('s.room_id')
            ->orderBy('s.starts_at')
            ->orderBy('s.id'));
    }

    /**
     * Phòng hiện trên lịch của một rạp: phòng đang hoạt động và phòng đã tắt nhưng còn suất trong `$roomIds`.
     *
     * @param list<int> $roomIds
     * @return list<array{id:int,code:string,name:string}>
     */
    public function adminCinemaRooms(int $cinemaId, array $roomIds): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'code' => (string) $row['code'], 'name' => (string) $row['name'],
        ], $this->all($this->connection->table('rooms')
            ->select(['id', 'code', 'name'])
            ->where('cinema_id', $cinemaId)
            ->where(fn (Builder $query) => $query->where('is_active', 1)->orWhereIn('id', $roomIds))
            ->orderBy('code')
            ->orderBy('id')));
    }

    private function adminRows(): Builder
    {
        return $this->connection->table('showtimes as s')
            ->join('rooms as r', 'r.id', '=', 's.room_id')
            ->join('cinemas as c', 'c.id', '=', 'r.cinema_id')
            ->select([
                's.id', 's.movie_id', 's.movie_title_snapshot', 's.room_id',
                'c.name as cinema_name', 'r.code as room_code',
                's.starts_at', 's.ends_at', 's.occupied_until',
                's.sales_open_at', 's.sales_close_at',
                's.format', 's.language', 's.status', 's.updated_at',
            ]);
    }

    private function setStatusFromDraft(int $showtimeId, string $status): int
    {
        return $this->connection->table('showtimes')
            ->where('id', $showtimeId)
            ->where('status', 'draft')
            ->update(['status' => $status, 'updated_at' => $this->connection->raw('UTC_TIMESTAMP(6)')]);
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
