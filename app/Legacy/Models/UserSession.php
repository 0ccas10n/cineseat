<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use DateTimeImmutable;
use DateTimeZone;

/**
 * UserSession — PDO CRUD cho bảng user_sessions (đợt 1).
 *
 * Quy tắc:
 * - sid_hash là hex 64 ký tự (SHA-256 của secret 32 byte). Lưu dạng chuỗi
 *   hex 64 (VARCHAR 64 / BINARY(32) tuỳ DSN — schema thật dùng BINARY(32),
 *   model chỉ thao tác hex).
 * - Timestamp do PHP sinh (`gmdate` UTC) để test in-memory chạy được mà
 *   không phụ thuộc MySQL function. Production server dùng UTC nhờ
 *   migrator set time_zone='+00:00' (đợt 1 migration comment).
 * - KHÔNG log / in raw sid_hash hay secret.
 * - KHÔNG auto-issue guest mới khi `findByHash` trả null — caller quyết
 *   định. Nếu cần session mới, gọi `create()` riêng.
 */
final class UserSession extends Model
{
    private const UTC = 'Y-m-d H:i:s.u';

    /**
     * @param int|null           $userId     NULL = guest; int = authenticated
     * @param string             $sidHash    hex 64 ký tự (SHA-256 của secret)
     * @param string|null        $payload    BLOB nhị phân — JSON text
     * @param DateTimeImmutable  $expiresAt  idle expiry (UTC)
     */
    public function create(
        ?int $userId,
        string $sidHash,
        ?string $payload,
        DateTimeImmutable $expiresAt
    ): int {
        $driver = $this->database->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        [$col, $val] = $this->renderSidHashExpr($driver, '?', $sidHash);
        $now = self::utcNowString();
        $this->query(
            "INSERT INTO user_sessions
                (sid_hash, user_id, payload, expires_at, created_at, updated_at)
             VALUES ({$col}, ?, ?, ?, ?, ?)",
            [$val, $userId, $payload, $expiresAt->format(self::UTC), $now, $now]
        );
        return (int) $this->database->pdo()->lastInsertId();
    }

    /**
     * Tra session theo sid_hash. CHỈ trả row chưa revoke.
     * Trả null nếu không thấy — caller tự quyết định có tạo mới không.
     *
     * @param string $sidHash hex 64 ký tự (input chuẩn từ SessionManager)
     */
    public function findByHash(string $sidHash): ?array
    {
        $driver = $this->database->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $whereClause = $this->renderSidHashCompare($driver, 'sid_hash', $sidHash);
        $stmt = $this->query(
            'SELECT id, sid_hash, user_id, payload, expires_at, revoked_at,
                    rotated_at, created_at, updated_at
             FROM user_sessions
             WHERE ' . $whereClause . ' AND revoked_at IS NULL
             LIMIT 1',
            [$sidHash]
        );
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * Tra session theo id. Trả null nếu không thấy hoặc đã revoked.
     */
    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT id, sid_hash, user_id, payload, expires_at, revoked_at,
                    rotated_at, created_at, updated_at
             FROM user_sessions
             WHERE id = ? AND revoked_at IS NULL
             LIMIT 1',
            [$id]
        );
    }

    /**
     * Tra session theo id + sid_hash (compare-and-set cho caller đã xác
     * thực). Trả null nếu không thấy / đã revoke / sid_hash không khớp.
     * Dùng cho absolute validation trước rotate/refresh: caller PHẢI
     * chứng minh đang giữ secret hiệu lực thì mới đọc được payload.
     */
    public function findByIdAndSidHash(int $id, string $expectedSidHash): ?array
    {
        $driver = $this->database->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $where = $this->renderSidHashCompare($driver, 'sid_hash', $expectedSidHash);
        return $this->fetchOne(
            "SELECT id, sid_hash, user_id, payload, expires_at, revoked_at,
                    rotated_at, created_at, updated_at
             FROM user_sessions
             WHERE id = ? AND {$where} AND revoked_at IS NULL
             LIMIT 1",
            [$id, $expectedSidHash]
        );
    }

    /**
     * MySQL: dùng UNHEX(?) để so sánh BINARY(32) với hex string.
     * SQLite: cột sid_hash là VARCHAR(64), so sánh trực tiếp.
     *
     * @return array{0:string,1:string}  [column-expression, value-placeholder]
     */
    private function renderSidHashExpr(string $driver, string $placeholder, string $hex): array
    {
        if ($driver === 'mysql') {
            return ['UNHEX(' . $placeholder . ')', $hex];
        }
        return [$placeholder, $hex];
    }

    /**
     * MySQL: so sánh sid_hash BINARY(32) bằng HEX(HEX(sid_hash)) = ?.
     * SQLite: so sánh trực tiếp.
     */
    private function renderSidHashCompare(string $driver, string $col, string $hex): string
    {
        if ($driver === 'mysql') {
            return "HEX({$col}) = ?";
        }
        return "{$col} = ?";
    }

    /**
     * Rotate session (kịch bản 2 — giữ user_sessions.id ổn định).
     * - KHÔNG đổi `id`.
     * - `newPayload` đã được SessionManager build (giữ csrf cũ + thêm
     *   auth_started_at mới hoặc ngược lại).
     *
     * Guard compare-and-set (chống stale writer sau rotate giữ id):
     * UPDATE chỉ áp dụng khi row hiện tại có `sid_hash = expectedSidHash`
     * VÀ chưa revoke VÀ idle chưa hết. Caller (AuthMiddleware) phải truyền
     * sid_hash mà request vừa xác thực — KHÔNG được chỉ truyền id.
     *
     * Idle expiry guard dùng `UTC_TIMESTAMP(6)` từ MySQL (hoặc `?` PHP-side
     * cho SQLite) để thời điểm đánh giá khớp với UPDATE, đóng race window
     * giữa SELECT expires_at PHP-side và UPDATE.
     *
     * Bảo vệ absolute deadline: nếu `$absoluteDeadline` != null, thêm
     * `? > UTC_TIMESTAMP(6)` (MySQL) / `? > ?` (SQLite) vào WHERE.
     * `$absoluteDeadline` = `auth_started_at + ttl_auth_absolute_seconds`
     * do SessionManager truyền xuống (đã verify hợp lệ ở pre-check).
     * Tránh khoảng hở khi idle còn hạn nhưng absolute đã qua (idle
     * trượt theo refresh — `expires_at` luôn = `last_refresh + idle_ttl`).
     *
     * @return bool true nếu áp dụng, false nếu row đã bị revoke/expire
     *              hoặc sid_hash không khớp (stale writer).
     */
    public function rotate(
        int $id,
        string $expectedSidHash,
        string $newSidHash,
        int $newUserId,
        ?string $newPayload,
        DateTimeImmutable $newExpiresAt,
        ?DateTimeImmutable $absoluteDeadline = null
    ): bool {
        $driver = $this->database->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        [$colNew, $valNew] = $this->renderSidHashExpr($driver, '?', $newSidHash);
        $whereExpected = $this->renderSidHashCompare($driver, 'sid_hash', $expectedSidHash);
        $now = self::utcNowString();
        $extra = '';
        $extraParams = [];
        if ($absoluteDeadline !== null) {
            if ($driver === 'mysql') {
                $extra = ' AND ? > UTC_TIMESTAMP(6)';
                $extraParams[] = $absoluteDeadline->format(self::UTC);
            } else {
                $extra = ' AND ? > ?';
                $extraParams[] = $absoluteDeadline->format(self::UTC);
                $extraParams[] = self::utcNow()->format(self::UTC);
            }
        }
        // Điều kiện expires_at > ? đánh giá tại thời điểm UPDATE chạy:
        // - MySQL: dùng UTC_TIMESTAMP(6) (giờ DB) cho race-window khắc.
        // - SQLite: dùng string PHP UTC (SQLite không có UTC_TIMESTAMP).
        if ($driver === 'mysql') {
            $expiryCheck = 'expires_at > UTC_TIMESTAMP(6)';
            $params = array_merge(
                [
                    $valNew,
                    $newUserId,
                    $newPayload,
                    $now,
                    $newExpiresAt->format(self::UTC),
                    $now,
                    $id,
                    $expectedSidHash,
                ],
                $extraParams
            );
            $sql = "UPDATE user_sessions
                SET sid_hash = {$colNew}, user_id = ?, payload = ?,
                    rotated_at = ?,
                    expires_at = ?,
                    updated_at = ?
              WHERE id = ? AND {$whereExpected}
                AND revoked_at IS NULL
                AND {$expiryCheck}{$extra}";
        } else {
            $nowForCompare = self::utcNow()->format(self::UTC);
            $expiryCheck = 'expires_at > ?';
            $params = array_merge(
                [
                    $valNew,
                    $newUserId,
                    $newPayload,
                    $now,
                    $newExpiresAt->format(self::UTC),
                    $now,
                    $id,
                    $expectedSidHash,
                    $nowForCompare,
                ],
                $extraParams
            );
            $sql = "UPDATE user_sessions
                SET sid_hash = {$colNew}, user_id = ?, payload = ?,
                    rotated_at = ?,
                    expires_at = ?,
                    updated_at = ?
              WHERE id = ? AND {$whereExpected}
                AND revoked_at IS NULL
                AND {$expiryCheck}{$extra}";
        }
        $affected = $this->execute($sql, $params);
        return $affected > 0;
    }

    /**
     * Thu hồi session. KHÔNG xóa hàng (giữ audit trail).
     */
    public function revoke(int $id): bool
    {
        $now = self::utcNowString();
        $affected = $this->execute(
            'UPDATE user_sessions
                SET revoked_at = ?, updated_at = ?
              WHERE id = ? AND revoked_at IS NULL',
            [$now, $now, $id]
        );
        return $affected > 0;
    }

    /**
     * Touch idle expiry. KHÔNG đổi `payload` (giữ auth_started_at), KHÔNG
     * đổi `rotated_at`, KHÔNG đổi `created_at`.
     *
     * Guard compare-and-set + expiry tại UPDATE (chống stale writer):
     * UPDATE chỉ áp dụng khi row có `sid_hash = expectedSidHash` VÀ
     * chưa revoke VÀ idle chưa hết (kiểm tra tại thời điểm UPDATE chạy
     * bằng `UTC_TIMESTAMP(6)` cho MySQL / PHP UTC string cho SQLite).
     * Caller PHẢI truyền sid_hash — không thể refresh dựa trên id alone.
     *
     * Bảo vệ absolute deadline: nếu `$absoluteDeadline` != null, thêm
     * `? > UTC_TIMESTAMP(6)` (MySQL) / `? > ?` (SQLite) vào WHERE.
     * `$absoluteDeadline` là `auth_started_at + ttl_auth_absolute_seconds`
     * do SessionManager truyền xuống, đã được verify hợp lệ ở pre-check.
     * Tránh khoảng hở khi idle còn hạn nhưng absolute đã qua. Với auth,
     * `expires_at` mới đồng thời được cap tại absolute deadline; guest không
     * có deadline nên vẫn trượt theo `last_refresh + idle_ttl`.
     *
     * @return bool true = refreshed; false = row không đủ điều kiện
     */
    public function refreshActive(
        int $id,
        string $expectedSidHash,
        int $idleTtlSeconds,
        ?DateTimeImmutable $absoluteDeadline = null
    ): bool {
        $driver = $this->database->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $whereExpected = $this->renderSidHashCompare($driver, 'sid_hash', $expectedSidHash);
        $now = self::utcNow();
        $newExpires = $now->modify('+' . $idleTtlSeconds . ' seconds');
        if ($absoluteDeadline !== null && $newExpires > $absoluteDeadline) {
            $newExpires = $absoluteDeadline;
        }
        $extra = '';
        $extraParams = [];
        if ($absoluteDeadline !== null) {
            if ($driver === 'mysql') {
                $extra = ' AND ? > UTC_TIMESTAMP(6)';
                $extraParams[] = $absoluteDeadline->format(self::UTC);
            } else {
                $extra = ' AND ? > ?';
                $extraParams[] = $absoluteDeadline->format(self::UTC);
                $extraParams[] = self::utcNow()->format(self::UTC);
            }
        }
        if ($driver === 'mysql') {
            $sql = "UPDATE user_sessions
                SET expires_at = ?, updated_at = ?
              WHERE id = ? AND {$whereExpected}
                AND revoked_at IS NULL
                AND expires_at > UTC_TIMESTAMP(6){$extra}";
            $params = array_merge(
                [
                    $newExpires->format(self::UTC),
                    $now->format(self::UTC),
                    $id,
                    $expectedSidHash,
                ],
                $extraParams
            );
        } else {
            $nowForCompare = $now->format(self::UTC);
            $sql = "UPDATE user_sessions
                SET expires_at = ?, updated_at = ?
              WHERE id = ? AND {$whereExpected}
                AND revoked_at IS NULL
                AND expires_at > ?{$extra}";
            $params = array_merge(
                [
                    $newExpires->format(self::UTC),
                    $now->format(self::UTC),
                    $id,
                    $expectedSidHash,
                    $nowForCompare,
                ],
                $extraParams
            );
        }
        $affected = $this->execute($sql, $params);
        return $affected > 0;
    }

    /**
     * Đọc payload BLOB (JSON text).
     */
    public function getPayload(int $id): ?string
    {
        $row = $this->fetchOne(
            'SELECT payload FROM user_sessions WHERE id = ?',
            [$id]
        );
        if ($row === null || $row['payload'] === null) {
            return null;
        }
        return (string) $row['payload'];
    }

    /**
     * Ghi payload (JSON text). KHÔNG ghi đè rotated_at / expires_at /
     * created_at / user_id / sid_hash. CHỉ cập nhật payload + updated_at.
     */
    public function setPayload(int $id, string $payload): void
    {
        $now = self::utcNowString();
        $this->query(
            'UPDATE user_sessions
                SET payload = ?, updated_at = ?
              WHERE id = ?',
            [$payload, $now, $id]
        );
    }

    private static function utcNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private static function utcNowString(): string
    {
        return self::utcNow()->format(self::UTC);
    }
}
