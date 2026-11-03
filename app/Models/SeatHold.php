<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/**
 * SeatHold — bảng `seat_holds` (một lần giữ một tập ghế của một suất).
 *
 * Quy tắc:
 * - Mọi method `lock*` là locking read (`FOR UPDATE`) và chỉ có nghĩa trong
 *   transaction của HoldService, SAU khi đã khóa hàng `showtimes` (mutex suất,
 *   `docs/database-design.md` mục 6).
 * - Thời gian luôn do caller truyền vào (DB now đọc sau khóa), không tự đọc đồng hồ.
 * - Không xóa hàng: đổi trạng thái bằng UPDATE có điều kiện trạng thái cũ.
 * - Danh sách cột tường minh, KHÔNG `SELECT *`.
 */
final class SeatHold extends Model
{
    private const COLUMNS = 'id, public_code, session_id, showtime_id, status,
                    expires_at, hard_expires_at, created_at, updated_at';

    /** @param array{publicCode:string,sessionId:int,showtimeId:int,expiresAt:string,hardExpiresAt:string,now:string} $row */
    public function insertActive(array $row): int
    {
        $this->execute(
            "INSERT INTO seat_holds (public_code, session_id, showtime_id, status,
                                     expires_at, hard_expires_at, created_at, updated_at)
             VALUES (?, ?, ?, 'active', ?, ?, ?, ?)",
            [
                $row['publicCode'],
                $row['sessionId'],
                $row['showtimeId'],
                $row['expiresAt'],
                $row['hardExpiresAt'],
                $row['now'],
                $row['now'],
            ]
        );

        return (int) $this->lastInsertId();
    }

    /**
     * Hold active của session trên suất (tối đa một nhờ UQ `active_session_id`).
     *
     * @return array<string,mixed>|null
     */
    public function lockActiveBySessionShowtime(int $sessionId, int $showtimeId): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . '
             FROM seat_holds
             WHERE showtime_id = ? AND active_session_id = ?
             LIMIT 1
             FOR UPDATE',
            [$showtimeId, $sessionId]
        );
    }

    /**
     * Đọc không khóa theo mã công khai — chỉ để biết suất cần khóa trước; caller
     * phải đọc lại bằng `lockByPublicCode` sau khi khóa suất.
     *
     * @return array<string,mixed>|null
     */
    public function findByPublicCode(string $publicCode): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM seat_holds WHERE public_code = ? LIMIT 1',
            [$publicCode]
        );
    }

    /** @return array<string,mixed>|null */
    public function lockByPublicCode(string $publicCode): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM seat_holds WHERE public_code = ? LIMIT 1 FOR UPDATE',
            [$publicCode]
        );
    }

    /**
     * Hold active còn hạn của session trên suất; đọc không khóa, không ghi.
     *
     * @return array<string,mixed>|null
     */
    public function findCurrent(int $sessionId, int $showtimeId, string $now): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . '
             FROM seat_holds
             WHERE showtime_id = ? AND active_session_id = ? AND expires_at > ?
             LIMIT 1',
            [$showtimeId, $sessionId, $now]
        );
    }

    /**
     * Hold active đã tới hạn của suất, id tăng dần (thứ tự khóa chuẩn).
     *
     * @return list<array<string,mixed>>
     */
    public function lockDueActive(int $showtimeId, string $now): array
    {
        return $this->fetchAll(
            "SELECT " . self::COLUMNS . "
             FROM seat_holds
             WHERE showtime_id = ? AND status = 'active' AND expires_at <= ?
             ORDER BY id ASC
             FOR UPDATE",
            [$showtimeId, $now]
        );
    }

    /**
     * Suất đang có hold active tới hạn — đọc không khóa, chỉ để CLI biết suất nào
     * cần khóa; việc thu hồi đọc lại dưới khóa suất.
     *
     * @return list<int>
     */
    public function findShowtimesWithDueHolds(string $now, int $limit): array
    {
        $statement = $this->pdo()->prepare(
            "SELECT DISTINCT showtime_id
             FROM seat_holds
             WHERE status = 'active' AND expires_at <= :now
             ORDER BY showtime_id ASC
             LIMIT :limit"
        );
        $statement->bindValue(':now', $now);
        $statement->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $statement->execute();

        return array_map(static fn (array $row): int => (int) $row['showtime_id'], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** Đổi trạng thái nếu hàng còn ở `$from`; trả số hàng đổi (0 hoặc 1). */
    public function markStatus(int $holdId, string $from, string $to, string $now): int
    {
        return $this->execute(
            'UPDATE seat_holds SET status = ?, updated_at = ? WHERE id = ? AND status = ?',
            [$to, $now, $holdId, $from]
        );
    }
}
