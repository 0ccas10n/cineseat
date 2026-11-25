<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/**
 * Role — PDO CRUD cho bảng roles.
 *
 * Quy tắc:
 * - `findByCode('customer')` tra code đã biết (đợt 1 đã seed).
 *   Caller xử lý null (AuthService::register → ServiceUnavailableException
 *   khi role customer chưa có — không tự seed).
 * - KHÔNG có method tạo role mới ở Batch B.
 */
final class Role extends Model
{
    /**
     * Tìm role theo code. Trả null nếu không thấy.
     *
     * @return array<string,mixed>|null
     */
    public function findByCode(string $code): ?array
    {
        return $this->fetchOne(
            'SELECT id, code, name, created_at, updated_at
             FROM roles
             WHERE code = ?
             LIMIT 1',
            [$code]
        );
    }

    /**
     * Lấy tất cả roles. Order theo code ASC (ổn định).
     *
     * @return list<array<string,mixed>>
     */
    public function getAll(): array
    {
        return $this->fetchAll(
            'SELECT id, code, name, created_at, updated_at FROM roles ORDER BY code ASC'
        );
    }
}
