<?php

// Trang chủ và trang chi tiết phim.

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Requests\Public\MovieSlugRequest;
use App\Http\Responses\PublicResponses;
use App\Services\Catalog\MoviePresenter;
use App\Services\Catalog\PublicCatalogService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Response;
use Throwable;

/**
 * `try` chỉ bọc truy vấn: lỗi dữ liệu thành trang 503, không bị nuốt thành danh sách rỗng
 * hay đổi thành 404. Mỗi request dùng một mốc UTC cho cả phim lẫn lịch chiếu.
 */
final class HomeController
{
    public function index(PublicCatalogService $catalog, MoviePresenter $presenter): Response
    {
        $asOf = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $today = $asOf->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
        $locale = app()->getLocale();

        try {
            $rows = $catalog->nowShowing($asOf);
            $upcoming = $catalog->comingSoon($asOf, $today);
            $genres = $catalog->genreNamesByMovie(array_map(
                static fn (array $row): int => (int) $row['id'],
                [...$rows, ...$upcoming]
            ), $locale);
        } catch (Throwable $e) {
            return PublicResponses::unavailable('home', $e);
        }

        $withGenres = static fn (array $row): array => $presenter->localize($row, $locale)
            + ['genres' => $genres[(int) $row['id']] ?? []];
        $rows = array_map($withGenres, $rows);

        return PublicResponses::html('home.index', [
            'page_title' => 'CINEVERSE',
            'page_description' => 'Đặt vé xem phim online — nhanh chóng và dễ dàng.',
            'heroes' => $presenter->heroes($rows, 10),
            'movies' => array_map($presenter->card(...), $rows),
            'upcoming' => array_map($presenter->upcomingCard(...), array_map($withGenres, $upcoming)),
        ]);
    }

    public function movie(
        MovieSlugRequest $request,
        PublicCatalogService $catalog,
        MoviePresenter $presenter
    ): Response {
        $asOf = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $movie = $catalog->publishedMovieBySlug($request->validated('slug'));
        } catch (Throwable $e) {
            return PublicResponses::unavailable('movies.detail', $e);
        }

        if ($movie === null) {
            return PublicResponses::notFound();
        }

        $locale = app()->getLocale();
        try {
            $showtimes = $catalog->bookableShowtimesOfMovie((int) $movie['id'], $asOf);
            $movie['genres'] = $catalog->genreNamesByMovie([(int) $movie['id']], $locale)[(int) $movie['id']] ?? [];
        } catch (Throwable $e) {
            return PublicResponses::unavailable('movies.detail', $e);
        }
        $movie = $presenter->localize($movie, $locale);

        return PublicResponses::html('movies.detail', [
            'page_title' => $presenter->detailTitle($movie),
            'page_description' => $presenter->detailDescription($movie),
            'movie' => $presenter->detail($movie),
            'showtime_days' => $presenter->showtimeDays($showtimes),
        ]);
    }
}
