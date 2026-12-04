<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Kiểm định dạng số điện thoại Việt Nam, dùng chung cho đặt vé và đăng ký.
 * Cho phép dấu cách, chấm, gạch ngang khi khách gõ; số được lưu nguyên như khách nhập.
 */
final class PhoneNumber
{
    /** Đầu 0 hoặc +84: di động 3/5/7/8/9 kèm 8 chữ số, hoặc cố định 2 kèm 9 chữ số. */
    private const PATTERN = '/\A(?:\+84|0)(?:[35789]\d{8}|2\d{9})\z/';

    public static function isValid(string $phone): bool
    {
        return preg_match(self::PATTERN, preg_replace('/[\s.\-]/u', '', $phone) ?? '') === 1;
    }
}
