<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** Lưu trữ phim: id và token chống ghi đè. */
final class MovieArchiveRequest extends AdminFormRequest
{
    protected function parse(): array
    {
        $this->rejectFields(MovieCreateRequest::PROTECTED_FIELDS);

        return [
            'movie_id' => $this->postPositiveInt('movie_id'),
            'token' => $this->expectedUpdatedAt(),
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
}
