<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use DateTimeImmutable;
use PDO;

/**
 * AuthRateLimit — truy vấn bảng `auth_rate_limits`.
 *
 * Quy tắc:
 * - Chỉ truy vấn, KHÔNG tự mở/đóng transaction — RateLimitService sở hữu.
 * - `hitAndCount()` là điểm serialize: UNIQUE (action, scope, scope_key, window_start)
 *   khiến writer đồng thời xếp hàng ở INSERT...ON DUPLICATE KEY UPDATE.
 * - `cleanupExpired()` chỉ xoá bucket ĐÃ hết hạn (LIMIT 1000 để không khoá
 *   bảng lâu).
 */
final class AuthRateLimit extends Model
{
    /**
     * Tăng counter rồi trả count hiện tại sau tăng.
     * Phải gọi trong transaction để count đọc được là count sau increment.
     */
    public function hitAndCount(
        string $action,
        string $scope,
        string $scopeKey,
        DateTimeImmutable $windowStart
    ): int {
        $windowStr = $windowStart->format('Y-m-d H:i:s.u');
        $pdo = $this->pdo();

        $pdo->prepare(
            "INSERT INTO auth_rate_limits
                (action, scope, scope_key, window_start, count, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE
                count = count + 1,
                updated_at = UTC_TIMESTAMP(6)"
        )->execute([$action, $scope, $scopeKey, $windowStr]);

        // Đọc bằng ĐẦY ĐỦ unique key — không đọc mỗi scope_key vì
        // cùng scope_key có thể thuộc nhiều window.
        $stmt = $pdo->prepare(
            'SELECT count FROM auth_rate_limits
             WHERE action = ? AND scope = ? AND scope_key = ? AND window_start = ?'
        );
        $stmt->execute([$action, $scope, $scopeKey, $windowStr]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (int) ($row['count'] ?? 0);
    }

    /**
     * Đếm bucket theo đầy đủ unique key (không tăng). Dùng để assert.
     */
    public function countIn(
        string $action,
        string $scope,
        string $scopeKey,
        DateTimeImmutable $windowStart
    ): int {
        $stmt = $this->pdo()->prepare(
            'SELECT count FROM auth_rate_limits
             WHERE action = ? AND scope = ? AND scope_key = ? AND window_start = ?'
        );
        $stmt->execute([$action, $scope, $scopeKey, $windowStart->format('Y-m-d H:i:s.u')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (int) ($row['count'] ?? 0);
    }

    /**
     * Xoá bucket đã hết hạn (`window_start` cũ hơn cutoff), tối đa 1000
     * row / lần. Bucket còn hiệu lực có `window_start` mới hơn cutoff nên
     * không bị xoá.
     *
     * @return int số row đã xoá
     */
    public function cleanupExpired(DateTimeImmutable $cutoff): int
    {
        return $this->execute(
            'DELETE FROM auth_rate_limits
             WHERE window_start < ?
             LIMIT 1000',
            [$cutoff->format('Y-m-d H:i:s.u')]
        );
    }
}