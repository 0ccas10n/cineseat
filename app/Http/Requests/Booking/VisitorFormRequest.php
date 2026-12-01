<?php

declare(strict_types=1);

namespace App\Http\Requests\Booking;

use App\Http\Requests\Admin\FormBody;
use App\Http\Responses\PublicResponses;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use InvalidArgumentException;

/**
 * Nền cho input của API giữ ghế/đặt vé: giữ nguyên parser của controller cũ (không dùng rule
 * `integer`/`array` của framework vì chúng nhận nhiều dạng hơn). Body theo ngữ nghĩa `$_POST`.
 * Phiên và CSRF đã được VisitorApiGate kiểm trước đó.
 */
abstract class VisitorFormRequest extends FormRequest
{
    private const CANONICAL_ID = '/\A[1-9][0-9]{0,18}\z/D';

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
            $this->reject(422, 'invalid_request');
        }
    }

    /** @param array<string,mixed> $extra */
    protected function reject(int $status, string $error, array $extra = []): never
    {
        throw new HttpResponseException(PublicResponses::json(
            ['ok' => false, 'error' => $error] + $extra,
            $status,
            JSON_UNESCAPED_UNICODE
        ));
    }

    protected function postValue(string $field): mixed
    {
        return FormBody::of($this)[$field] ?? null;
    }

    protected function queryValue(string $field): mixed
    {
        return $this->query->all()[$field] ?? null;
    }

    protected function id(mixed $value): int
    {
        if (!is_string($value) || preg_match(self::CANONICAL_ID, $value) !== 1) {
            throw new InvalidArgumentException('id phải là số nguyên dương.');
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new InvalidArgumentException('id vượt miền số nguyên.');
        }

        return $parsed;
    }

    protected function code(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('code phải là chuỗi.');
        }

        return $value;
    }
}
