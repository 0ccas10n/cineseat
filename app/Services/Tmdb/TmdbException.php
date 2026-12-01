<?php

declare(strict_types=1);

namespace App\Services\Tmdb;

use RuntimeException;

/**
 * Lý do không lấy được dữ liệu TMDB. `reason()` là mã trả thẳng cho API; message chỉ gồm mã đó và không nối
 * exception gốc, để token và nội dung request không vào log.
 */
final class TmdbException extends RuntimeException
{
    public const NOT_CONFIGURED = 'tmdb_not_configured';
    public const UNAUTHORIZED = 'tmdb_unauthorized';
    public const NOT_FOUND = 'tmdb_not_found';
    public const RATE_LIMITED = 'tmdb_rate_limited';
    public const UNAVAILABLE = 'tmdb_unavailable';

    private function __construct(private readonly string $reason)
    {
        parent::__construct($reason);
    }

    public static function of(string $reason): self
    {
        return new self($reason);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function status(): int
    {
        return match ($this->reason) {
            self::NOT_CONFIGURED => 503,
            self::NOT_FOUND => 404,
            self::RATE_LIMITED => 429,
            default => 502,
        };
    }
}
