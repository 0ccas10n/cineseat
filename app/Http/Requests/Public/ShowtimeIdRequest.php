<?php

declare(strict_types=1);

namespace App\Http\Requests\Public;

use App\Http\Responses\PublicResponses;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * `showtime_id` của trang ghế và API: chuỗi số nguyên dương trong miền int64, loại trước khi truy vấn.
 * Trang trả 404; API trả 400 vì JS cần phân biệt "yêu cầu sai" với "suất không bán".
 */
final class ShowtimeIdRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function validationData(): array
    {
        return $this->query->all();
    }

    /** @return array<string,list<mixed>> */
    public function rules(): array
    {
        return ['showtime_id' => [
            'bail',
            'required',
            'string',
            'regex:/^[1-9][0-9]{0,18}$/',
            // So trước khi ép kiểu: `(int)` bão hòa ở PHP_INT_MAX sẽ tra nhầm một suất khác.
            static function (string $attribute, mixed $value, Closure $fail): void {
                $digits = rtrim((string) $value, "\n");
                if (strlen($digits) === 19 && strcmp($digits, (string) PHP_INT_MAX) > 0) {
                    $fail('showtime_id vượt miền int64.');
                }
            },
        ]];
    }

    public function showtimeId(): int
    {
        return (int) $this->validated('showtime_id');
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException($this->is('api/*')
            ? PublicResponses::jsonError(400, 'invalid_request')
            : PublicResponses::notFound());
    }
}
