<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services\Catalog;

use App\Services\Catalog\MoviePresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Logic chuẩn hoá phim và suất chiếu, port từ phần thuần của `HomeControllerTest`. */
final class MoviePresenterTest extends TestCase
{
    private string $previousTimezone;
    private MoviePresenter $presenter;

    protected function setUp(): void
    {
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Ho_Chi_Minh');
        $this->presenter = new MoviePresenter();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);
    }

    public static function posterProvider(): iterable
    {
        yield 'thiếu' => [null, null];
        yield 'rỗng' => ['   ', null];
        yield 'không phải chuỗi' => [12, null];
        yield 'javascript' => ['javascript:alert(1)', null];
        yield 'data' => ['data:text/html,x', null];
        yield 'protocol-relative' => ['//evil.com/a.jpg', null];
        yield 'backslash' => ['/\evil.com/x.jpg', null];
        yield 'ký tự điều khiển' => ["/a\nb.jpg", null];
        yield 'http' => ['http://cdn.example.com/a.jpg', null];
        yield 'https có khoảng trắng' => ['https://cdn.example.com/a b.jpg', null];
        yield 'https có nháy' => ['https://cdn.example.com/a".jpg', null];
        yield 'https' => ['https://cdn.example.com/a.jpg', 'https://cdn.example.com/a.jpg'];
        yield 'nội bộ' => ['/assets/posters/b.jpg', '/assets/posters/b.jpg'];
        yield 'nội bộ được cắt khoảng trắng' => ['  /a.jpg  ', '/a.jpg'];
        // Đường dẫn nội bộ giữ nguyên ký tự nháy; view chịu trách nhiệm escape.
        yield 'nội bộ có nháy' => ['/poster.jpg" onerror="alert(1)', '/poster.jpg" onerror="alert(1)'];
    }

    #[DataProvider('posterProvider')]
    public function testSafePosterUrl(mixed $input, ?string $expected): void
    {
        $this->assertSame($expected, $this->presenter->safePosterUrl($input));
    }

    public static function slugProvider(): iterable
    {
        yield 'hợp lệ' => ['phim-1', 'phim-1'];
        yield 'dài 200' => [str_repeat('a', 200), str_repeat('a', 200)];
        yield 'dài 201' => [str_repeat('a', 201), null];
        yield 'rỗng' => ['', null];
        yield 'bắt đầu gạch nối' => ['-a', null];
        yield 'chữ hoa và khoảng trắng' => ['Slug Không Hợp Lệ', null];
        yield 'đường dẫn' => ['../x', null];
        yield 'mảng' => [['a'], null];
        yield 'null' => [null, null];
    }

    #[DataProvider('slugProvider')]
    public function testSafeSlug(mixed $input, ?string $expected): void
    {
        $this->assertSame($expected, $this->presenter->safeSlug($input));
    }

    public function test_localize_en_uses_english_title_overview_and_poster(): void
    {
        $row = ['title' => 'Ma Trận', 'title_en' => 'The Matrix', 'overview' => 'Mô tả', 'overview_en' => 'Overview',
            'poster_path' => '/vi.jpg', 'poster_path_en' => '/en.jpg'];

        $this->assertSame(['title' => 'The Matrix', 'title_en' => 'The Matrix', 'overview' => 'Overview',
            'overview_en' => 'Overview', 'poster_path' => '/en.jpg', 'poster_path_en' => '/en.jpg'],
            $this->presenter->localize($row, 'en'));
    }

    public function test_localize_en_falls_back_to_vietnamese_when_english_blank(): void
    {
        foreach ([null, '  '] as $blank) {
            $row = ['title' => 'Ma Trận', 'title_en' => $blank, 'overview' => 'Mô tả', 'overview_en' => $blank,
                'poster_path' => '/vi.jpg', 'poster_path_en' => $blank];

            $this->assertSame($row, $this->presenter->localize($row, 'en'));
        }
        $this->assertSame(['title' => 'Ma Trận'], $this->presenter->localize(['title' => 'Ma Trận'], 'en'));
    }

    public function test_localize_vi_returns_row_unchanged(): void
    {
        $row = ['title' => 'Ma Trận', 'title_en' => 'The Matrix', 'overview' => 'Mô tả', 'overview_en' => 'Overview'];

        $this->assertSame($row, $this->presenter->localize($row, 'vi'));
    }

    public function test_localize_showtime_uses_english_title_only_for_en(): void
    {
        $row = ['id' => 7, 'movie_title_snapshot' => 'Ma Trận', 'movie_title_en' => 'The Matrix'];

        $this->assertSame('The Matrix', $this->presenter->localizeShowtime($row, 'en')['movie_title_snapshot']);
        $this->assertSame($row, $this->presenter->localizeShowtime($row, 'vi'));
        foreach ([null, '  '] as $blank) {
            $blankRow = ['movie_title_snapshot' => 'Ma Trận', 'movie_title_en' => $blank];
            $this->assertSame($blankRow, $this->presenter->localizeShowtime($blankRow, 'en'));
        }
        $this->assertSame(['movie_title_snapshot' => 'Ma Trận'], $this->presenter->localizeShowtime(['movie_title_snapshot' => 'Ma Trận'], 'en'));
    }

    public function testCardKeepsOnlyDisplayedFields(): void
    {
        $card = $this->presenter->card([
            'id' => 5, 'title' => 'Phim A', 'duration_minutes' => '100', 'age_rating' => '  ',
            'poster_path' => 'javascript:alert(1)', 'slug' => 'phim-a', 'price_vnd' => 1,
        ]);

        $this->assertSame([
            'title' => 'Phim A', 'duration_minutes' => 100, 'age_rating' => null,
            'poster_url' => null, 'slug' => 'phim-a', 'genres' => [],
        ], $card);
        $this->assertSame('T13', $this->presenter->card(['age_rating' => ' T13 '])['age_rating']);
    }

    public function testDetailNullsBlankOptionalFields(): void
    {
        $detail = $this->presenter->detail([
            'slug' => 'Rác', 'title' => 'Phim A', 'original_title' => ' ', 'overview' => '',
            'duration_minutes' => 90, 'release_date' => '2026-01-15', 'age_rating' => null,
            'poster_path' => '/a.jpg',
        ]);

        $this->assertSame([
            'slug' => null, 'title' => 'Phim A', 'original_title' => null, 'overview' => null,
            'duration_minutes' => 90, 'release_date' => '2026-01-15', 'age_rating' => null,
            'poster_url' => '/a.jpg', 'genres' => [], 'trailer_url' => null,
        ], $detail);
        // Giá trị không rỗng giữ nguyên, kể cả khoảng trắng hai đầu.
        $this->assertSame(' T13 ', $this->presenter->detail(['age_rating' => ' T13 '])['age_rating']);
    }

    public function testHeroesSkipRowsWithoutSafeBackdropOrSlug(): void
    {
        $heroes = $this->presenter->heroes([
            ['title' => 'Không ảnh', 'slug' => 'khong-anh', 'backdrop_path' => null],
            ['title' => 'Ảnh xấu', 'slug' => 'anh-xau', 'backdrop_path' => '//evil.test/a.jpg'],
            ['title' => 'Slug xấu', 'slug' => 'Sai Slug', 'backdrop_path' => '/b.jpg'],
            ['title' => 'Phim B', 'slug' => 'phim-b', 'backdrop_path' => 'https://cdn.example.com/b.jpg',
                'overview' => ' ', 'duration_minutes' => '100', 'age_rating' => null],
        ]);

        $this->assertSame([[
            'title' => 'Phim B', 'slug' => 'phim-b', 'overview' => null, 'duration_minutes' => 100,
            'age_rating' => null, 'backdrop_url' => 'https://cdn.example.com/b.jpg',
            'poster_url' => null, 'genres' => [], 'trailer_url' => null,
        ]], $heroes);
        $this->assertSame([], $this->presenter->heroes([]));
    }

    public function testHeroesKeepOrderAndStopAtLimit(): void
    {
        $rows = array_map(
            static fn (int $i): array => ['title' => "Phim $i", 'slug' => "phim-$i", 'backdrop_path' => "/$i.jpg"],
            range(1, 7)
        );

        $this->assertSame(['Phim 1', 'Phim 2', 'Phim 3', 'Phim 4', 'Phim 5'], array_column($this->presenter->heroes($rows), 'title'));
        $this->assertSame(['Phim 1', 'Phim 2'], array_column($this->presenter->heroes($rows, 2), 'title'));
    }

    public function testCardKeepsFirstThreeDistinctGenreNames(): void
    {
        $card = $this->presenter->card(['genres' => [' Hành động ', 'Hành động', '', 7, 'Hài', 'Kinh dị', 'Tâm lý']]);

        $this->assertSame(['Hành động', 'Hài', 'Kinh dị'], $card['genres']);
        $this->assertSame([], $this->presenter->card(['genres' => 'Hài'])['genres']);
        $this->assertSame(
            ['Hành động', 'Hài', 'Kinh dị', 'Tâm lý'],
            $this->presenter->detail(['genres' => ['Hành động', 'Hài', 'Kinh dị', 'Tâm lý']])['genres']
        );
    }

    public function testTrailerUrlOnlyAcceptsYoutubeKey(): void
    {
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $this->presenter->trailerUrl('dQw4w9WgXcQ'));
        $this->assertNull($this->presenter->trailerUrl('https://evil.test/x'));
        $this->assertNull($this->presenter->trailerUrl('a"onmouseover=x'));
        $this->assertNull($this->presenter->trailerUrl("abc
"));
        $this->assertNull($this->presenter->trailerUrl(''));
        $this->assertNull($this->presenter->trailerUrl(null));
        $this->assertSame(
            'https://www.youtube.com/watch?v=k-1_Z',
            $this->presenter->heroes([['slug' => 'phim-t', 'backdrop_path' => '/t.jpg', 'trailer_key' => 'k-1_Z']])[0]['trailer_url']
        );
    }

    public function testUpcomingCardAddsDisplayReleaseDate(): void
    {
        $this->assertSame('05/01/2027', $this->presenter->upcomingCard(['release_date' => '2027-01-05'])['release_date']);
        $this->assertNull($this->presenter->upcomingCard(['release_date' => null])['release_date']);
        $this->assertNull($this->presenter->upcomingCard(['release_date' => '05/01/2027'])['release_date']);
    }

    public function testHeroShortensLongOverview(): void
    {
        [$hero] = $this->presenter->heroes([
            ['slug' => 'phim-c', 'backdrop_path' => '/c.jpg', 'overview' => str_repeat('ạ', 300), 'age_rating' => ' T13 '],
        ]);

        $this->assertSame(str_repeat('ạ', 219) . '…', $hero['overview']);
        $this->assertSame('T13', $hero['age_rating']);
    }

    public function testShowtimeDaysUseDisplayTimezoneForBothDateAndTime(): void
    {
        $days = $this->presenter->showtimeDays([
            // 16:30 UTC = 23:30 cùng ngày; 18:30 UTC = 01:30 ngày kế tiếp ở Việt Nam.
            ['id' => '7', 'starts_at' => '2026-06-01 16:30:00.000000', 'cinema_name' => 'Rạp', 'room_code' => 'R1',
                'format' => '2D', 'language' => 'vi'],
            ['id' => 8, 'starts_at' => '2026-06-01 17:00:00.000000'],
            ['id' => 9, 'starts_at' => '2026-06-01 18:30:00.000000'],
            ['id' => 10, 'starts_at' => 'không phải giờ'],
        ]);

        $this->assertSame(['01/06/2026', '02/06/2026'], array_column($days, 'date'));
        $this->assertSame(['2026-06-01', '2026-06-02'], array_column($days, 'key'));
        $this->assertSame(['Thứ Hai', 'Thứ Ba'], array_column($days, 'weekday'));
        $this->assertSame([
            'id' => 7, 'time' => '23:30', 'cinema_name' => 'Rạp', 'room_code' => 'R1', 'format' => '2D', 'language' => 'vi',
        ], $days[0]['showtimes'][0]);
        $this->assertSame(['00:00', '01:30'], array_column($days[1]['showtimes'], 'time'));
        $this->assertSame([], $this->presenter->showtimeDays([]));
    }

    public function testDetailTitleAndDescription(): void
    {
        $this->assertSame('Phim A — CINEVERSE', $this->presenter->detailTitle(['title' => ' Phim A ']));
        $this->assertSame('Chi tiết phim — CINEVERSE', $this->presenter->detailTitle(['title' => ' ']));
        $this->assertSame(
            'Thông tin phim và lịch chiếu tại CINEVERSE.',
            $this->presenter->detailDescription(['overview' => null])
        );
        $this->assertSame('Ngắn', $this->presenter->detailDescription(['overview' => ' Ngắn ']));

        $long = $this->presenter->detailDescription(['overview' => str_repeat('ạ', 200)]);
        $this->assertSame(str_repeat('ạ', 159) . '…', $long);
    }
}
