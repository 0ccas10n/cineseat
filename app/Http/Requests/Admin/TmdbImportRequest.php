<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Tmdb\TmdbMovieReader;
use InvalidArgumentException;

/**
 * Form `POST /api/admin/tmdb/import`: chỉ id, dấu vân tay bản đã xem và token; không nhận dữ liệu phim từ trình
 * duyệt. Miền thời lượng do service trả mã riêng.
 */
final class TmdbImportRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $strings = $this->postStrings(['tmdb_id', 'fingerprint', 'movie_id', 'duration_minutes']);
        $movieId = $strings['movie_id'] === '' ? null : $this->postPositiveInt('movie_id');
        $tmdbId = $this->postPositiveInt('tmdb_id');
        if ($tmdbId > TmdbMovieReader::MAX_TMDB_ID
            || preg_match('/\A[0-9a-f]{64}\z/D', $strings['fingerprint']) !== 1
            || preg_match('/\A(0|[1-9][0-9]{0,5})?\z/D', $strings['duration_minutes']) !== 1) {
            throw new InvalidArgumentException('Import form is malformed.');
        }

        return [
            'tmdb_id' => $tmdbId,
            'fingerprint' => $strings['fingerprint'],
            'movie_id' => $movieId,
            'token' => $this->expectedUpdatedAt(),
            'duration' => $strings['duration_minutes'] === '' ? null : (int) $strings['duration_minutes'],
        ];
    }

    public function tmdbId(): int
    {
        return $this->parsed('tmdb_id');
    }

    public function fingerprint(): string
    {
        return $this->parsed('fingerprint');
    }

    public function movieId(): ?int
    {
        return $this->parsed('movie_id');
    }

    public function expectedToken(): ?string
    {
        return $this->parsed('token');
    }

    public function durationMinutes(): ?int
    {
        return $this->parsed('duration');
    }
}
