<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/**
 * IdempotencyKey — bảng `idempotency_keys` (khóa idempotency HTTP có lease + fencing token).
 *
 * Quy tắc:
 * - Chỉ SQL; quyết định claim/replay/takeover thuộc IdempotencyService.
 * - Mọi mốc thời gian dùng `UTC_TIMESTAMP(6)` của DB, không dùng đồng hồ PHP.
 * - `lock*` là locking read (`FOR UPDATE`), chỉ có nghĩa trong transaction của service.
 * - Danh sách cột tường minh, KHÔNG `SELECT *`.
 */
final class IdempotencyKey extends Model
{
    private const COLUMNS = 'id, actor_scope_hash, route, key_hash, request_hash, status,
                    resource_type, resource_id, lease_until, lease_token, expires_at, http_status,
                    created_at, updated_at';

    /**
     * Chèn hàng `processing` mới; nếu (actor, route, key) đã có thì không đổi gì và trả id
     * hàng cũ (`LAST_INSERT_ID(id)`). IODKU lấy X-lock trực tiếp trên hàng trùng, không qua
     * S-lock rồi nâng cấp. Caller phân biệt "vừa chèn" bằng `lease_token`, không dựa rowCount
     * (phụ thuộc `MYSQL_ATTR_FOUND_ROWS`).
     *
     * @param array{actorScopeHash:string,route:string,keyHash:string,requestHash:string,
     *              leaseToken:string,leaseSeconds:int,ttlSeconds:int} $row
     */
    public function upsertProcessing(array $row): int
    {
        $this->execute(
            "INSERT INTO idempotency_keys (actor_scope_hash, route, key_hash, request_hash, status,
                                           lease_until, lease_token, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'processing',
                     UTC_TIMESTAMP(6) + INTERVAL ? SECOND, ?, UTC_TIMESTAMP(6) + INTERVAL ? SECOND,
                     UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
            [
                $row['actorScopeHash'],
                $row['route'],
                $row['keyHash'],
                $row['requestHash'],
                $row['leaseSeconds'],
                $row['leaseToken'],
                $row['ttlSeconds'],
            ]
        );

        return (int) $this->lastInsertId();
    }

    /** `processing` của đúng token → `completed`; xóa token. Trả số hàng đổi (0 ⇒ lease không còn của caller). */
    public function markCompleted(int $id, string $leaseToken, string $resourceType, int $resourceId, int $httpStatus): int
    {
        return $this->execute(
            "UPDATE idempotency_keys
             SET status = 'completed', resource_type = ?, resource_id = ?, http_status = ?,
                 lease_token = NULL, updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND status = 'processing' AND lease_token = ?",
            [$resourceType, $resourceId, $httpStatus, $id, $leaseToken]
        );
    }

    /**
     * Key đã quá TTL (`expires_at <= DB now`): đặt lại như claim mới — hash mới, resource/http NULL,
     * token + lease + TTL mới. Trả số hàng đổi.
     */
    public function resetExpired(int $id, string $requestHash, string $newToken, int $leaseSeconds, int $ttlSeconds): int
    {
        return $this->execute(
            "UPDATE idempotency_keys
             SET request_hash = ?, status = 'processing', resource_type = NULL, resource_id = NULL,
                 http_status = NULL, lease_token = ?, lease_until = UTC_TIMESTAMP(6) + INTERVAL ? SECOND,
                 expires_at = UTC_TIMESTAMP(6) + INTERVAL ? SECOND, updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND expires_at <= UTC_TIMESTAMP(6)",
            [$requestHash, $newToken, $leaseSeconds, $ttlSeconds, $id]
        );
    }

    /**
     * Tiếp quản lease `processing` đã hết hạn: token mới + lease mới, giữ TTL. Điều kiện token cũ
     * (`<=>` khớp cả NULL) và lease hết hạn theo DB now. Trả số hàng đổi.
     */
    public function takeOver(int $id, ?string $oldToken, string $newToken, int $leaseSeconds): int
    {
        return $this->execute(
            "UPDATE idempotency_keys
             SET lease_token = ?, lease_until = UTC_TIMESTAMP(6) + INTERVAL ? SECOND, updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND status = 'processing' AND lease_token <=> ?
               AND (lease_until IS NULL OR lease_until <= UTC_TIMESTAMP(6))",
            [$newToken, $leaseSeconds, $id, $oldToken]
        );
    }

    /** `processing` của đúng token → `failed` với status 4xx; xóa token. Trả số hàng đổi. */
    public function markFailed(int $id, string $leaseToken, int $httpStatus): int
    {
        return $this->execute(
            "UPDATE idempotency_keys
             SET status = 'failed', http_status = ?, lease_token = NULL, updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND status = 'processing' AND lease_token = ?",
            [$httpStatus, $id, $leaseToken]
        );
    }

    /** `failed` → `processing` với token + lease mới (D2), giữ request_hash và TTL. Trả số hàng đổi. */
    public function reclaimFailed(int $id, string $newToken, int $leaseSeconds): int
    {
        return $this->execute(
            "UPDATE idempotency_keys
             SET status = 'processing', lease_token = ?, lease_until = UTC_TIMESTAMP(6) + INTERVAL ? SECOND,
                 http_status = NULL, updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND status = 'failed'",
            [$newToken, $leaseSeconds, $id]
        );
    }

    /**
     * Khóa hàng theo id, kèm `db_now` đọc trong cùng câu để quyết định lease/TTL.
     *
     * @return array<string,mixed>|null
     */
    public function lockById(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . ', UTC_TIMESTAMP(6) AS db_now
             FROM idempotency_keys WHERE id = ? FOR UPDATE',
            [$id]
        );
    }
}
