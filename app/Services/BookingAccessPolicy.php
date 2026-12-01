<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Ownership của `bookings` cho đọc/hủy (M1b, TASKS 8.2): user khớp `user_id`, hoặc cùng
 * `session_id` khi `user_id` NULL (đơn guest). Session đăng nhập sau khi tạo đơn guest
 * (rotate, giữ nguyên `id`) vẫn khớp vì so sánh dựa trên `session_id`, không phải
 * `user_id` hiện tại của session.
 *
 * shortcut: policy dùng chung cho đọc và hủy theo user/session, luồng đọc bằng token
 * guest ở M5b2 kiểm quyền riêng ngoài policy này.
 */
final class BookingAccessPolicy
{
    /** @param array<string,mixed> $booking */
    public static function canAccess(array $booking, ?int $userId, int $sessionId): bool
    {
        if ($booking['user_id'] !== null) {
            return $userId !== null && (int) $booking['user_id'] === $userId;
        }
        return (int) $booking['session_id'] === $sessionId;
    }
}
