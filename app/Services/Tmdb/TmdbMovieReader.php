<?php

declare(strict_types=1);

namespace App\Services\Tmdb;

use Illuminate\Contracts\Cache\Repository;

/**
 * Đọc phim TMDB và chuẩn hóa về đúng giới hạn cột của `movies`, `genres` (M6 D9). Dữ liệu TMDB là dữ liệu ngoài:
 * mọi trường được kiểm kiểu; giá trị không dùng được thành null.
 */
final class TmdbMovieReader
{
    public const MAX_TMDB_ID = 2147483647;
    public const MAX_DURATION_MINUTES = 65535;

    /** Bản xem trước được giữ để bước xác nhận ghi đúng dữ liệu đã xem. */
    private const CACHE_SECONDS = 600;
    /** Tăng khi đổi các khóa `read()` trả về. v3: thêm bản tiếng Anh (`_en`) và `fallback_fields`. */
    private const CACHE_VERSION = 'v3';
    private const MAX_SEARCH_PAGES = 500;
    private const MAX_SEARCH_OVERVIEW = 300;
    private const MAX_TITLE_LENGTH = 200;
    private const MAX_ORIGINAL_TITLE_LENGTH = 255;
    private const MAX_OVERVIEW_BYTES = 65535;
    private const MAX_AGE_RATING_LENGTH = 16;
    private const MAX_GENRE_NAME_LENGTH = 80;
    private const AGE_RATING_COUNTRY = 'VN';
    /** Loại phát hành của TMDB, ưu tiên bản chiếu rạp: 3, 2, 1, rồi 4, 5, 6. */
    private const RELEASE_TYPE_ORDER = [3, 2, 1, 4, 5, 6];
    private const TRAILER_KEY_PATTERN = '/\A[A-Za-z0-9_-]{1,100}\z/D';

    public function __construct(
        private readonly TmdbClient $client,
        private readonly TmdbImageConfig $images,
        private readonly Repository $cache,
        private readonly string $language,
        private readonly string $fallbackLanguage
    ) {
    }

    /**
     * Khóa `_en` là bản `fallbackLanguage` (tiếng Anh) để trang chọn `en` hiển thị; khóa còn lại là bản `language`.
     * `fingerprint` đại diện cho toàn bộ dữ liệu còn lại, để bước xác nhận biết dữ liệu có đổi so với bản đã xem.
     *
     * @return array{tmdb_id:int,title:string,title_en:?string,original_title:?string,overview:?string,
     *               overview_en:?string,duration_minutes:?int,release_date:?string,age_rating:?string,
     *               poster_path:?string,poster_path_en:?string,backdrop_path:?string,trailer_key:?string,
     *               metadata_locale:string,genres:list<array{tmdb_id:int,name:string,name_en:?string}>,
     *               adult:bool,fallback_fields:list<'title'|'overview'|'poster_path'>,fingerprint:string}
     *         `fallback_fields`: trường bản `language` trống nên đã bù bằng bản `fallbackLanguage` (hoặc tên gốc).
     * @throws TmdbException
     */
    public function read(int $tmdbId): array
    {
        // Khóa gồm phiên bản cấu trúc và cặp ngôn ngữ: đổi một trong hai thì bản cache cũ không được dùng lại.
        $key = 'tmdb.movie.' . self::CACHE_VERSION . '.' . $this->language . '.' . $this->fallbackLanguage . '.' . $tmdbId;

        return $this->cache->remember($key, self::CACHE_SECONDS, fn (): array => $this->fetch($tmdbId));
    }

    /**
     * @return array{items:list<array<string,mixed>>,total_pages:int} bỏ phim người lớn
     * @throws TmdbException
     */
    public function search(string $text, int $page): array
    {
        $response = $this->client->search($text, $page, $this->language);
        $items = [];
        foreach ($this->rows($response['results'] ?? null) as $row) {
            $id = $row['id'] ?? null;
            $original = $this->line($row['original_title'] ?? null, self::MAX_ORIGINAL_TITLE_LENGTH);
            $title = $this->line($row['title'] ?? null, self::MAX_TITLE_LENGTH) ?? $original;
            if (!$this->isId($id) || $title === null || ($row['adult'] ?? null) !== false) {
                continue;
            }
            $overview = $this->overview($row['overview'] ?? null);
            $items[] = [
                'tmdb_id' => $id,
                'title' => $title,
                'original_title' => $original,
                'release_date' => $this->date($row['release_date'] ?? null),
                'overview' => $overview === null ? null : mb_substr($overview, 0, self::MAX_SEARCH_OVERVIEW),
                'poster_url' => $this->images->posterUrl($row['poster_path'] ?? null),
            ];
        }
        $pages = $response['total_pages'] ?? 0;

        return ['items' => $items, 'total_pages' => is_int($pages) ? max(0, min($pages, self::MAX_SEARCH_PAGES)) : 0];
    }

    /** @return array<string,mixed> */
    private function fetch(int $tmdbId): array
    {
        $document = $this->document($tmdbId, $this->language, ['release_dates', 'videos']);
        // Cờ thiếu hay sai kiểu thì không biết có phải phim người lớn: coi là dữ liệu hỏng.
        $adult = $document['adult'] ?? null;
        if (!is_bool($adult)) {
            throw TmdbException::of(TmdbException::UNAVAILABLE);
        }
        $title = $this->line($document['title'] ?? null, self::MAX_TITLE_LENGTH);
        $original = $this->line($document['original_title'] ?? null, self::MAX_ORIGINAL_TITLE_LENGTH);
        $overview = $this->overview($document['overview'] ?? null);
        $poster = $this->images->posterUrl($document['poster_path'] ?? null);
        // Bản ngôn ngữ dự phòng (en-US) luôn được đọc: vừa lưu làm bản tiếng Anh, vừa bù trường bản chính còn trống.
        $fallback = $this->fallbackLanguage === $this->language
            ? $document
            : $this->document($tmdbId, $this->fallbackLanguage, ['videos']);
        $trailer = $this->trailerKey($document['videos'] ?? null);
        $duration = $this->duration($document['runtime'] ?? null);
        $backdrop = $this->images->backdropUrl($document['backdrop_path'] ?? null);
        $locale = $this->language;

        // Tài liệu TMDB không nói thiếu bản dịch thì trả gì, nên bù từng trường còn trống. Ghi lại trường chữ/poster
        // bản chính phải bù để đồng bộ lại không lấy giá trị bù (không phải bản `language`) đè lên giá trị đang có.
        $fallbackFields = array_keys(array_filter(
            ['title' => $title === null, 'overview' => $overview === null, 'poster_path' => $poster === null]
        ));
        $title ??= $this->line($fallback['title'] ?? null, self::MAX_TITLE_LENGTH);
        if ($overview === null) {
            $overview = $this->overview($fallback['overview'] ?? null);
            $locale = $overview === null ? $locale : $this->fallbackLanguage;
        }
        $poster ??= $this->images->posterUrl($fallback['poster_path'] ?? null);
        $trailer ??= $this->trailerKey($fallback['videos'] ?? null);
        $duration ??= $this->duration($fallback['runtime'] ?? null);
        $backdrop ??= $this->images->backdropUrl($fallback['backdrop_path'] ?? null);
        $title ??= $original === null ? null : mb_substr($original, 0, self::MAX_TITLE_LENGTH);
        if ($title === null) {
            throw TmdbException::of(TmdbException::UNAVAILABLE);
        }
        $movie = [
            'tmdb_id' => $tmdbId,
            'title' => $title,
            'title_en' => $this->line($fallback['title'] ?? null, self::MAX_TITLE_LENGTH),
            'original_title' => $original,
            'overview' => $overview,
            'overview_en' => $this->overview($fallback['overview'] ?? null),
            'duration_minutes' => $duration,
            'release_date' => $this->date($document['release_date'] ?? null),
            'age_rating' => $this->ageRating($document['release_dates'] ?? null),
            'poster_path' => $poster,
            'poster_path_en' => $this->images->posterUrl($fallback['poster_path'] ?? null),
            'backdrop_path' => $backdrop,
            'trailer_key' => $trailer,
            'metadata_locale' => $locale,
            'genres' => $this->genres($document['genres'] ?? null, $fallback['genres'] ?? null),
            'adult' => $adult,
            'fallback_fields' => $fallbackFields,
        ];

        return $movie + ['fingerprint' => hash('sha256', json_encode($movie, JSON_THROW_ON_ERROR))];
    }

    /**
     * @param list<string> $append
     * @return array<array-key,mixed>
     */
    private function document(int $tmdbId, string $language, array $append): array
    {
        $document = $this->client->movie($tmdbId, $language, $append);
        if (($document['id'] ?? null) !== $tmdbId) {
            throw TmdbException::of(TmdbException::UNAVAILABLE);
        }

        return $document;
    }

    /** @return list<array<array-key,mixed>> chỉ phần tử là mảng */
    private function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private function isId(mixed $value): bool
    {
        return is_int($value) && $value >= 1 && $value <= self::MAX_TMDB_ID;
    }

    /** Chuỗi một dòng: ký tự điều khiển thành khoảng trắng, cắt theo ký tự; rỗng ⇒ null. */
    private function line(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $value));
        $clean = trim(mb_substr($clean, 0, $maxLength));

        return $clean === '' ? null : $clean;
    }

    /** Như `line()` nhưng giữ xuống dòng và tab; giới hạn theo byte của cột TEXT. */
    private function overview(mixed $value): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $clean = str_replace("\r\n", "\n", $value);
        $clean = trim((string) preg_replace('/(?![\n\t])\p{Cc}/u', '', $clean));
        $clean = trim(mb_strcut($clean, 0, self::MAX_OVERVIEW_BYTES, 'UTF-8'));

        return $clean === '' ? null : $clean;
    }

    private function duration(mixed $runtime): ?int
    {
        return is_int($runtime) && $runtime >= 1 && $runtime <= self::MAX_DURATION_MINUTES ? $runtime : null;
    }

    private function date(mixed $value): ?string
    {
        $parts = [];

        return is_string($value) && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $value, $parts) === 1
            && (int) $parts[1] >= 1000 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
    }

    private function ageRating(mixed $releaseDates): ?string
    {
        $found = [];
        foreach ($this->rows(is_array($releaseDates) ? ($releaseDates['results'] ?? null) : null) as $country) {
            if (($country['iso_3166_1'] ?? null) !== self::AGE_RATING_COUNTRY) {
                continue;
            }
            foreach ($this->rows($country['release_dates'] ?? null) as $release) {
                $rating = $this->line($release['certification'] ?? null, self::MAX_AGE_RATING_LENGTH + 1);
                if ($rating === null || mb_strlen($rating) > self::MAX_AGE_RATING_LENGTH) {
                    continue;
                }
                $rank = array_search($release['type'] ?? null, self::RELEASE_TYPE_ORDER, true);
                $found[$rank === false ? count(self::RELEASE_TYPE_ORDER) : $rank] ??= $rating;
            }
        }
        ksort($found);

        return $found === [] ? null : reset($found);
    }

    /** Trailer YouTube, bản chính thức trước. */
    private function trailerKey(mixed $videos): ?string
    {
        $unofficial = null;
        foreach ($this->rows(is_array($videos) ? ($videos['results'] ?? null) : null) as $video) {
            $key = $video['key'] ?? null;
            if (($video['site'] ?? null) !== 'YouTube' || ($video['type'] ?? null) !== 'Trailer'
                || !is_string($key) || preg_match(self::TRAILER_KEY_PATTERN, $key) !== 1) {
                continue;
            }
            if (($video['official'] ?? false) === true) {
                return $key;
            }
            $unofficial ??= $key;
        }

        return $unofficial;
    }

    /**
     * `name_en` lấy từ thể loại cùng `tmdb_id` trong bản tiếng Anh; thể loại chỉ có ở bản tiếng Anh thì bỏ.
     *
     * @return list<array{tmdb_id:int,name:string,name_en:?string}> theo `tmdb_id` tăng dần
     */
    private function genres(mixed $value, mixed $englishValue): array
    {
        $english = $this->genreNames($englishValue);
        $genres = [];
        foreach ($this->genreNames($value) as $id => $name) {
            $genres[] = ['tmdb_id' => $id, 'name' => $name, 'name_en' => $english[$id] ?? null];
        }

        return $genres;
    }

    /** @return array<int,string> tên hợp lệ theo `tmdb_id` tăng dần; trùng id thì giữ tên đầu */
    private function genreNames(mixed $value): array
    {
        $names = [];
        foreach ($this->rows($value) as $row) {
            $id = $row['id'] ?? null;
            $name = $this->line($row['name'] ?? null, self::MAX_GENRE_NAME_LENGTH + 1);
            if (!$this->isId($id) || $name === null || mb_strlen($name) > self::MAX_GENRE_NAME_LENGTH) {
                continue;
            }
            $names[$id] ??= $name;
        }
        ksort($names);

        return $names;
    }
}
