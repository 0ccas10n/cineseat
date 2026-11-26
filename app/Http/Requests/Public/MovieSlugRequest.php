<?php

declare(strict_types=1);

namespace App\Http\Requests\Public;

use App\Http\Responses\PublicResponses;
use App\Services\Catalog\MoviePresenter;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/** `GET /movies?slug=`: slug thiếu, sai định dạng hoặc là mảng ⇒ 404 trước khi đọc catalog. */
final class MovieSlugRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function validationData(): array
    {
        // Chỉ đọc query string như route cũ; body của request GET không được tính.
        return $this->query->all();
    }

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return ['slug' => ['bail', 'required', 'string', 'regex:' . MoviePresenter::SLUG_PATTERN]];
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(PublicResponses::notFound());
    }
}
