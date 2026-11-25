<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use App\Services\Auth\EmailTakenException;
use App\Services\Auth\ServiceUnavailableException;
use PDOException;

/**
 * User — PDO CRUD cho bảng users + lookup roles.
 *
 * Quy tắc:
 * - Email chuẩn hoá qua `normalizeEmail` (lowercase + trim) cho cả query
 *   lẫn insert. UQ `uq_users_email` đã chốt schema đợt 1 trên
 *   `users.email` chuẩn hoá.
 * - `create()` nhận `password_hash` đã hash sẵn (AuthService hash trước
 *   khi gọi). KHÔNG tự hash, KHÔNG nhận plaintext.
 * - `verifyPassword` là static method dùng `password_verify`.
 * - `getRoles` trả list<int> role_id qua `user_roles`.
 * - KHÔNG in / log password, hash, email raw ra output.
 * - SQLSTATE 23000 + MySQL 1062 + tên UQ `uq_users_email` → ném
 *   `EmailTakenException` để AuthService xử lý nhất quán (pre-check lẫn
 *   INSERT). Các PDOException khác bubble up ServiceUnavailableException.
 */
final class User extends Model
{
    /**
     * Chuẩn hoá email: lowercase + trim. NULL trả về string rỗng.
     */
    public static function normalizeEmail(?string $email): string
    {
        if ($email === null) {
            return '';
        }
        return strtolower(trim($email));
    }

    /**
     * Tìm user theo id. Trả null nếu không thấy.
     *
     * @return array<string,mixed>|null
     */
    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT id, email, password_hash, full_name, phone, status,
                    email_verified_at, created_at, updated_at
             FROM users
             WHERE id = ?
             LIMIT 1',
            [$id]
        );
    }

    /**
     * Tìm user theo email (chuẩn hoá trước query). Trả null nếu không thấy.
     *
     * @return array<string,mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        $normalized = self::normalizeEmail($email);
        if ($normalized === '') {
            return null;
        }
        return $this->fetchOne(
            'SELECT id, email, password_hash, full_name, phone, status,
                    email_verified_at, created_at, updated_at
             FROM users
             WHERE email = ?
             LIMIT 1',
            [$normalized]
        );
    }

    /**
     * Tạo user. `password_hash` PHẢI đã hash (`password_hash(...)` ở
     * caller — AuthService). Status mặc định `active`. Trả userId.
     *
     * Trả `EmailTakenException` (qua `EmailTakenException::fromPdo`)
     * nếu INSERT trúng UQ `uq_users_email`. Lỗi PDO khác → ném lại
     * qua `ServiceUnavailableException`.
     *
     * @param array{email:string,password_hash:string,full_name:string,phone?:?string,status?:string} $data
     */
    public function create(array $data): int
    {
        $email = self::normalizeEmail((string) ($data['email'] ?? ''));
        $passwordHash = (string) ($data['password_hash'] ?? '');
        $fullName = (string) ($data['full_name'] ?? '');
        $phone = $data['phone'] ?? null;
        $status = (string) ($data['status'] ?? 'active');

        try {
            $driver = $this->database->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
            // UTC now SQL đúng theo driver: MySQL có UTC_TIMESTAMP(6),
            // SQLite chỉ có CURRENT_TIMESTAMP (giây, không microseconds) —
            // dùng làm fallback; production test chạy MySQL.
            $nowSql = $driver === 'mysql' ? 'UTC_TIMESTAMP(6)' : 'CURRENT_TIMESTAMP';
            $this->execute(
                "INSERT INTO users (email, password_hash, full_name, phone, status,
                                    created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, {$nowSql}, {$nowSql})",
                [$email, $passwordHash, $fullName, $phone, $status]
            );
        } catch (PDOException $e) {
            if (self::isUniqueEmailViolation($e)) {
                throw new EmailTakenException('Email already taken');
            }
            throw new ServiceUnavailableException(
                'User creation failed: storage error'
            );
        }
        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * Verify password. Static (không cần state).
     * KHÔNG log thời gian; KHÔNG có constant-time ở PHP level.
     */
    public static function verifyPassword(string $plain, string $hash): bool
    {
        return password_verify($plain, $hash);
    }

    /**
     * Trả danh sách role_id của user. Order theo role_id ASC (ổn định).
     *
     * @return list<int>
     */
    public function getRoles(int $userId): array
    {
        $rows = $this->fetchAll(
            'SELECT role_id FROM user_roles WHERE user_id = ? ORDER BY role_id ASC',
            [$userId]
        );
        $ids = [];
        foreach ($rows as $r) {
            $ids[] = (int) $r['role_id'];
        }
        return $ids;
    }

    /**
     * Mã role của user (F1b — guard tra permission theo mã, không theo id), sắp theo code ASC.
     *
     * @return list<string>
     */
    public function getRoleCodes(int $userId): array
    {
        $rows = $this->fetchAll(
            'SELECT r.code FROM roles r
             INNER JOIN user_roles ur ON ur.role_id = r.id
             WHERE ur.user_id = ?
             ORDER BY r.code ASC',
            [$userId]
        );
        return array_map(static fn(array $r): string => (string) $r['code'], $rows);
    }

    /**
     * Match UQ violation trên cột email. Hai pattern phổ biến:
     * - MySQL: SQLSTATE 23000, driver 1062, message chứa `uq_users_email`.
     * - SQLite: SQLSTATE 23000, driver 19, message chứa `users.email`.
     *
     * Schema hiện tại chỉ có 1 cột `email` UQ ở `users` — match theo
     * `users.email` là đủ để phân biệt với constraint khác (PK, FK, ...).
     */
    private static function isUniqueEmailViolation(PDOException $e): bool
    {
        $info = $e->errorInfo ?? null;
        if (!is_array($info) || count($info) < 3) {
            return false;
        }
        $sqlState = (string) $info[0];
        $message = strtolower((string) ($info[2] ?? ''));
        if ($sqlState !== '23000') {
            return false;
        }
        // Match cả 2 driver: MySQL tên index, SQLite tên bảng.cột.
        return str_contains($message, 'uq_users_email')
            || str_contains($message, 'users.email');
    }
}
