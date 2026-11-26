<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** `GET /api/admin/movies/detail?movie_id=N`. */
final class MovieDetailRequest extends AdminFormRequest
{
    protected function parse(): array
    {
        return ['movie_id' => $this->queryPositiveInt('movie_id')];
    }

    public function movieId(): int
    {
        return $this->parsed('movie_id');
    }
}
