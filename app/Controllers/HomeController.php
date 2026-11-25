<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\ExceptionSummary;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Legacy\Models\Movie;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use Throwable;

/**
 * HomeController — xử lý route trang chủ, trang chi tiết phim và trang lỗi.
 *
 * Task 4.1 — trang chủ hiển thị danh sách phim đang chiếu:
 * - Controller gọi `Movie::findNowShowing()`; SQL nằm trong Model, KHÔNG có
 *   query trong controller hay trong view.
 * - Mốc thời gian UTC được tạo MỘT LẦN cho request rồi truyền vào Model
 *   (Model không tự đọc đồng hồ).
 * - Lỗi DB đi theo đúng cơ chế xử lý lỗi hiện có (giống HealthController):
 *   log nội bộ + Response 503 với trang lỗi tối giểu; KHÔNG nuốt lỗi rồi
 *   hiển thị như danh sách rỗng.
 *
 * Task 4.2 — trang chi tiết phim + lịch chiếu (`GET /movies?slug=...`):
 * - Slug hợp lệ theo `SLUG_PATTERN`; thiếu/sai/không phải chuỗi → 404 TRƯỚC
 *   khi tra DB (đây cũng là chỗ chặn `?slug[]=abc`, tránh TypeError khi ép
 *   kiểu thẳng giá trị mảng sang `string`).
 * - Phim không tồn tại hoặc không `published` → 404 (tái dùng view lỗi 404).
 * - Phim `published` nhưng không có suất hợp lệ → vẫn 200 kèm thông báo
 *   "Hiện chưa có suất chiếu": thiếu lịch KHÔNG phải lý do để 404.
 * - `$asOf` tạo MỘT LẦN cho request, dùng cho cả phim lẫn suất ⇒ phim và
 *   lịch luôn nhìn cùng một thời điểm, không lệch nhau quanh giây chuyển.
 */
final class HomeController
{
    /**
     * Slug hợp lệ: ký tự đầu là chữ thường hoặc số, phần còn lại là chữ/số/gạch
     * nối, tối đa 200 ký tự (khớp `movies.slug` VARCHAR(200) + `uq_movies_slug`).
     * Chặn `..`, `/`, ký tự điều khiển và mọi thứ có thể đóng vai URL khác.
     */
    private const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,199}$/';
    public function __construct(
        private readonly View $view,
        private readonly Movie $movies
    ) {
    }

    public function index(Request $request): Response
    {
        // Một thời điểm UTC duy nhất cho request này.
        $asOf = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $rows = $this->movies->findNowShowing($asOf);
        } catch (PDOException $e) {
            error_log('[home] DB failure: ' . ExceptionSummary::of($e));
            return Response::serviceUnavailable($this->renderUnavailable());
        } catch (Throwable $e) {
            error_log('[home] unexpected failure: ' . ExceptionSummary::of($e));
            return Response::serviceUnavailable($this->renderUnavailable());
        }

        $html = $this->view->setLayout('main')->render('home/index', [
            'page_title' => 'Cinema Booking',
            'page_description' => 'Đặt vé xem phim online — nhanh chóng và dễ dàng.',
            'movies' => array_map([$this, 'prepareMovie'], $rows),
        ]);

        return Response::ok($html);
    }

    /**
     * Trang chi tiết phim + lịch chiếu — `GET /movies?slug=<slug>` (Task 4.2).
     *
     * Thứ tự kiểm tra cố ý: validate slug → tra phim → tra suất. Slug sai
     * bị loại bằng 404 mà KHÔNG chạm DB, nên request đoán slug không tạo tải
     * truy vấn nào; lỗi DB vẫn là 503 chứ không bị đổi thành 404 (tránh che
     * sự cố dưới dạng "không tìm thấy").
     */
    public function detail(Request $request): Response
    {
        $raw = $request->getQuery('slug');
        // `?slug[]=abc` đưa PHP vào mảng: is_string loại được trước khi ép kiểu.
        if (!is_string($raw) || preg_match(self::SLUG_PATTERN, $raw) !== 1) {
            return Response::notFound($this->renderNotFound());
        }

        // Một thời điểm UTC duy nhất cho cả phim lẫn lịch chiếu.
        $asOf = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $movie = $this->movies->findPublishedBySlug($raw);
        } catch (PDOException $e) {
            error_log('[movies.detail] DB failure: ' . ExceptionSummary::of($e));
            return Response::serviceUnavailable($this->renderUnavailable());
        } catch (Throwable $e) {
            error_log('[movies.detail] unexpected failure: ' . ExceptionSummary::of($e));
            return Response::serviceUnavailable($this->renderUnavailable());
        }

        if ($movie === null) {
            return Response::notFound($this->renderNotFound());
        }

        try {
            $showtimes = $this->movies->findBookableShowtimes((int) $movie['id'], $asOf);
        } catch (PDOException $e) {
            error_log('[movies.detail] DB failure: ' . ExceptionSummary::of($e));
            return Response::serviceUnavailable($this->renderUnavailable());
        } catch (Throwable $e) {
            error_log('[movies.detail] unexpected failure: ' . ExceptionSummary::of($e));
            return Response::serviceUnavailable($this->renderUnavailable());
        }

        $html = $this->view->setLayout('main')->render('movies/detail', [
            'page_title' => $this->detailTitle($movie),
            'page_description' => $this->detailDescription($movie),
            'movie' => $this->prepareMovieDetail($movie),
            'showtime_days' => $this->groupShowtimesByDay($showtimes),
        ]);

        return Response::ok($html);
    }

    public function notFound(Request $request): string
    {
        return $this->renderNotFound();
    }

    public function methodNotAllowed(Request $request, array $allowed): string
    {
        $this->view->setLayout('');
        return $this->view->render('errors/405', [
            'page_title' => '405 — Phương thức không được phép',
            'method' => $request->getMethod(),
            'path' => $request->getPath(),
            'allow' => $allowed,
        ]);
    }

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
    private function prepareMovie(array $row): array
    {
        $ageRating = $row['age_rating'] ?? null;
        $ageRating = ($ageRating === null) ? null : trim((string) $ageRating);

        return [
            'title' => (string) ($row['title'] ?? ''),
            'duration_minutes' => (int) ($row['duration_minutes'] ?? 0),
            'age_rating' => ($ageRating === '') ? null : $ageRating,
            'poster_url' => $this->safePosterUrl($row['poster_path'] ?? null),
            'slug' => $this->safeSlug($row['slug'] ?? null),
        ];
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
    private function prepareMovieDetail(array $row): array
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
     * @return list<array{date:string,showtimes:list<array<string,mixed>>}>
     */
    private function groupShowtimesByDay(array $showtimes): array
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

            $days[$key]['date'] = $local->format('d/m/Y');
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
     * Chỉ nhận slug khớp `SLUG_PATTERN` — cùng bộ lọc mà `detail()` áp cho
     * `?slug=`. Link tới slug không hợp lệ chắc chắn 404 nên không dựng.
     */
    private function safeSlug(mixed $slug): ?string
    {
        if (!is_string($slug)) {
            return null;
        }

        return preg_match(self::SLUG_PATTERN, $slug) === 1 ? $slug : null;
    }

    /** @param array<string,mixed> $movie */
    private function detailTitle(array $movie): string
    {
        $title = trim((string) ($movie['title'] ?? ''));

        return ($title === '') ? 'Chi tiết phim — Cinema Booking' : "{$title} — Cinema Booking";
    }

    /** @param array<string,mixed> $movie */
    private function detailDescription(array $movie): string
    {
        $overview = trim((string) ($movie['overview'] ?? ''));
        if ($overview === '') {
            return 'Thông tin phim và lịch chiếu tại Cinema Booking.';
        }

        // Cắt bớt: meta description quá dài bị Google bỏ qua.
        return mb_strimwidth($overview, 0, 160, '…');
    }

    /**
     * Trang 404 dùng chung — `notFound()` trả string (Router tự ghi status),
     * còn `detail()` cần Response nên dùng hàm này để HTML khớp nhau.
     */
    private function renderNotFound(): string
    {
        $this->view->setLayout('');
        return $this->view->render('errors/404', [
            'page_title' => '404 — Không tìm thấy trang',
        ]);
    }

    /**
     * Chỉ nhận nguồn poster an toàn: đường dẫn nội bộ tuyệt đối (bắt đầu bằng
     * `/` nhưng KHÔNG phải `//`) hoặc URL `https`. Mọi scheme khác — kể cả
     * `javascript:` hay `data:` — bị loại. Trả null để view dùng phần thay thế.
     */
    private function safePosterUrl(mixed $posterPath): ?string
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

    /**
     * Trang 503 dùng chung — tái dùng view lỗi sẵn có thay vì nhân bản.
     */
    private function renderUnavailable(): string
    {
        $this->view->setLayout('');
        return $this->view->render('health/unavailable', [
            'page_title' => '503 — Service Unavailable',
        ]);
    }
}
