<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/**
 * Showtime — truy vấn suất chiếu.
 *
 * Quy tắc cho `findBookableById()` (Task 4.3 phần consumer):
 * - Điều kiện khớp `PublicCatalogService::bookableShowtimesOfMovie()` (Task 4.2) để suất hiện
 *   ở lịch chiếu thì mở được sơ đồ: `status = 'open'`,
     `sales_open_at <= $asOf < sales_close_at`, `starts_at > $asOf`.
 * - Mốc sales NULL KHÔNG đủ điều kiện — không xác định được mốc mở/đóng bán
     thì không phục vụ sơ đồ.
 * - Suất phải thuộc phim `published`: phim `draft`/`archived` coi như không
     tồn tại với người dùng (trả `null` ⇒ controller trả 404).
 * - `$asOf` do caller truyền vào, KHÔNG tự đọc đồng hồ; chuẩn hoá sang UTC khi
     bind (schema lưu UTC), KHÔNG đổi timezone toàn cục.
 * - Chỉ trả cột công khai để hiển thị. KHÔNG trả `hold_id`/`booking_id`.
 * - Danh sách cột tường minh, KHÔNG `SELECT *`.
 */
final class Showtime extends Model
{
    /** Format bind cho cột DATETIME(6). */
    private const SQL_DATETIME = 'Y-m-d H:i:s.u';

    /**
     * Trang danh sách quản trị, không áp dụng điều kiện bán/public.
     *
     * `$limit` có thể lớn hơn `per_page` một đơn vị để controller dò
     * `has_more`. Bind LIMIT/OFFSET bằng PDO::PARAM_INT để MySQL không nhận
     * chúng như chuỗi và để giữ toàn bộ input ngoài câu SQL.
     *
     * @return list<array<string,mixed>>
     */
    public function findAdminPage(int $limit, int $offset): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new InvalidArgumentException('Admin showtime pagination is outside the supported range.');
        }

        $statement = $this->pdo()->prepare(
            'SELECT s.id, s.movie_id, s.movie_title_snapshot, s.room_id,
                    c.name AS cinema_name, r.code AS room_code,
                    s.starts_at, s.ends_at, s.occupied_until,
                    s.sales_open_at, s.sales_close_at,
                    s.format, s.language, s.status, s.updated_at
             FROM showtimes s
             JOIN rooms r ON r.id = s.room_id
             JOIN cinemas c ON c.id = r.cinema_id
             ORDER BY s.starts_at DESC, s.id DESC
             LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();

        /** @var list<array<string,mixed>> $rows */
        $rows = $statement->fetchAll();
        return $rows;
    }

    /**
     * Chi tiết một suất cho quản trị, không áp dụng điều kiện bán/public.
     *
     * @return array<string,mixed>|null
     */
    public function findAdminById(int $showtimeId): ?array
    {
        return $this->fetchOne(
            'SELECT s.id, s.movie_id, s.movie_title_snapshot, s.room_id,
                    c.name AS cinema_name, r.code AS room_code,
                    s.starts_at, s.ends_at, s.occupied_until,
                    s.sales_open_at, s.sales_close_at,
                    s.format, s.language, s.status, s.updated_at,
                    s.duration_minutes_snapshot, s.cleanup_minutes,
                    s.layout_version, s.created_at
             FROM showtimes s
             JOIN rooms r ON r.id = s.room_id
             JOIN cinemas c ON c.id = r.cinema_id
             WHERE s.id = ?
             LIMIT 1',
            [$showtimeId]
        );
    }

    /**
     * Suất chiếu đang bán được theo id, hoặc null nếu không hợp lệ.
     *
     * JOIN `movies` để kiểm phim còn published, `rooms`/`cinemas` chỉ để lấy
     * tên hiển thị. KHÔNG đụng `showtime_seats`/`price_rules` (Model ghế lo
     * riêng).
     *
     * @return array<string,mixed>|null
     */
    public function findBookableById(int $showtimeId, DateTimeImmutable $asOf): ?array
    {
        $asOfUtc = $asOf->setTimezone(new DateTimeZone('UTC'))->format(self::SQL_DATETIME);

        return $this->fetchOne(
            'SELECT s.id, s.movie_title_snapshot, s.starts_at,
                    s.format, s.language, s.duration_minutes_snapshot,
                    r.code AS room_code, r.name AS room_name,
                    c.name AS cinema_name
             FROM showtimes s
             JOIN movies m ON m.id = s.movie_id
             JOIN rooms r ON r.id = s.room_id
             JOIN cinemas c ON c.id = r.cinema_id
             WHERE s.id = ?
               AND m.status = ?
               AND s.status = ?
               AND s.sales_open_at IS NOT NULL
               AND s.sales_open_at <= ?
               AND s.sales_close_at IS NOT NULL
               AND s.sales_close_at > ?
               AND s.starts_at > ?',
            [$showtimeId, 'published', 'open', $asOfUtc, $asOfUtc, $asOfUtc]
        );
    }

    // ==============================================================
    // Publisher / Canceller
    // ==============================================================

    /**
     * Pre-read suất: chỉ cần `room_id` để biết khóa phòng nào.
     *
     * Cố ý đọc TỐI THIỂU và KHÔNG khóa: bước này chạy TRƯỚC `SET TRANSACTION`
     * / `BEGIN` để xử lý `NOT_FOUND` mà không mở transaction, và để không giữ
     * khóa nào vô ích. Đây chỉ là dữ kiện định vị; mọi quyết định thật đều đọc
     * lại dưới khóa ở `lockById()`.
     *
     * @return array<string,mixed>|null
     */
    public function findRoomId(int $showtimeId): ?array
    {
        return $this->fetchOne(
            'SELECT id, room_id
             FROM showtimes
             WHERE id = ?
             LIMIT 1',
            [$showtimeId]
        );
    }

    /**
     * Khóa dòng suất và đọc lại nguồn cần validate + dùng cho overlap.
     *
     * `FOR UPDATE` là **locking read** thật, giữ X-lock tới hết transaction —
     * đây là điều làm `publish()` idempotent khi hai request cùng suất chạy
     * song song. Truy vấn RIÊNG, không JOIN `rooms`/`movies`/`cinemas`: khóa
     * phòng đã làm riêng và khóa thêm ngoài ý muốn sẽ mở đường deadlock.
     *
     * Cột `updated_at` đọc kèm để caller có thể phát hiện writer lạ đã đụng
     * dòng (dùng cho thông điệp khi phòng bị đổi).
     *
     * @return array<string,mixed>|null
     */
    public function lockById(int $showtimeId): ?array
    {
        return $this->fetchOne(
            'SELECT id, room_id, movie_id, status,
                    starts_at, ends_at, occupied_until,
                    sales_open_at, sales_close_at,
                    movie_title_snapshot, duration_minutes_snapshot,
                    cleanup_minutes, layout_version, format, language,
                    updated_at
             FROM showtimes
             WHERE id = ?
             LIMIT 1
             FOR UPDATE',
            [$showtimeId]
        );
    }

    /**
     * Số dòng inventory đã có của suất.
     *
     * Dùng cho nhánh replay: `draft` có dòng là dữ liệu bất nhất (lần publish
     * trước đã chết giữa chừng), `open` không có dòng thì cũng bất nhất.
     */
    public function countInventory(int $showtimeId): int
    {
        return (int) $this->fetchOne(
            'SELECT COUNT(*) AS n
             FROM showtime_seats
             WHERE showtime_id = ?',
            [$showtimeId]
        )['n'];
    }

    /**
     * Suất khác TRÙNG khoảng chiếm trong cùng phòng.
     *
     * Công thức nửa mở đúng hợp đồng (`docs/database-design.md` mục A.2):
     * `other.starts_at < current.occupied_until AND other.occupied_until > current.starts_at`.
     * ⇒ Hai khoảng TIẾP GIÁP (`current.ends_at == other.starts_at`, hoặc
     * `current.occupied_until == other.starts_at`) KHÔNG trùng.
     *
     * `status <> 'cancelled'` — `closed`/`completed`/`open`/`draft` đều vẫn
     * chiếm phòng. Bỏ chính showtime đang publish khỏi tập ứng viên.
     *
     * Đây là **plain consistent SELECT**, KHÔNG phải locking read: đọc dưới
     * READ COMMITTED nên thấy đúng trạng thái commit mới nhất tại thời điểm
     * statement chạy. Tuần tự hoá tới đâu là do khóa phòng bên ngoài quyết
     * định, KHÔNG phải do câu này. Vì vậy writer không tuân thủ protocol
     * (không khóa phòng) vẫn có thể chen một suất trùng giữa lần đọc này và
     * lúc commit — đó là giới hạn đã biết, ghi ở docblock publisher.
     *
     * @return list<array<string,mixed>>
     */
    public function findOverlapping(int $showtimeId, int $roomId, string $occupiedUntil, string $startsAt): array
    {
        return $this->fetchAll(
            'SELECT id, status, starts_at, occupied_until
             FROM showtimes
             WHERE room_id = ?
               AND id <> ?
               AND status <> ?
               AND starts_at < ?
               AND occupied_until > ?
             ORDER BY starts_at ASC, id ASC',
            [$roomId, $showtimeId, 'cancelled', $occupiedUntil, $startsAt]
        );
    }

    /**
     * Chuyển `draft` → `open`. Trả số dòng bị ảnh hưởng (0 = không còn draft).
     *
     * KHÔNG `FOR UPDATE` ở đây: dòng đã bị khóa X bởi `lockById()` trong
     * cùng transaction, khóa lần nữa là thừa.
     */
    public function markOpen(int $showtimeId): int
    {
        return $this->execute(
            'UPDATE showtimes
             SET status = ?, updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND status = ?',
            ['open', $showtimeId, 'draft']
        );
    }

    /** Chuyển đúng một suất `draft` sang `cancelled`. */
    public function markCancelled(int $showtimeId): int
    {
        return $this->execute(
            'UPDATE showtimes
             SET status = ?, updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND status = ?',
            ['cancelled', $showtimeId, 'draft']
        );
    }

    // ==============================================================
    // Updater (ShowtimeUpdater)
    // ==============================================================

    /** Số giữ ghế tham chiếu suất; draft hợp lệ phải bằng 0. */
    public function countHolds(int $showtimeId): int
    {
        return (int) $this->fetchOne(
            'SELECT COUNT(*) AS n
             FROM seat_holds
             WHERE showtime_id = ?',
            [$showtimeId]
        )['n'];
    }

    /** Số booking tham chiếu suất; draft hợp lệ phải bằng 0. */
    public function countBookings(int $showtimeId): int
    {
        return (int) $this->fetchOne(
            'SELECT COUNT(*) AS n
             FROM bookings
             WHERE showtime_id = ?',
            [$showtimeId]
        )['n'];
    }

    /**
     * Ghi lịch mới cho một suất `draft`, chỉ khi token `updated_at` còn khớp.
     *
     * Token mới là `GREATEST(UTC_TIMESTAMP(6), updated_at + 1µs)`: luôn lớn hơn
     * token cũ kể cả khi đồng hồ DB lùi hoặc token cũ nằm ở tương lai, nên
     * UPDATE khớp dòng thì luôn đổi dòng ⇒ `rowCount() === 1`. `updated_at`
     * trong biểu thức là giá trị CŨ vì MySQL chưa gán cột này ở thời điểm đó.
     *
     * @param array{starts_at:string,ends_at:string,occupied_until:string,sales_open_at:string,
     *              sales_close_at:string,format:string,language:string,cleanup_minutes:int} $row
     */
    public function updateDraftSchedule(int $showtimeId, int $roomId, string $expectedUpdatedAt, array $row): int
    {
        return $this->execute(
            'UPDATE showtimes
             SET starts_at = ?, ends_at = ?, occupied_until = ?,
                 sales_open_at = ?, sales_close_at = ?,
                 format = ?, language = ?, cleanup_minutes = ?,
                 updated_at = GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND)
             WHERE id = ? AND room_id = ? AND status = ? AND updated_at = ?',
            [
                $row['starts_at'],
                $row['ends_at'],
                $row['occupied_until'],
                $row['sales_open_at'],
                $row['sales_close_at'],
                $row['format'],
                $row['language'],
                $row['cleanup_minutes'],
                $showtimeId,
                $roomId,
                'draft',
                $expectedUpdatedAt,
            ]
        );
    }

    // ==============================================================
    // Creator (ShowtimeCreator)
    // ==============================================================

    /**
     * Chèn một suất `draft`, trả `showtimes.id` mới.
     *
     * Danh sách cột tường minh; mọi mốc thời gian đã là UTC `DATETIME(6)`
     * do `ShowtimeCreator` chuẩn hoá — ở đây KHÔNG dịch timezone lần nữa.
     *
     * `status` ghi tường minh `'draft'`: hợp đồng của creator là "tạo draft",
     * nên phải nói ra chứ không im lặng nhờ DEFAULT của cột.
     *
     * `created_at`/`updated_at` lấy `UTC_TIMESTAMP(6)` của DB để cùng múi giờ
     * với các mốc caller truyền vào (đều UTC).
     *
     * `layout_version` chụp từ `rooms.layout_version` dưới khóa: suất gắn với
     * layout phòng tại lúc tạo, đúng như `movie_title_snapshot`.
     *
     * @param array<string,mixed> $row
     */
    public function insertDraft(array $row): int
    {
        $this->execute(
            'INSERT INTO showtimes (
                 movie_id, room_id, starts_at, ends_at, occupied_until,
                 sales_open_at, sales_close_at,
                 movie_title_snapshot, duration_minutes_snapshot,
                 cleanup_minutes, layout_version, format, language, status,
                 created_at, updated_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))',
            [
                $row['movie_id'],
                $row['room_id'],
                $row['starts_at'],
                $row['ends_at'],
                $row['occupied_until'],
                $row['sales_open_at'],
                $row['sales_close_at'],
                $row['movie_title_snapshot'],
                $row['duration_minutes_snapshot'],
                $row['cleanup_minutes'],
                $row['layout_version'],
                $row['format'],
                $row['language'],
                self::draftStatus(),
            ]
        );

        return (int) $this->lastInsertId();
    }

    private static function draftStatus(): string
    {
        return 'draft';
    }
}
