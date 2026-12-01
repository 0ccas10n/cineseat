<?php

declare(strict_types=1);

namespace App\Services\Payment;

use DateTimeImmutable;
use DateTimeZone;

/** Kiểm dữ liệu người vận hành nhập (M7 D11), dùng chung cho sổ hoàn tiền và đối soát tay. */
final class OperatorInput
{
    /** Chuỗi một dòng 1..$max ký tự, không ký tự điều khiển (kể cả ở hai đầu), đã cắt dấu cách hai đầu; sai ⇒ null. */
    public static function text(?string $value, int $max): ?string
    {
        $value = trim((string) $value, ' ');

        return preg_match('/\A[^\p{C}\p{Zl}\p{Zp}]{1,' . $max . '}\z/Du', $value) === 1 ? $value : null;
    }

    /** Giờ UTC `Y-m-d H:i:s[.u]` chuẩn hóa về DATETIME(6) để so được với giá trị đọc lại; sai ⇒ null. */
    public static function utc(?string $value): ?string
    {
        $value = (string) $value;
        // Chặn dạng trước khi parse: byte NUL làm `createFromFormat` ném `ValueError`.
        if (preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?\z/D', $value) !== 1) {
            return null;
        }
        $format = str_contains($value, '.') ? '!Y-m-d H:i:s.u' : '!Y-m-d H:i:s';
        $parsed = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $parsed->format('Y-m-d H:i:s.u');
    }
}
