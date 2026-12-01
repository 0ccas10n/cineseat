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

        try {
            $rows = $catalog->nowShowing($asOf);
        } catch (Throwable $e) {
            return PublicResponses::unavailable('home', $e);
        }

        return PublicResponses::html('home.index', [
            'page_title' => 'Cinema Booking',
            'page_description' => 'Đặt vé xem phim online — nhanh chóng và dễ dàng.',
            'hero' => $presenter->hero($rows),
            'movies' => array_map($presenter->card(...), $rows),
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

        try {
            $showtimes = $catalog->bookableShowtimesOfMovie((int) $movie['id'], $asOf);
        } catch (Throwable $e) {
            return PublicResponses::unavailable('movies.detail', $e);
        }

        return PublicResponses::html('movies.detail', [
            'page_title' => $presenter->detailTitle($movie),
            'page_description' => $presenter->detailDescription($movie),
            'movie' => $presenter->detail($movie),
            'showtime_days' => $presenter->showtimeDays($showtimes),
        ]);
    }
}
