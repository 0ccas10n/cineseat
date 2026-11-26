<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Nền cho POST suất chiếu: giữ nguyên parser của controller cũ (số nguyên canonical hoặc int,
 * mốc RFC 3339 có offset, token `updated_at`). Lỗi parse trả 422 như route cũ.
 */
abstract class ShowtimeWriteRequest extends AdminFormRequest
{
    private const RFC3339_PATTERN = '/\A(?<date>[0-9]{4}-[0-9]{2}-[0-9]{2})'
        . 'T(?<time>[0-9]{2}:[0-9]{2}:[0-9]{2})'
        . '(?:\.(?<fraction>[0-9]{1,6}))?'
        . '(?<offset>Z|[+-][0-9]{2}:[0-9]{2})\z/D';
    private const RFC3339_BASE_FORMAT = 'Y-m-d\TH:i:s';

    /** Token đồng thời đúng dạng `updated_at` mà detail trả về: UTC, đủ 6 chữ số microsecond. */
    private const REQUIRED_TOKEN_PATTERN = '/\A(?<date>[0-9]{4}-[0-9]{2}-[0-9]{2})'
        . 'T(?<time>[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6})Z\z/D';

    protected int $invalidStatus = 422;

    protected function requiredInteger(string $field): int
    {
        $value = $this->body()[$field] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || preg_match('/\A-?(?:0|[1-9][0-9]*)\z/', $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be an integer.");
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new InvalidArgumentException("{$field} is outside the supported integer range.");
        }

        return $parsed;
    }

    protected function positiveInteger(string $field): int
    {
        $value = $this->requiredInteger($field);
        if ($value <= 0) {
            throw new InvalidArgumentException("{$field} must be a positive integer.");
        }

        return $value;
    }

    protected function text(string $field): string
    {
        $value = $this->body()[$field] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException("{$field} must be a string.");
        }

        return $value;
    }

    public function startsAt(): DateTimeImmutable
    {
        return $this->parsed('starts_at');
    }

    public function salesOpenAt(): DateTimeImmutable
    {
        return $this->parsed('sales_open_at');
    }

    public function salesCloseAt(): DateTimeImmutable
    {
        return $this->parsed('sales_close_at');
    }

    // Không đặt tên `format()`: trùng method thương lượng nội dung của Request.
    public function screeningFormat(): string
    {
        return $this->parsed('format');
    }

    public function screeningLanguage(): string
    {
        return $this->parsed('language');
    }

    public function cleanupMinutes(): int
    {
        return $this->parsed('cleanup_minutes');
    }

    /**
     * Sáu trường lịch dùng chung cho tạo và sửa suất.
     *
     * @return array{starts_at:DateTimeImmutable,sales_open_at:DateTimeImmutable,
     *     sales_close_at:DateTimeImmutable,format:string,language:string,cleanup_minutes:int}
     */
    protected function schedule(): array
    {
        return [
            'starts_at' => $this->moment('starts_at'),
            'sales_open_at' => $this->moment('sales_open_at'),
            'sales_close_at' => $this->moment('sales_close_at'),
            'format' => $this->text('format'),
            'language' => $this->text('language'),
            'cleanup_minutes' => $this->requiredInteger('cleanup_minutes'),
        ];
    }

    protected function requiredToken(string $field): string
    {
        $value = $this->text($field);
        $parts = [];
        if (preg_match(self::REQUIRED_TOKEN_PATTERN, $value, $parts) !== 1) {
            throw new InvalidArgumentException("{$field} must be the updated_at value returned by detail.");
        }

        $token = $parts['date'] . ' ' . $parts['time'];
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $token, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d H:i:s.u') !== $token
        ) {
            throw new InvalidArgumentException("{$field} must be the updated_at value returned by detail.");
        }

        return $token;
    }

    private function moment(string $field): DateTimeImmutable
    {
        $value = $this->text($field);
        $parts = [];
        if (preg_match(self::RFC3339_PATTERN, $value, $parts) !== 1) {
            throw new InvalidArgumentException("{$field} must be an RFC 3339 timestamp with an offset.");
        }

        [$year, $month, $day] = array_map('intval', explode('-', $parts['date']));
        [$hour, $minute, $second] = array_map('intval', explode(':', $parts['time']));
        $offsetHour = $parts['offset'] === 'Z' ? 0 : (int) substr($parts['offset'], 1, 2);
        $offsetMinute = $parts['offset'] === 'Z' ? 0 : (int) substr($parts['offset'], 4, 2);
        if (
            !checkdate($month, $day, $year)
            || $hour > 23
            || $minute > 59
            || $second > 59
            || $offsetHour > 23
            || $offsetMinute > 59
        ) {
            throw new InvalidArgumentException("{$field} must be an RFC 3339 timestamp with an offset.");
        }

        $fraction = $parts['fraction'] ?? '';
        $offset = $parts['offset'] === 'Z' ? '+00:00' : $parts['offset'];
        $format = self::RFC3339_BASE_FORMAT . ($fraction === '' ? '' : '.u') . 'P';
        $normalized = $parts['date'] . 'T' . $parts['time']
            . ($fraction === '' ? '' : '.' . str_pad($fraction, 6, '0'))
            . $offset;
        $dateTime = DateTimeImmutable::createFromFormat('!' . $format, $normalized);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $dateTime === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $dateTime->format($format) !== $normalized
        ) {
            throw new InvalidArgumentException("{$field} must be an RFC 3339 timestamp with an offset.");
        }

        return $dateTime;
    }
}
