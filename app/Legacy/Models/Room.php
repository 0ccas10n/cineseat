<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use InvalidArgumentException;
use PDO;

/**
 * Room — đọc phòng cho publisher (bước 4 `integration-plan.md`) và đọc/ghi phòng
 * cho trang quản trị phòng (Task 5.3, qua AdminRoomService).
 *
 * Quy tắc:
 * - Hai truy vấn TÁCH BIỆT, không JOIN: `lockById()` khóa dòng phòng (mutex
 *   lịch, theo `docs/database-design.md` mục 6), `findById()` chỉ đọc dùng
 *   cho pre-read trước khi mở transaction. Không có lý do gộp: pre-read phải
 *   chạy NGOÀI transaction (không giữ khóa), còn khóa phải chạy TRONG
 *   transaction.
 * - `lockById()` là **locking read** thật (`FOR UPDATE`). Không nhầm với
 *   plain `SELECT`: chỉ `SELECT ... FOR UPDATE` mới giữ X-lock tới hết
 *   transaction.
 * - Danh sách cột tường minh, KHÔNG `SELECT *`.
 */
final class Room extends Model
{
    /**
     * Phòng theo id (đọc không khóa). `null` = không tồn tại.
     *
     * @return array<string,mixed>|null
     */
    public function findById(int $roomId): ?array
    {
        return $this->fetchOne(
            'SELECT id, cinema_id, code, row_count, col_count, layout_version, is_active
             FROM rooms
             WHERE id = ?
             LIMIT 1',
            [$roomId]
        );
    }

    /**
     * Phòng chọn được trong form tạo suất quản trị: phòng active thuộc rạp active,
     * đúng điều kiện `ShowtimeCreator` chấp nhận. Chỉ đọc, không khóa.
     *
     * shortcut: không phân trang, cần nâng cấp khi số phòng lên vài trăm.
     *
     * @return list<array<string,mixed>>
     */
    public function listActiveForAdmin(): array
    {
        return $this->fetchAll(
            'SELECT r.id, r.code, c.name AS cinema_name
             FROM rooms r
             JOIN cinemas c ON c.id = r.cinema_id
             WHERE r.is_active = 1 AND c.is_active = 1
             ORDER BY c.name ASC, r.code ASC, r.id ASC'
        );
    }

    /**
     * Khóa dòng phòng (mutex lịch) và đọc lại nguồn cần validate.
     *
     * `FOR UPDATE` chỉ có tác dụng bên trong transaction đang mở. Trả về
     * `null` nếu phòng không tồn tại — trường hợp này caller vẫn rollback
     * được, chỉ là không có dòng để khóa.
     *
     * @return array<string,mixed>|null
     */
    public function lockById(int $roomId): ?array
    {
        return $this->fetchOne(
            'SELECT id, cinema_id, code, row_count, col_count, layout_version, is_active
             FROM rooms
             WHERE id = ?
             LIMIT 1
             FOR UPDATE',
            [$roomId]
        );
    }

    // ==============================================================
    // Quản trị phòng (Task 5.3)
    // ==============================================================

    /** Token mới luôn lớn hơn token cũ (kể cả khi đồng hồ DB lùi); NULL cũ thì lấy giờ DB. Cùng công thức Movie. */
    private const NEXT_UPDATED_AT = 'COALESCE(GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND), UTC_TIMESTAMP(6))';

    /**
     * Trang danh sách quản trị (mọi phòng, kể cả inactive), mới tạo trước.
     *
     * @return list<array<string,mixed>>
     */
    public function findAdminPage(int $limit, int $offset): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new InvalidArgumentException('Admin room pagination is outside the supported range.');
        }

        $statement = $this->pdo()->prepare(
            'SELECT r.id, r.code, r.name, r.row_count, r.col_count, r.is_active, r.updated_at,
                    c.name AS cinema_name,
                    (SELECT COUNT(*) FROM seats s WHERE s.room_id = r.id) AS seat_count
             FROM rooms r
             JOIN cinemas c ON c.id = r.cinema_id
             ORDER BY r.id DESC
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
     * Chi tiết quản trị kèm rạp và số ghế (tổng / đang hoạt động). Chỉ đọc.
     *
     * @return array<string,mixed>|null
     */
    public function findAdminById(int $roomId): ?array
    {
        return $this->fetchOne(
            'SELECT r.id, r.cinema_id, c.code AS cinema_code, c.name AS cinema_name,
                    r.code, r.name, r.row_count, r.col_count, r.layout_version, r.is_active,
                    r.created_at, r.updated_at,
                    (SELECT COUNT(*) FROM seats s WHERE s.room_id = r.id) AS seat_count,
                    (SELECT COUNT(*) FROM seats s WHERE s.room_id = r.id AND s.is_active = 1) AS active_seat_count
             FROM rooms r
             JOIN cinemas c ON c.id = r.cinema_id
             WHERE r.id = ?
             LIMIT 1',
            [$roomId]
        );
    }

    /**
     * Khóa dòng phòng `FOR UPDATE` cho sửa tên/mã; caller (AdminRoomService) sở hữu transaction.
     *
     * @return array<string,mixed>|null
     */
    public function lockAdminById(int $roomId): ?array
    {
        return $this->fetchOne(
            'SELECT id, cinema_id, code, name, row_count, col_count, layout_version, is_active, updated_at
             FROM rooms
             WHERE id = ?
             LIMIT 1
             FOR UPDATE',
            [$roomId]
        );
    }

    /**
     * Rạp đang hoạt động cho dropdown tạo phòng. Chỉ đọc, không khóa.
     *
     * shortcut: không phân trang, cần nâng cấp khi số rạp lên vài trăm.
     *
     * @return list<array<string,mixed>>
     */
    public function listActiveCinemasForAdmin(): array
    {
        return $this->fetchAll(
            'SELECT id, code, name
             FROM cinemas
             WHERE is_active = 1
             ORDER BY name ASC, id ASC'
        );
    }

    /**
     * Khóa chia sẻ rạp đang hoạt động trong transaction tạo phòng. `null` = không có hoặc inactive.
     *
     * @return array<string,mixed>|null
     */
    public function lockActiveCinema(int $cinemaId): ?array
    {
        return $this->fetchOne(
            'SELECT id FROM cinemas WHERE id = ? AND is_active = 1 LIMIT 1 FOR SHARE',
            [$cinemaId]
        );
    }

    /**
     * Chèn phòng mới (active, layout_version 1). Trùng `uq_rooms_cinema_code` nổi lên dạng
     * PDOException 1062 để service đổi thành xung đột mã.
     */
    public function insertAdmin(int $cinemaId, string $code, string $name, int $rowCount, int $colCount): int
    {
        $this->execute(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))',
            [$cinemaId, $code, $name, $rowCount, $colCount]
        );

        return (int) $this->lastInsertId();
    }

    /**
     * Chỉ tăng `updated_at` (stale token) sau khi sơ đồ ghế đổi; mọi cột khác không có trong SET.
     * Ràng `updated_at <=> token` như `updateAdminNames`.
     */
    public function touchAdmin(int $roomId, ?string $expectedUpdatedAt): int
    {
        return $this->execute(
            'UPDATE rooms SET updated_at = ' . self::NEXT_UPDATED_AT . '
             WHERE id = ? AND updated_at <=> ?',
            [$roomId, $expectedUpdatedAt]
        );
    }

    /**
     * Chỉ ghi `code` và `name`; kích thước, layout_version, is_active và rạp không có trong SET.
     * Ràng `updated_at <=> token` để writer ngoài protocol khóa cũng không lọt.
     */
    public function updateAdminNames(int $roomId, ?string $expectedUpdatedAt, string $code, string $name): int
    {
        return $this->execute(
            'UPDATE rooms
             SET code = ?, name = ?, updated_at = ' . self::NEXT_UPDATED_AT . '
             WHERE id = ? AND updated_at <=> ?',
            [$code, $name, $roomId, $expectedUpdatedAt]
        );
    }
}