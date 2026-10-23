<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use RuntimeException;

/**
 * IndeterminatePriceException — không xác định được duy nhất MỘT giá VND.
 *
 * Ném ra khi resolve giá mà không thể trả về con số chắc chắn:
 * - `MISSING`     — không có rule nào khớp (thiếu giá).
 * - `TIE`         — từ hai rule ở mức `priority` cao nhất cùng khớp (đồng hạng).
 * - `BROKEN_RULE` — có candidate khớp chiều cơ bản nhưng cấu hình hỏng
 *                   (weekday_mask ngoài miền, cặp giờ NULL lệch nhau, cặp giờ
 *                   bằng nhau, giờ không phải giờ trong ngày hợp lệ).
 *
 * Không bao giờ thay bằng `price_vnd = 0`: giá 0 là một giá HỢP LỆ lấy từ rule
 * hợp lệ, còn "không xác định" phải nổi lên để publisher rollback.
 *
 * `statusCode()` theo convention `App\Services\Auth\AuthException`: service trả
 * về HTTP, controller mới quyết định status. Batch này chưa có controller nào
 * ánh xạ, nên status là giá trị đặt sẵn cho lớp 500 — lỗi cấu hình dữ liệu,
 * KHÔNG phải lỗi input của khách.
 */
final class IndeterminatePriceException extends RuntimeException
{
    public const MISSING = 'MISSING';
    public const TIE = 'TIE';
    public const BROKEN_RULE = 'BROKEN_RULE';

    private function __construct(
        string $reason,
        string $message,
        /** @var array<string,mixed> */
        private readonly array $context
    ) {
        parent::__construct($message);
    }

    /** @param array<string,mixed> $context */
    public static function missing(int $cinemaId, int $seatTypeId, string $format, string $startsAt): self
    {
        return new self(
            self::MISSING,
            "Không có price rule khớp cho cinema {$cinemaId}, seat type {$seatTypeId}, "
            . "format '{$format}' tại {$startsAt}.",
            [
                'reason' => self::MISSING,
                'cinema_id' => $cinemaId,
                'seat_type_id' => $seatTypeId,
                'format' => $format,
                'starts_at' => $startsAt,
            ]
        );
    }

    /** @param list<int> $ruleIds */
    public static function tie(int $cinemaId, int $seatTypeId, string $format, string $startsAt, int $priority, array $ruleIds): self
    {
        $ids = implode(', ', $ruleIds);

        return new self(
            self::TIE,
            "Đồng hạng: rule {$ids} cùng priority {$priority} đều khớp cho "
            . "cinema {$cinemaId}, seat type {$seatTypeId}, format '{$format}' tại {$startsAt}.",
            [
                'reason' => self::TIE,
                'cinema_id' => $cinemaId,
                'seat_type_id' => $seatTypeId,
                'format' => $format,
                'starts_at' => $startsAt,
                'priority' => $priority,
                'rule_ids' => $ruleIds,
            ]
        );
    }

    /**
     * @param int       $ruleId
     * @param string    $problem   Mô tả ngắn phần cấu hình hỏng, để log/UI hiểu.
     * @param list<int> $ruleIds   Toàn bộ candidate cùng chiều cơ bản (bối cảnh).
     */
    public static function brokenRule(
        int $ruleId,
        string $problem,
        int $cinemaId,
        int $seatTypeId,
        string $format,
        string $startsAt,
        array $ruleIds = []
    ): self {
        return new self(
            self::BROKEN_RULE,
            "Price rule {$ruleId} có cấu hình hỏng ({$problem}); không âm thầm bỏ qua để chọn giá khác.",
            [
                'reason' => self::BROKEN_RULE,
                'rule_id' => $ruleId,
                'problem' => $problem,
                'cinema_id' => $cinemaId,
                'seat_type_id' => $seatTypeId,
                'format' => $format,
                'starts_at' => $startsAt,
                'candidate_rule_ids' => $ruleIds,
            ]
        );
    }

    /** 'MISSING' | 'TIE' | 'BROKEN_RULE' — phân biệt 3 nguyên nhân. */
    public function reason(): string
    {
        return $this->context['reason'];
    }

    /** @return array<string,mixed> */
    public function context(): array
    {
        return $this->context;
    }

    public function statusCode(): int
    {
        return 500;
    }
}