<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Kết quả `IdempotencyService::claim()` (F1a).
 *
 * - `claimed`: caller giữ lease với `leaseToken` (fencing token 16 byte) trên hàng `id`
 *   và phải chạy business transaction rồi `complete` bằng đúng token đó.
 * - `replay`: request gốc đã hoàn tất; caller dựng lại response từ resource đã lưu.
 * - `conflict`: key đã dùng với payload khác; caller không chạy business.
 * - `in_progress`: request khác đang giữ lease còn hạn; caller không chạy business.
 */
final class IdempotencyClaim
{
    public const CLAIMED = 'claimed';
    public const REPLAY = 'replay';
    public const CONFLICT = 'conflict';
    public const IN_PROGRESS = 'in_progress';

    private function __construct(
        public readonly string $outcome,
        public readonly ?int $id = null,
        public readonly ?string $leaseToken = null,
        public readonly ?string $resourceType = null,
        public readonly ?int $resourceId = null,
        public readonly ?int $httpStatus = null
    ) {
    }

    public static function claimed(int $id, string $leaseToken): self
    {
        return new self(self::CLAIMED, $id, $leaseToken);
    }

    public static function replay(string $resourceType, int $resourceId, int $httpStatus): self
    {
        return new self(self::REPLAY, null, null, $resourceType, $resourceId, $httpStatus);
    }

    public static function conflict(): self
    {
        return new self(self::CONFLICT);
    }

    public static function inProgress(): self
    {
        return new self(self::IN_PROGRESS);
    }
}
