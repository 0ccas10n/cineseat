<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Định dạng giá trị DB cho JSON quản trị, dùng chung giữa phim, phòng và suất chiếu. */
trait FormatsAdminValues
{
    private function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    private function utcDateTime(mixed $value): string
    {
        $formatted = $this->nullableUtcDateTime($value);
        if ($formatted === null) {
            throw new RuntimeException('Required UTC datetime is missing.');
        }

        return $formatted;
    }

    private function nullableUtcDateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new RuntimeException('UTC datetime has an unexpected type.');
        }

        $utc = new DateTimeZone('UTC');
        foreach (['!Y-m-d H:i:s.u', '!Y-m-d H:i:s'] as $format) {
            $dateTime = DateTimeImmutable::createFromFormat($format, $value, $utc);
            $errors = DateTimeImmutable::getLastErrors();
            if ($dateTime !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $dateTime->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z');
            }
        }

        throw new RuntimeException('UTC datetime has an unexpected format.');
    }
}
