<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Tmdb\TmdbMovieReader;
use InvalidArgumentException;

/** Query của `GET /api/admin/tmdb/preview`. */
final class TmdbPreviewRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $id = $this->queryPositiveInt('tmdb_id');
        if ($id > TmdbMovieReader::MAX_TMDB_ID) {
            throw new InvalidArgumentException('tmdb_id is outside the supported range.');
        }

        return ['tmdb_id' => $id];
    }

    public function tmdbId(): int
    {
        return $this->parsed('tmdb_id');
    }
}
