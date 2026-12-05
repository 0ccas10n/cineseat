<?php

declare(strict_types=1);

namespace App\Tests\Unit\Tmdb;

use App\Services\Tmdb\TmdbClient;
use App\Services\Tmdb\TmdbException;
use App\Services\Tmdb\TmdbImageConfig;
use App\Services\Tmdb\TmdbMovieReader;
use App\Tests\Support\TmdbFake;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Chuẩn hóa dữ liệu phim TMDB (M6 D9). */
final class TmdbMovieReaderTest extends TestCase
{
    private Factory $http;
    private TmdbFake $tmdb;
    private Repository $cache;

    protected function setUp(): void
    {
        $this->http = new Factory();
        $this->tmdb = TmdbFake::attach($this->http);
        $this->cache = new Repository(new ArrayStore());
    }

    public function test_maps_full_vietnamese_movie(): void
    {
        $this->tmdb->movie(603, TmdbFake::fullMovie(603));
        $this->tmdb->movie(603, ['title' => 'The Matrix', 'overview' => 'English overview',
            'genres' => [['id' => 878, 'name' => 'Science Fiction'], ['id' => 28, 'name' => 'Action']]]
            + TmdbFake::fullMovie(603), 'en-US');

        $movie = $this->reader()->read(603);

        $fingerprint = array_pop($movie);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/D', $fingerprint);
        $this->assertSame([
            'tmdb_id' => 603,
            'title' => 'Ma Trận',
            'title_en' => 'The Matrix',
            'original_title' => 'The Matrix',
            'overview' => "Dòng một.\nDòng hai.",
            'overview_en' => 'English overview',
            'duration_minutes' => 136,
            'release_date' => '1999-03-31',
            'age_rating' => 'T16',
            'poster_path' => TmdbFake::IMAGE_BASE . 'w500/poster603.jpg',
            'poster_path_en' => TmdbFake::IMAGE_BASE . 'w500/poster603.jpg',
            'backdrop_path' => TmdbFake::IMAGE_BASE . 'w1280/backdrop603.jpg',
            'trailer_key' => 'official_key-1',
            'metadata_locale' => 'vi-VN',
            'genres' => [
                ['tmdb_id' => 28, 'name' => 'Phim Hành Động', 'name_en' => 'Action'],
                ['tmdb_id' => 878, 'name' => 'Phim Giả Tượng', 'name_en' => 'Science Fiction'],
            ],
            'adult' => false,
            'fallback_fields' => [],
        ], $movie);
        $this->assertSame(['vi-VN', 'en-US'], $this->movieLanguages());
    }

    public function test_fills_blank_fields_from_fallback_language(): void
    {
        $this->tmdb->movie(7, ['title' => ' ', 'overview' => '', 'poster_path' => null, 'videos' => ['results' => []]]
            + TmdbFake::fullMovie(7));
        $this->tmdb->movie(7, ['title' => 'English title', 'overview' => 'English overview'] + TmdbFake::fullMovie(7),
            'en-US');

        $movie = $this->reader()->read(7);

        $this->assertSame(
            ['English title', 'English overview', 'en-US', TmdbFake::IMAGE_BASE . 'w500/poster7.jpg', 'official_key-1'],
            [$movie['title'], $movie['overview'], $movie['metadata_locale'], $movie['poster_path'], $movie['trailer_key']]
        );
        // Đồng bộ lại dựa vào danh sách này để không ghi bản tiếng Anh đè lên bản tiếng Việt đang có.
        $this->assertSame(['title', 'overview', 'poster_path'], $movie['fallback_fields']);
        $this->assertSame(['vi-VN', 'en-US'], $this->movieLanguages());
    }

    public function test_missing_runtime_poster_and_video_are_null(): void
    {
        $bare = ['runtime' => 0, 'poster_path' => null, 'backdrop_path' => null, 'overview' => '',
            'release_date' => '', 'videos' => ['results' => []], 'release_dates' => ['results' => []], 'genres' => []]
            + TmdbFake::fullMovie(8);
        $this->tmdb->movie(8, $bare);
        $this->tmdb->movie(8, $bare, 'en-US');

        $movie = $this->reader()->read(8);

        foreach (['duration_minutes', 'poster_path', 'backdrop_path', 'overview', 'release_date', 'trailer_key',
            'age_rating'] as $field) {
            $this->assertNull($movie[$field], $field);
        }
        $this->assertSame(['vi-VN', []], [$movie['metadata_locale'], $movie['genres']]);
    }

    public function test_fills_runtime_and_backdrop_from_fallback_language(): void
    {
        $this->tmdb->movie(14, ['runtime' => 0, 'backdrop_path' => null] + TmdbFake::fullMovie(14));
        $this->tmdb->movie(14, ['runtime' => 101, 'title' => 'English'] + TmdbFake::fullMovie(14), 'en-US');

        $movie = $this->reader()->read(14);

        $this->assertSame(
            [101, TmdbFake::IMAGE_BASE . 'w1280/backdrop14.jpg', 'Ma Trận', 'vi-VN'],
            [$movie['duration_minutes'], $movie['backdrop_path'], $movie['title'], $movie['metadata_locale']]
        );
    }

    public function test_reads_vietnamese_and_english_posters_separately(): void
    {
        $this->tmdb->movie(21, TmdbFake::fullMovie(21));
        $this->tmdb->movie(21, ['poster_path' => '/poster-en21.jpg'] + TmdbFake::fullMovie(21), 'en-US');

        $movie = $this->reader()->read(21);

        $this->assertSame(
            [TmdbFake::IMAGE_BASE . 'w500/poster21.jpg', TmdbFake::IMAGE_BASE . 'w500/poster-en21.jpg'],
            [$movie['poster_path'], $movie['poster_path_en']]
        );
        $this->assertSame(['vi-VN', 'en-US'], $this->movieLanguages());
    }

    public function test_reads_english_title_overview_and_genre_names(): void
    {
        $this->tmdb->movie(23, TmdbFake::fullMovie(23));
        $this->tmdb->movie(23, ['title' => 'The Matrix', 'overview' => "English\r\noverview",
            'genres' => [['id' => 28, 'name' => 'Action'], ['id' => 99, 'name' => 'Lạc loài']]]
            + TmdbFake::fullMovie(23), 'en-US');

        $movie = $this->reader()->read(23);

        $this->assertSame(['The Matrix', "English\noverview"], [$movie['title_en'], $movie['overview_en']]);
        $this->assertSame([
            ['tmdb_id' => 28, 'name' => 'Phim Hành Động', 'name_en' => 'Action'],
            ['tmdb_id' => 878, 'name' => 'Phim Giả Tượng', 'name_en' => null],
        ], $movie['genres']);
        $this->assertSame(['vi-VN', 'en-US'], $this->movieLanguages());
    }

    public function test_english_fields_are_stored_even_when_same_as_vietnamese(): void
    {
        $this->tmdb->movie(24, ['title' => 'The Matrix'] + TmdbFake::fullMovie(24));
        $this->tmdb->movie(24, ['title' => 'The Matrix'] + TmdbFake::fullMovie(24), 'en-US');

        $movie = $this->reader()->read(24);

        $this->assertSame(['The Matrix', 'The Matrix'], [$movie['title'], $movie['title_en']]);
    }

    public function test_english_fields_null_when_english_document_blank(): void
    {
        $this->tmdb->movie(25, TmdbFake::fullMovie(25));
        $this->tmdb->movie(25, ['title' => ' ', 'overview' => '', 'genres' => []] + TmdbFake::fullMovie(25), 'en-US');

        $movie = $this->reader()->read(25);

        $this->assertSame([null, null], [$movie['title_en'], $movie['overview_en']]);
        $this->assertSame([null, null], array_column($movie['genres'], 'name_en'));
    }

    public function test_english_poster_null_when_english_document_has_none(): void
    {
        $this->tmdb->movie(22, TmdbFake::fullMovie(22));
        $this->tmdb->movie(22, ['poster_path' => null] + TmdbFake::fullMovie(22), 'en-US');

        $movie = $this->reader()->read(22);

        $this->assertSame([TmdbFake::IMAGE_BASE . 'w500/poster22.jpg', null],
            [$movie['poster_path'], $movie['poster_path_en']]);
    }

    public function test_missing_backdrop_in_both_languages_is_null(): void
    {
        $this->tmdb->movie(16, ['backdrop_path' => null] + TmdbFake::fullMovie(16));
        $this->tmdb->movie(16, ['backdrop_path' => null] + TmdbFake::fullMovie(16), 'en-US');

        $this->assertNull($this->reader()->read(16)['backdrop_path']);
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function unclearAdultFlags(): array
    {
        return ['null' => [['adult' => null]], 'số' => [['adult' => 0]], 'chuỗi' => [['adult' => 'false']],
            'thiếu' => [[]]];
    }

    /** @param array<string,mixed> $flag */
    #[DataProvider('unclearAdultFlags')]
    public function test_requires_a_boolean_adult_flag_and_does_not_cache_the_failure(array $flag): void
    {
        $document = TmdbFake::fullMovie(15);
        unset($document['adult']);
        $this->tmdb->movie(15, $flag + $document);
        $this->tmdb->movie(15, TmdbFake::fullMovie(15), 'en-US');
        try {
            $this->reader()->read(15);
            $this->fail('Phải ném TmdbException.');
        } catch (TmdbException $e) {
            $this->assertSame('tmdb_unavailable', $e->reason());
        }

        $this->tmdb->movie(15, TmdbFake::fullMovie(15));
        $this->assertFalse($this->reader()->read(15)['adult']);
    }

    public function test_original_title_is_last_resort_and_empty_titles_fail(): void
    {
        $this->tmdb->movie(9, ['title' => '', 'original_title' => 'Gốc'] + TmdbFake::fullMovie(9));
        $this->tmdb->movie(9, ['title' => ''] + TmdbFake::fullMovie(9), 'en-US');
        $this->assertSame('Gốc', $this->reader()->read(9)['title']);

        $this->tmdb->movie(10, ['title' => '', 'original_title' => ''] + TmdbFake::fullMovie(10));
        $this->tmdb->movie(10, ['title' => ''] + TmdbFake::fullMovie(10), 'en-US');
        $this->expectException(TmdbException::class);
        $this->reader()->read(10);
    }

    public function test_age_rating_only_from_vietnam_preferring_theatrical(): void
    {
        $this->tmdb->movie(11, ['release_dates' => ['results' => [
            ['iso_3166_1' => 'US', 'release_dates' => [['certification' => 'R', 'type' => 3]]],
            ['iso_3166_1' => 'VN', 'release_dates' => [
                ['certification' => 'C13', 'type' => 4], ['certification' => '', 'type' => 3],
                ['certification' => str_repeat('x', 17), 'type' => 3], ['certification' => 'T13', 'type' => 2],
            ]],
        ]]] + TmdbFake::fullMovie(11));
        $this->tmdb->movie(11, TmdbFake::fullMovie(11), 'en-US');

        $this->assertSame('T13', $this->reader()->read(11)['age_rating']);
    }

    public function test_normalizes_hostile_text(): void
    {
        $this->tmdb->movie(12, [
            'title' => "  <script>x</script>\x07\n" . str_repeat('ă', 300),
            'overview' => "A\r\n<b>B</b>\x00\x1b" . str_repeat('đ', 40000),
            'runtime' => '90',
            'release_date' => '2026-02-30',
            'poster_path' => '//evil.example/x.jpg',
            'genres' => [['id' => 0, 'name' => 'x'], ['id' => 5, 'name' => ''], ['id' => 6, 'name' => str_repeat('n', 81)],
                ['id' => 4, 'name' => 'Kịch'], ['id' => 4, 'name' => 'Trùng'], 'rác'],
            'videos' => ['results' => [['site' => 'Vimeo', 'type' => 'Trailer', 'key' => 'a'],
                ['site' => 'YouTube', 'type' => 'Teaser', 'key' => 'b'],
                ['site' => 'YouTube', 'type' => 'Trailer', 'key' => '"><x'],
                ['site' => 'YouTube', 'type' => 'Trailer', 'official' => false, 'key' => 'fan'], 'rác']],
        ] + TmdbFake::fullMovie(12));
        // Poster và thời lượng bị loại nên đọc thêm bản dự phòng.
        $this->tmdb->movie(12, ['poster_path' => null, 'runtime' => '90'] + TmdbFake::fullMovie(12), 'en-US');

        $movie = $this->reader()->read(12);

        $this->assertStringStartsWith('<script>x</script> ăăă', $movie['title']);
        $this->assertSame(200, mb_strlen($movie['title']));
        $this->assertStringStartsWith("A\n<b>B</b>đ", $movie['overview']);
        $this->assertLessThanOrEqual(65535, strlen($movie['overview']));
        $this->assertTrue(mb_check_encoding($movie['overview'], 'UTF-8'));
        $this->assertSame([null, null, null, 'fan'],
            [$movie['duration_minutes'], $movie['release_date'], $movie['poster_path'], $movie['trailer_key']]);
        $this->assertSame([['tmdb_id' => 4, 'name' => 'Kịch', 'name_en' => null]], $movie['genres']);
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function wrongDocuments(): array
    {
        return ['id khác' => [['id' => 999]], 'thiếu id' => [['id' => null]]];
    }

    /** @param array<string,mixed> $override */
    #[DataProvider('wrongDocuments')]
    public function test_rejects_document_for_another_movie(array $override): void
    {
        $this->tmdb->movie(13, $override + TmdbFake::fullMovie(13));

        $this->expectException(TmdbException::class);
        $this->reader()->read(13);
    }

    public function test_second_read_uses_cache_and_same_fingerprint(): void
    {
        $this->tmdb->movie(603, TmdbFake::fullMovie(603));
        $this->tmdb->movie(603, TmdbFake::fullMovie(603), 'en-US');
        $first = $this->reader()->read(603);
        $this->tmdb->movie(603, ['title' => 'Đổi'] + TmdbFake::fullMovie(603));

        $this->assertSame($first, $this->reader()->read(603));
        $this->assertSame(['vi-VN', 'en-US'], $this->movieLanguages());

        $this->cache->clear();
        $this->assertNotSame($first['fingerprint'], $this->reader()->read(603)['fingerprint']);
    }

    /** Bản xem trước cache trước khi đổi cấu trúc dữ liệu (chưa có khóa `_en`) không được dùng lại. */
    public function test_original_title_used_as_title_is_marked_as_fallback(): void
    {
        $this->tmdb->movie(9, ['title' => '', 'original_title' => 'Gốc'] + TmdbFake::fullMovie(9));
        $this->tmdb->movie(9, ['title' => ''] + TmdbFake::fullMovie(9), 'en-US');

        $this->assertSame(['title'], $this->reader()->read(9)['fallback_fields']);
    }

    public function test_fingerprint_changes_when_a_field_switches_to_the_fallback(): void
    {
        $this->tmdb->movie(26, TmdbFake::fullMovie(26));
        $this->tmdb->movie(26, ['title' => 'The Matrix'] + TmdbFake::fullMovie(26), 'en-US');
        $first = $this->reader()->read(26);

        $this->cache->clear();
        // Cùng tên cuối cùng nhưng nay lấy từ bản en-US vì bản vi-VN trống: fingerprint phải khác.
        $this->tmdb->movie(26, ['title' => 'The Matrix'] + TmdbFake::fullMovie(26));
        $this->tmdb->movie(26, ['title' => 'The Matrix'] + TmdbFake::fullMovie(26), 'en-US');
        $same = $this->reader()->read(26);
        $this->cache->clear();
        $this->tmdb->movie(26, ['title' => ' '] + TmdbFake::fullMovie(26));
        $fallback = $this->reader()->read(26);

        $this->assertSame([], $same['fallback_fields']);
        $this->assertSame(['title'], $fallback['fallback_fields']);
        $this->assertNotSame($same['fingerprint'], $fallback['fingerprint']);
        $this->assertNotSame($first['fingerprint'], $same['fingerprint']);
    }

    public function test_ignores_preview_cached_under_the_old_key(): void
    {
        $this->cache->put('tmdb.movie.603', ['tmdb_id' => 603, 'title' => 'Bản cache cũ'], 600);
        $this->tmdb->movie(603, TmdbFake::fullMovie(603));
        $this->tmdb->movie(603, ['title' => 'The Matrix'] + TmdbFake::fullMovie(603), 'en-US');

        $movie = $this->reader()->read(603);

        $this->assertSame(['Ma Trận', 'The Matrix'], [$movie['title'], $movie['title_en']]);
    }

    public function test_search_drops_adult_results_and_maps_items(): void
    {
        $this->tmdb->search(['total_pages' => 900, 'results' => [
            ['id' => 1, 'title' => 'Một', 'original_title' => 'One', 'release_date' => '2020-01-02',
                'overview' => str_repeat('m', 400), 'poster_path' => '/one.jpg', 'adult' => false],
            ['id' => 4, 'title' => 'Thiếu cờ'],
            ['id' => 2, 'title' => 'Hai', 'adult' => true],
            ['id' => 3, 'title' => '', 'original_title' => 'Three', 'release_date' => '', 'poster_path' => null,
                'adult' => false],
            ['id' => 'x', 'title' => 'rác'],
            'rác',
        ]]);

        $result = $this->reader()->search('một', 1);

        $this->assertSame(500, $result['total_pages']);
        $this->assertSame([1, 3], array_column($result['items'], 'tmdb_id'));
        $this->assertSame([
            'tmdb_id' => 1, 'title' => 'Một', 'original_title' => 'One', 'release_date' => '2020-01-02',
            'overview' => str_repeat('m', 300), 'poster_url' => TmdbFake::IMAGE_BASE . 'w500/one.jpg',
        ], $result['items'][0]);
        $this->assertSame(['Three', null, null, null], [
            $result['items'][1]['title'], $result['items'][1]['release_date'], $result['items'][1]['overview'],
            $result['items'][1]['poster_url'],
        ]);
    }

    /** @return list<string> ngôn ngữ của từng lần đọc chi tiết phim */
    private function movieLanguages(): array
    {
        $languages = [];
        foreach ($this->http->recorded() as [$request]) {
            /** @var Request $request */
            if (str_contains($request->url(), '/movie/')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $languages[] = $query['language'];
            }
        }

        return $languages;
    }

    private function reader(): TmdbMovieReader
    {
        $client = new TmdbClient('fixture-token', $this->http);

        return new TmdbMovieReader($client, new TmdbImageConfig($client, $this->cache, 500, 1280), $this->cache,
            'vi-VN', 'en-US');
    }
}
