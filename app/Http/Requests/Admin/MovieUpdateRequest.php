<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AdminMovieService;

/** Form sửa phim: id, token chống ghi đè và mười một trường. */
final class MovieUpdateRequest extends AdminFormRequest
{
    protected function parse(): array
    {
        $this->rejectFields(MovieCreateRequest::PROTECTED_FIELDS);

        return [
            'movie_id' => $this->postPositiveInt('movie_id'),
            'token' => $this->expectedUpdatedAt(),
            'fields' => $this->postStrings(AdminMovieService::FORM_FIELDS),
        ];
    }

    public function movieId(): int
    {
        return $this->parsed('movie_id');
    }

    public function token(): ?string
    {
        return $this->parsed('token');
    }

    /** @return array<string,string> */
    public function fields(): array
    {
        return $this->parsed('fields');
    }
}
