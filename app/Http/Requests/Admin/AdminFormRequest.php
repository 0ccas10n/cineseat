<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Responses\AdminResponses;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use InvalidArgumentException;

/**
 * Nền cho input của API quản trị: giữ nguyên parser nghiêm ngặt của controller cũ (không dùng rule
 * `integer`/`date` của framework vì chúng nhận nhiều dạng hơn). Lỗi parse trả `invalid_request`;
 * lỗi nghiệp vụ do service ném và controller đổi mã. Quyền đã được AdminGate kiểm trước đó.
 */
abstract class AdminFormRequest extends FormRequest
{
    private const UPDATED_AT_TOKEN_PATTERN = '/\A(?<date>[0-9]{4}-[0-9]{2}-[0-9]{2})'
        . 'T(?<time>[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6})Z\z/D';

    /** Mã HTTP khi parse lỗi: 400, riêng POST suất chiếu cũ dùng 422. */
    protected int $invalidStatus = 400;

    /** Route tiền gửi `no-store` cả khi parse lỗi. */
    protected bool $noStore = false;

    /** @var array<string,mixed> */
    private array $parsed = [];

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function validationData(): array
    {
        return [];
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [];
    }

    /** Giá trị đã parse; request con bọc lại bằng accessor có kiểu. */
    protected function parsed(string $key): mixed
    {
        return $this->parsed[$key];
    }

    /**
     * @return array<string,mixed>
     * @throws InvalidArgumentException input sai dạng
     */
    abstract protected function parse(): array;

    protected function passedValidation(): void
    {
        try {
            $this->parsed = $this->parse();
        } catch (InvalidArgumentException) {
            $response = AdminResponses::jsonError($this->invalidStatus, 'invalid_request');
            if ($this->noStore) {
                $response->header('Cache-Control', 'no-store');
            }
            throw new HttpResponseException($response);
        }
    }

    /** @return array<array-key,mixed> */
    protected function body(): array
    {
        return FormBody::of($this);
    }

    /** Số nguyên dương canonical ở query; thiếu thì lấy mặc định (không mặc định ⇒ bắt buộc). */
    protected function queryPositiveInt(string $field, ?int $default = null): int
    {
        $value = $this->query->all()[$field] ?? null;
        if ($value === null) {
            if ($default === null) {
                throw new InvalidArgumentException("{$field} is required.");
            }

            return $default;
        }

        return $this->positiveInt($field, $value);
    }

    /** @return array{page:int,per_page:int} */
    protected function pagination(): array
    {
        $page = $this->queryPositiveInt('page', 1);
        $perPage = $this->queryPositiveInt('per_page', 20);
        if ($perPage > 100 || ($page - 1) > intdiv(PHP_INT_MAX, $perPage)) {
            throw new InvalidArgumentException('Pagination is outside the supported range.');
        }

        return ['page' => $page, 'per_page' => $perPage];
    }

    protected function postPositiveInt(string $field): int
    {
        return $this->positiveInt($field, $this->body()[$field] ?? null);
    }

    /** Chuỗi tùy chọn: vắng hoặc rỗng là null; kiểu khác chuỗi là sai dạng. */
    protected function postOptionalString(string $field): ?string
    {
        $value = $this->body()[$field] ?? '';
        if (!is_string($value)) {
            throw new InvalidArgumentException("{$field} must be a string.");
        }

        return $value === '' ? null : $value;
    }

    /** Giờ UTC RFC 3339 (hậu tố `Z` hoặc `+00:00`, tối đa 6 chữ số lẻ) đổi sang `Y-m-d H:i:s[.u]`; ngày do service kiểm. */
    protected function postUtcTimestamp(string $field): string
    {
        $value = $this->body()[$field] ?? null;
        $parts = [];
        if (!is_string($value)
            || preg_match('/\A(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)(?:Z|\+00:00)\z/D', $value, $parts) !== 1) {
            throw new InvalidArgumentException("{$field} must be a UTC RFC 3339 timestamp.");
        }

        return $parts[1] . ' ' . $parts[2];
    }

    /** @param list<string> $fields */
    protected function rejectFields(array $fields): void
    {
        $body = $this->body();
        foreach ($fields as $field) {
            if (array_key_exists($field, $body)) {
                throw new InvalidArgumentException("{$field} không ghi được qua API này.");
            }
        }
    }

    /**
     * Các trường form phải có mặt và là chuỗi (rỗng được); nội dung do service kiểm.
     *
     * @param list<string> $names
     * @return array<string,string>
     */
    protected function postStrings(array $names): array
    {
        $body = $this->body();
        $fields = [];
        foreach ($names as $name) {
            $value = $body[$name] ?? null;
            if (!is_string($value)) {
                throw new InvalidArgumentException("{$name} must be a string.");
            }
            $fields[$name] = $value;
        }

        return $fields;
    }

    /**
     * Chuỗi rỗng ⇔ detail trả `updated_at: null`; còn lại phải đúng dạng UTC 6 chữ số.
     * Trả token dạng DATETIME(6) `Y-m-d H:i:s.uuuuuu` cho service.
     */
    protected function expectedUpdatedAt(): ?string
    {
        $value = $this->body()['expected_updated_at'] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('expected_updated_at is required.');
        }
        if ($value === '') {
            return null;
        }

        $parts = [];
        if (preg_match(self::UPDATED_AT_TOKEN_PATTERN, $value, $parts) !== 1) {
            throw new InvalidArgumentException('expected_updated_at must be the updated_at value returned by detail.');
        }
        $token = $parts['date'] . ' ' . $parts['time'];
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $token, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d H:i:s.u') !== $token
        ) {
            throw new InvalidArgumentException('expected_updated_at must be the updated_at value returned by detail.');
        }

        return $token;
    }

    private function positiveInt(string $field, mixed $value): int
    {
        if (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be a positive integer.");
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new InvalidArgumentException("{$field} is outside the supported integer range.");
        }

        return $parsed;
    }
}
