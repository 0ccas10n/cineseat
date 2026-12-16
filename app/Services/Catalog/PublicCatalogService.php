<?php

// Truy vấn đọc cho các trang và API công khai (phim, suất chiếu, ghế, đồ ăn).

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Models\Concession;
use App\Models\Movie;
use App\Models\Showtime;
use App\Models\ShowtimeSeat;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * Mọi method trả mảng giá trị thô (`toBase()`), không qua cast của model: cột `status`
 * có collation không phân biệt hoa thường nên giá trị lệch hoa thường qua được CHECK,
 * đọc qua cast enum sẽ ném `ValueError` thay vì hiện "Không rõ" (Q-P5-4).
 *
 * Mốc `$asOf` do caller truyền vào; connection tự đổi sang UTC kèm micro giây khi bind.
 * Lỗi DB ném nguyên `QueryException`.
 */
final class PublicCatalogService
{
    private const MOVIE_COLUMNS = [
        'movies.id', 'movies.slug', 'movies.title', 'movies.title_en', 'movies.original_title', 'movies.overview',
        'movies.overview_en',
        'movies.duration_minutes', 'movies.release_date', 'movies.age_rating',
        'movies.poster_path', 'movies.poster_path_en', 'movies.backdrop_path', 'movies.trailer_key',
    ];

    /**
     * Phim `published` có ít nhất một suất đang bán.
     *
     * @return list<array<string,mixed>>
     */
    public function nowShowing(DateTimeImmutable $asOf): array
    {
        return self::rows(
            Movie::query()
                ->select(self::MOVIE_COLUMNS)
                ->where('movies.status', 'published')
                ->whereExists(static function (Builder $showtimes) use ($asOf): void {
                    $showtimes->selectRaw('1')
                        ->from('showtimes')
                        ->whereColumn('showtimes.movie_id', 'movies.id');
                    self::onSale($showtimes, $asOf);
                })
                ->orderByDesc('movies.release_date')
                ->orderBy('movies.id')
        );
    }

    /**
     * Phim `published` chưa có suất đang bán nhưng sắp ra mắt: ngày phát hành sau `$today` (ngày theo múi giờ
     * hiển thị) hoặc đã có suất `open` chưa bắt đầu mà cửa sổ bán chưa mở. Phim ra mắt sớm nhất đứng đầu.
     *
     * @return list<array<string,mixed>>
     */
    public function comingSoon(DateTimeImmutable $asOf, string $today, int $limit = 24): array
    {
        return self::rows(
            Movie::query()
                ->select(self::MOVIE_COLUMNS)
                ->where('movies.status', 'published')
                ->whereNotExists(static function (Builder $showtimes) use ($asOf): void {
                    $showtimes->selectRaw('1')
                        ->from('showtimes')
                        ->whereColumn('showtimes.movie_id', 'movies.id');
                    self::onSale($showtimes, $asOf);
                })
                ->where(static function (EloquentBuilder $upcoming) use ($asOf, $today): void {
                    $upcoming->where('movies.release_date', '>', $today)
                        ->orWhereExists(static function (Builder $showtimes) use ($asOf): void {
                            $showtimes->selectRaw('1')
                                ->from('showtimes')
                                ->whereColumn('showtimes.movie_id', 'movies.id')
                                ->where('showtimes.status', 'open')
                                ->where('showtimes.starts_at', '>', $asOf)
                                ->where('showtimes.sales_open_at', '>', $asOf);
                        });
                })
                ->orderByRaw('movies.release_date IS NULL')
                ->orderBy('movies.release_date')
                ->orderBy('movies.id')
                ->limit($limit)
        );
    }

    /**
     * Tên thể loại theo phim, xếp theo tên. `en`: tên tiếng Anh, thiếu thì dùng tên tiếng Việt.
     *
     * @param list<int> $movieIds
     * @return array<int,list<string>>
     */
    public function genreNamesByMovie(array $movieIds, string $locale = 'vi'): array
    {
        if ($movieIds === []) {
            return [];
        }

        // Biểu thức hằng, không chứa dữ liệu người dùng.
        $name = $locale === 'en' ? "COALESCE(NULLIF(TRIM(genres.name_en), ''), genres.name)" : 'genres.name';
        $names = [];
        $rows = Movie::query()->getConnection()->table('movie_genres')
            ->join('genres', 'genres.id', '=', 'movie_genres.genre_id')
            ->whereIn('movie_genres.movie_id', $movieIds)
            ->selectRaw("movie_genres.movie_id, {$name} AS name")
            ->orderByRaw($name)
            ->get();
        foreach ($rows as $row) {
            $names[(int) $row->movie_id][] = (string) $row->name;
        }

        return $names;
    }

    /** @return array<string,mixed>|null */
    public function publishedMovieBySlug(string $slug): ?array
    {
        return self::rows(
            Movie::query()
                ->select(self::MOVIE_COLUMNS)
                ->where('movies.slug', $slug)
                ->where('movies.status', 'published')
                ->limit(1)
        )[0] ?? null;
    }

    /** @return list<array<string,mixed>> */
    public function bookableShowtimesOfMovie(int $movieId, DateTimeImmutable $asOf): array
    {
        $query = self::withRoomAndCinema(Showtime::query())
            ->select([
                'showtimes.id', 'showtimes.movie_id', 'showtimes.room_id', 'showtimes.starts_at',
                'showtimes.format', 'showtimes.language',
                'rooms.code as room_code', 'rooms.name as room_name',
                'cinemas.id as cinema_id', 'cinemas.code as cinema_code', 'cinemas.name as cinema_name',
            ])
            ->where('showtimes.movie_id', $movieId);
        self::onSale($query->getQuery(), $asOf);

        return self::rows($query->orderBy('showtimes.starts_at')->orderBy('showtimes.id'));
    }

    /**
     * Suất đang bán của phim `published`.
     *
     * @return array<string,mixed>|null
     */
    public function bookableShowtime(int $showtimeId, DateTimeImmutable $asOf): ?array
    {
        $query = self::withRoomAndCinema(Showtime::query())
            ->join('movies', 'movies.id', '=', 'showtimes.movie_id')
            ->select([
                'showtimes.id', 'showtimes.movie_title_snapshot', 'movies.title_en as movie_title_en', 'showtimes.starts_at',
                'showtimes.format', 'showtimes.language', 'showtimes.duration_minutes_snapshot',
                'rooms.code as room_code', 'rooms.name as room_name',
                'cinemas.name as cinema_name',
            ])
            ->where('showtimes.id', $showtimeId)
            ->where('movies.status', 'published');
        self::onSale($query->getQuery(), $asOf);

        return self::rows($query->limit(1))[0] ?? null;
    }

    /** @return list<array<string,mixed>> */
    public function showtimeSeats(int $showtimeId): array
    {
        return self::rows(
            ShowtimeSeat::query()
                ->select([
                    'seat_id', 'seat_code_snapshot', 'row_label_snapshot', 'col_index_snapshot',
                    'seat_type_snapshot', 'price_vnd', 'status', 'row_index_snapshot', 'expires_at',
                ])
                ->where('showtime_id', $showtimeId)
                ->orderBy('row_label_snapshot')
                ->orderBy('col_index_snapshot')
                ->orderBy('seat_id')
        );
    }

    /** @return list<array{id:int,sku:string,name:string,priceVnd:int,imagePath:?string}> */
    public function activeConcessions(): array
    {
        $rows = self::rows(
            Concession::query()
                ->select(['id', 'sku', 'name', 'price_vnd', 'image_path'])
                ->where('is_active', 1)
                ->orderBy('name')
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'sku' => (string) $row['sku'],
            'name' => (string) $row['name'],
            'priceVnd' => (int) $row['price_vnd'],
            'imagePath' => $row['image_path'] === null ? null : (string) $row['image_path'],
        ], $rows);
    }

    private static function withRoomAndCinema(EloquentBuilder $showtimes): EloquentBuilder
    {
        return $showtimes
            ->join('rooms', 'rooms.id', '=', 'showtimes.room_id')
            ->join('cinemas', 'cinemas.id', '=', 'rooms.cinema_id');
    }

    /** Suất `open`, trong cửa sổ bán (thiếu mốc coi như không bán) và chưa bắt đầu tại `$asOf`. */
    private static function onSale(Builder $query, DateTimeImmutable $asOf): void
    {
        $query->where('showtimes.status', 'open')
            ->whereNotNull('showtimes.sales_open_at')
            ->where('showtimes.sales_open_at', '<=', $asOf)
            ->whereNotNull('showtimes.sales_close_at')
            ->where('showtimes.sales_close_at', '>', $asOf)
            ->where('showtimes.starts_at', '>', $asOf);
    }

    /** @return list<array<string,mixed>> */
    private static function rows(EloquentBuilder $query): array
    {
        return array_values($query->toBase()->get()->map(static fn (object $row): array => (array) $row)->all());
    }
}
