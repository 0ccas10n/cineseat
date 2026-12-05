<?php

// Chuẩn hoá dữ liệu phim và suất chiếu cho view công khai.

declare(strict_types=1);

namespace App\Services\Catalog;

use DateTimeImmutable;
use DateTimeZone;

/** Logic thuần, không chạm DB: dòng thô từ `PublicCatalogService` thành dữ liệu cho view. */
final class MoviePresenter
{
    /**
     * Slug hợp lệ: ký tự đầu là chữ thường hoặc số, phần còn lại là chữ/số/gạch
     * nối, tối đa 200 ký tự (khớp `movies.slug` VARCHAR(200) + `uq_movies_slug`).
     * Chặn `..`, `/`, ký tự điều khiển và mọi thứ có thể đóng vai URL khác.
     */
    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,199}$/';

    /** Theo thứ tự `DateTimeImmutable::format('w')`: 0 là Chủ nhật. */
    private const WEEKDAYS = ['Chủ nhật', 'Thứ Hai', 'Thứ Ba', 'Thứ Tư', 'Thứ Năm', 'Thứ Sáu', 'Thứ Bảy'];

    /** Khớp `TmdbMovieReader::TRAILER_KEY_PATTERN`: chỉ khóa video YouTube, không phải URL. */
    private const TRAILER_KEY_PATTERN = '/\A[A-Za-z0-9_-]{1,100}\z/D';

    /** Thẻ poster chỉ đủ chỗ cho vài thể loại đầu. */
    private const CARD_GENRE_LIMIT = 3;

    /**
     * Chuẩn hoá 1 dòng phim thành dữ liệu để view hiển thị.
     *
     * Chỉ giữ những gì card hiển thị: tên phim, thời lượng, phân loại tuổi
     * (khi có) và poster đã kiểm tra an toàn. KHÔNG hiển thị giá / còn ghế —
     * query hiện tại không kiểm chứng hai thứ đó.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function card(array $row): array
    {
        $ageRating = $row['age_rating'] ?? null;
        $ageRating = ($ageRating === null) ? null : trim((string) $ageRating);

        return [
            'title' => (string) ($row['title'] ?? ''),
            'duration_minutes' => (int) ($row['duration_minutes'] ?? 0),
            'age_rating' => ($ageRating === '') ? null : $ageRating,
            'poster_url' => $this->safePosterUrl($row['poster_path'] ?? null),
            'slug' => $this->safeSlug($row['slug'] ?? null),
            'genres' => array_slice($this->genres($row['genres'] ?? null), 0, self::CARD_GENRE_LIMIT),
        ];
    }

    /**
     * Đổi `title`, `overview`, `poster_path` sang bản tiếng Anh khi người xem chọn `en` và bản đó có nội dung; trống
     * thì giữ bản tiếng Việt. Gọi trước `card()`, `heroes()`, `detail()` (poster vẫn qua `safePosterUrl()` ở đó).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function localize(array $row, string $locale): array
    {
        if ($locale !== 'en') {
            return $row;
        }
        foreach (['title' => 'title_en', 'overview' => 'overview_en', 'poster_path' => 'poster_path_en'] as $field => $english) {
            $value = $row[$english] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $row[$field] = $value;
            }
        }

        return $row;
    }

    /**
     * Suất chiếu từ `PublicCatalogService::bookableShowtime()`: khi người xem chọn `en` và phim có `movie_title_en`,
     * thay tên hiển thị (`movie_title_snapshot`) bằng bản tiếng Anh. Chỉ đổi bản sao để hiển thị, không ghi DB.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function localizeShowtime(array $row, string $locale): array
    {
        $english = $row['movie_title_en'] ?? null;
        if ($locale === 'en' && is_string($english) && trim($english) !== '') {
            $row['movie_title_snapshot'] = $english;
        }

        return $row;
    }

    /**
     * Thẻ phim sắp chiếu: như `card()` kèm ngày khởi chiếu `d/m/Y` (null khi DB không có hoặc sai định dạng).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function upcomingCard(array $row): array
    {
        $release = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($row['release_date'] ?? ''));

        return $this->card($row) + ['release_date' => ($release === false) ? null : $release->format('d/m/Y')];
    }

    /**
     * Phim lên banner trượt trang chủ: tối đa `$limit` dòng đầu có cả backdrop an toàn và slug hợp lệ.
     * Thiếu một trong hai thì slide không có ảnh hoặc không có nút đặt vé, nên bỏ qua dòng đó.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public function heroes(array $rows, int $limit = 5): array
    {
        $heroes = [];
        foreach ($rows as $row) {
            if (count($heroes) >= $limit) {
                break;
            }

            $slug = $this->safeSlug($row['slug'] ?? null);
            $backdropUrl = $this->safePosterUrl($row['backdrop_path'] ?? null);
            if ($slug === null || $backdropUrl === null) {
                continue;
            }

            $overview = trim((string) ($row['overview'] ?? ''));
            $card = $this->card($row);

            $heroes[] = [
                'title' => $card['title'],
                'slug' => $slug,
                'overview' => ($overview === '') ? null : mb_strimwidth($overview, 0, 220, '…'),
                'duration_minutes' => $card['duration_minutes'],
                'age_rating' => $card['age_rating'],
                'backdrop_url' => $backdropUrl,
                'poster_url' => $card['poster_url'],
                'genres' => $card['genres'],
                'trailer_url' => $this->trailerUrl($row['trailer_key'] ?? null),
            ];
        }

        return $heroes;
    }

    /**
     * Chuẩn hoá dòng phim cho trang chi tiết.
     *
     * `release_date` đã là chuỗi ngày của DB nên hiển thị thẳng được; mọi
     * trường đều ép về kiểu đã biết trước khi vào view để view chỉ escape,
     * không phải xử lý kiểu. `slug` qua `safeSlug()`: slug rác trong DB thì
     * không dựng link (link đó chắc chắn 404).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function detail(array $row): array
    {
        $releaseDate = $row['release_date'] ?? null;
        $overview = $row['overview'] ?? null;
        $originalTitle = $row['original_title'] ?? null;
        $ageRating = $row['age_rating'] ?? null;

        return [
            'slug' => $this->safeSlug($row['slug'] ?? null),
            'title' => (string) ($row['title'] ?? ''),
            'original_title' => ($originalTitle === null || trim((string) $originalTitle) === '')
                ? null
                : (string) $originalTitle,
            'overview' => ($overview === null || trim((string) $overview) === '')
                ? null
                : (string) $overview,
            'duration_minutes' => (int) ($row['duration_minutes'] ?? 0),
            'release_date' => ($releaseDate === null) ? null : (string) $releaseDate,
            'age_rating' => ($ageRating === null || trim((string) $ageRating) === '')
                ? null
                : (string) $ageRating,
            'poster_url' => $this->safePosterUrl($row['poster_path'] ?? null),
            'genres' => $this->genres($row['genres'] ?? null),
            'trailer_url' => $this->trailerUrl($row['trailer_key'] ?? null),
        ];
    }

    /**
     * Gom suất theo ngày hiển thị, giữ nguyên thứ tự Model đã sắp (HH:mm tăng dần).
     *
     * Mốc thời gian trong DB là UTC. Parse TƯỜNG MINH dưới UTC rồi mới chuyển
     * sang timezone hiển thị — không để PHP tự đoán múi giờ của chuỗi. Cùng
     * một timezone đó dùng cho CẢ khoá ngày lẫn giờ `HH:mm`, nên suất lúc
     * 17:00 UTC không bị xếp vào ngày kế tiếp ở giờ Việt Nam (UTC+7) nhưng
     * vẫn bị nếu ta chỉ đổi khoá ngày mà quên giờ (và ngược lại).
     *
     * @param list<array<string,mixed>> $showtimes
     * @return list<array{key:string,date:string,weekday:string,showtimes:list<array<string,mixed>>}>
     */
    public function showtimeDays(array $showtimes): array
    {
        $displayZone = new DateTimeZone(date_default_timezone_get());
        $days = [];

        foreach ($showtimes as $showtime) {
            $startsAt = $this->parseDbUtc((string) ($showtime['starts_at'] ?? ''));
            if ($startsAt === null) {
                // DATETIME(6) NOT NULL của MySQL không thể ra giá trị này;
                // bỏ qua thay vì render giờ sai còn hơn crash trang.
                continue;
            }

            $local = $startsAt->setTimezone($displayZone);
            $key = $local->format('Y-m-d');

            $days[$key]['key'] = $key;
            $days[$key]['date'] = $local->format('d/m/Y');
            $days[$key]['weekday'] = self::WEEKDAYS[(int) $local->format('w')];
            $days[$key]['showtimes'][] = [
                'id' => (int) ($showtime['id'] ?? 0),
                'time' => $local->format('H:i'),
                'cinema_name' => (string) ($showtime['cinema_name'] ?? ''),
                'room_code' => (string) ($showtime['room_code'] ?? ''),
                'format' => (string) ($showtime['format'] ?? ''),
                'language' => (string) ($showtime['language'] ?? ''),
            ];
        }

        // Insert order = thứ tự Model trả về = starts_at tăng dần, giữ nguyên.
        return array_values($days);
    }

    /**
     * Parse chuỗi DATETIME(6) của DB theo UTC. Trả null nếu chuỗi không đúng
     * định dạng (để caller bỏ qua thay vì ném lỗi ra response công khai).
     */
    private function parseDbUtc(string $value): ?DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value, new DateTimeZone('UTC'));
        return ($parsed === false) ? null : $parsed;
    }

    /**
     * Chỉ nhận slug khớp `SLUG_PATTERN` — cùng bộ lọc mà route chi tiết phim áp cho
     * `?slug=`. Link tới slug không hợp lệ chắc chắn 404 nên không dựng.
     */
    public function safeSlug(mixed $slug): ?string
    {
        if (!is_string($slug)) {
            return null;
        }

        return preg_match(self::SLUG_PATTERN, $slug) === 1 ? $slug : null;
    }

    /** Link xem trailer trên YouTube (mở tab mới, không nhúng iframe nên CSP không đổi). */
    public function trailerUrl(mixed $key): ?string
    {
        if (!is_string($key) || preg_match(self::TRAILER_KEY_PATTERN, $key) !== 1) {
            return null;
        }

        return 'https://www.youtube.com/watch?v=' . $key;
    }

    /**
     * Tên thể loại hợp lệ (chuỗi không rỗng), bỏ trùng, giữ thứ tự.
     *
     * @return list<string>
     */
    private function genres(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $names = [];
        foreach ($value as $name) {
            $name = is_string($name) ? trim($name) : '';
            if ($name !== '' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** @param array<string,mixed> $movie */
    public function detailTitle(array $movie): string
    {
        $title = trim((string) ($movie['title'] ?? ''));

        return ($title === '') ? 'Chi tiết phim — CINEVERSE' : "{$title} — CINEVERSE";
    }

    /** @param array<string,mixed> $movie */
    public function detailDescription(array $movie): string
    {
        $overview = trim((string) ($movie['overview'] ?? ''));
        if ($overview === '') {
            return 'Thông tin phim và lịch chiếu tại CINEVERSE.';
        }

        // Cắt bớt: meta description quá dài bị Google bỏ qua.
        return mb_strimwidth($overview, 0, 160, '…');
    }

    /**
     * Chỉ nhận nguồn poster an toàn: đường dẫn nội bộ tuyệt đối (bắt đầu bằng
     * `/` nhưng KHÔNG phải `//`) hoặc URL `https`. Mọi scheme khác — kể cả
     * `javascript:` hay `data:` — bị loại. Trả null để view dùng phần thay thế.
     */
    public function safePosterUrl(mixed $posterPath): ?string
    {
        if (!is_string($posterPath)) {
            return null;
        }

        $value = trim($posterPath);
        if ($value === '') {
            return null;
        }

        // Ký tự điều khiển / backslash có thể phá vỡ thuộc tính HTML. Backslash
        // cũng bị loại vì trình duyệt quy về '/' → "/\evil.com" thành "//evil.com"
        // (protocol-relative) → gọi ra ngoài.
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $value) === 1) {
            return null;
        }

        if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
            return $value;
        }

        if (preg_match('#^https://[^\s"\'<>\\\\]+$#i', $value) === 1) {
            return $value;
        }

        return null;
    }
}
