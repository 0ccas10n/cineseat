<?php

declare(strict_types=1);

namespace App\Services\Admin;

use RuntimeException;

/**
 * Lý do giá vé hoặc bắp nước bị từ chối. `reason()` là mã trả thẳng cho API; message chỉ gồm mã đó để không
 * mang dữ liệu nhập vào log.
 */
final class AdminCatalogException extends RuntimeException
{
    public const INVALID_PRICE = 'invalid_price';
    public const INVALID_VALIDITY = 'invalid_validity';
    public const INVALID_TIME_WINDOW = 'invalid_time_window';
    public const INVALID_WEEKDAYS = 'invalid_weekdays';
    public const INVALID_PRIORITY = 'invalid_priority';
    public const INVALID_FORMAT = 'invalid_format';
    public const INVALID_SKU = 'invalid_sku';
    public const INVALID_NAME = 'invalid_name';
    public const CINEMA_NOT_FOUND = 'cinema_not_found';
    public const SEAT_TYPE_NOT_FOUND = 'seat_type_not_found';
    public const PRICE_RULE_NOT_FOUND = 'price_rule_not_found';
    public const CONCESSION_NOT_FOUND = 'concession_not_found';
    public const PRICE_RULE_OVERLAP = 'price_rule_overlap';
    public const DUPLICATE_SKU = 'duplicate_sku';
    public const STALE = 'stale';
    /** COMMIT không xác nhận được: chưa biết đã lưu hay chưa, không gửi lại. */
    public const COMMIT_UNKNOWN = 'commit_unknown';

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
            self::CINEMA_NOT_FOUND, self::SEAT_TYPE_NOT_FOUND, self::PRICE_RULE_NOT_FOUND,
            self::CONCESSION_NOT_FOUND => 404,
            self::PRICE_RULE_OVERLAP, self::DUPLICATE_SKU, self::STALE => 409,
            self::COMMIT_UNKNOWN => 503,
            default => 400,
        };
    }
}
