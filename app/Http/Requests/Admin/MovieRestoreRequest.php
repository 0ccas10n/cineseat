<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** Khôi phục phim đã lưu trữ về nháp: id và token chống ghi đè. */
final class MovieRestoreRequest extends AdminFormRequest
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
