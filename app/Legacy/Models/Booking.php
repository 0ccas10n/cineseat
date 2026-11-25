<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use InvalidArgumentException;
use PDO;

/** Các locking read chỉ dùng trong transaction đã khóa suất rồi hold. */
final class Booking extends Model
{
    private const COLUMNS = 'id, public_code, user_id, session_id, showtime_id, hold_id,
                    customer_name, customer_email, customer_phone, subtotal_vnd, discount_vnd,
                    total_vnd, currency, status, expires_at, confirmed_at, confirmed_payment_id,
                    version, created_at, updated_at';

    /**
     * @param array{publicCode:string,userId:int,sessionId:int,showtimeId:int,holdId:int,
     *              customerName:string,customerEmail:string,customerPhone:?string,
     *              subtotalVnd:int,expiresAt:string,now:string} $row
     */
    public function insertPending(array $row): int
    {
        $this->execute(
            "INSERT INTO bookings (public_code, user_id, session_id, showtime_id, hold_id,
                                   customer_name, customer_email, customer_phone, subtotal_vnd,
                                   discount_vnd, total_vnd, status, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 'pending_payment', ?, ?, ?)",
            [
                $row['publicCode'], $row['userId'], $row['sessionId'], $row['showtimeId'], $row['holdId'],
                $row['customerName'], $row['customerEmail'], $row['customerPhone'], $row['subtotalVnd'],
                $row['subtotalVnd'], $row['expiresAt'], $row['now'], $row['now'],
            ]
        );
        return (int) $this->lastInsertId();
    }

    /** @return list<array{id:int}> */
    public function lockDuePending(int $showtimeId, string $now): array
    {
        $rows = $this->fetchAll(
            "SELECT id FROM bookings
             WHERE showtime_id = ? AND status = 'pending_payment' AND expires_at <= ?
             ORDER BY id ASC FOR UPDATE",
            [$showtimeId, $now]
        );
        return array_map(static fn (array $row): array => ['id' => (int) $row['id']], $rows);
    }

    public function markStatus(int $id, string $from, string $to, string $now): int
    {
        return $this->execute(
            'UPDATE bookings SET status = ?, version = version + 1, updated_at = ? WHERE id = ? AND status = ?',
            [$to, $now, $id, $from]
        );
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        return $this->fetchOne('SELECT ' . self::COLUMNS . ' FROM bookings WHERE id = ? LIMIT 1', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByPublicCode(string $code): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM bookings WHERE public_code = ? LIMIT 1',
            [$code]
        );
    }

    /** @return list<array<string,mixed>> */
    public function findPageByUser(int $userId, int $limit, int $offset): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new InvalidArgumentException('Giới hạn hoặc độ lệch trang không hợp lệ.');
        }

        $statement = $this->pdo()->prepare(
            'SELECT b.public_code, b.status, b.total_vnd, b.created_at,
                    s.movie_title_snapshot AS movie_title, s.starts_at
             FROM bookings b
             JOIN showtimes s ON s.id = b.showtime_id
             WHERE b.user_id = :user_id
             ORDER BY b.created_at DESC, b.id DESC
             LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function lockByPublicCode(string $code): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM bookings WHERE public_code = ? LIMIT 1 FOR UPDATE',
            [$code]
        );
    }

    /** @return array<string,mixed>|null */
    public function lockByHoldId(int $holdId): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM bookings WHERE hold_id = ? LIMIT 1 FOR UPDATE',
            [$holdId]
        );
    }

    /** @return array<string,mixed>|null */
    public function lockById(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM bookings WHERE id = ? LIMIT 1 FOR UPDATE',
            [$id]
        );
    }

    /** `pending_payment` → `confirmed` (PaymentService::applyVerified, M2b). */
    public function confirmPending(int $id, int $paymentId, string $now): int
    {
        return $this->execute(
            "UPDATE bookings
             SET status = 'confirmed', confirmed_payment_id = ?, confirmed_at = ?,
                 version = version + 1, updated_at = ?
             WHERE id = ? AND status = 'pending_payment'",
            [$paymentId, $now, $now, $id]
        );
    }

    /**
     * Suất đang có đơn pending_payment tới hạn — đọc không khóa, chỉ để CLI biết suất nào
     * cần khóa; việc thu hồi đọc lại dưới khóa suất.
     *
     * @return list<int>
     */
    public function findShowtimesWithDuePending(string $now, int $limit): array
    {
        $statement = $this->pdo()->prepare(
            "SELECT DISTINCT showtime_id
             FROM bookings
             WHERE status = 'pending_payment' AND expires_at <= :now
             ORDER BY showtime_id ASC
             LIMIT :limit"
        );
        $statement->bindValue(':now', $now);
        $statement->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $statement->execute();

        return array_map(static fn (array $row): int => (int) $row['showtime_id'], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }
}
