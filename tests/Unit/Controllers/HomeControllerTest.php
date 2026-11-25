<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controllers;

use App\Controllers\HomeController;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Legacy\Models\Movie;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử seam App\Controllers\HomeController (Task 4.1 trang chủ + Task 4.2
 * trang chi tiết phim).
 *
 * Seam: HTTP-ish contract của controller — `index(Request): Response` và
 * `detail(Request): Response` trả HTML render. Quan sát qua HTML trả về,
 * KHÔNG assert vào SQL nội bộ.
 *
 * Dữ liệu: SQLite in-memory với schema tối thiểu đúng cột mà
 * `Movie::findNowShowing()` đọc — không đụng MySQL thật, không phụ thuộc seed.
 *
 * Hợp đồng thời gian: mốc đánh giá của controller là "bây giờ" (UTC). Fixture
 * suất chiếu dựng theo thời điểm đó (mở bán quá khứ, đóng bán tương lai,
 * bắt đầu tương lai) nên test ổn định, không phụ thuộc seed còn hạn.
 */
final class HomeControllerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->exec(
            'CREATE TABLE movies (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT,
                title TEXT,
                original_title TEXT,
                overview TEXT,
                duration_minutes INTEGER,
                release_date TEXT,
                age_rating TEXT,
                poster_path TEXT,
                backdrop_path TEXT,
                trailer_key TEXT,
                status TEXT
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE showtimes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                movie_id INTEGER,
                room_id INTEGER,
                status TEXT,
                sales_open_at TEXT,
                sales_close_at TEXT,
                starts_at TEXT,
                format TEXT,
                language TEXT
            )'
        );
        // JOIN rooms/cinemas chỉ để hiển thị tên rạp / mã phòng — đúng cột Model đọc.
        $this->pdo->exec(
            'CREATE TABLE rooms (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cinema_id INTEGER,
                code TEXT,
                name TEXT
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE cinemas (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code TEXT,
                name TEXT
            )'
        );
        $this->pdo->exec("INSERT INTO cinemas (code, name) VALUES ('CGV', 'Rạp Kiểm Chứng')");
        $this->pdo->exec("INSERT INTO rooms (cinema_id, code, name) VALUES (1, 'A1', 'Phòng A1')");
    }

    // ==============================================================
    // Danh sách phim
    // ==============================================================

    public function testIndexRendersMoviesComingFromTheModel(): void
    {
        $this->insertMovie('Phim Kiểm Chứng', 'published', 120, '13+');
        $this->insertOpenShowtime(1);

        $body = $this->indexBody();

        $this->assertStringContainsString('Phim Kiểm Chứng', $body);
        $this->assertStringContainsString('120', $body);
        $this->assertStringContainsString('13+', $body);
        $this->assertStringContainsString('Phim đang chiếu', $body);
    }

    public function testIndexShowsEmptyStateWhenNoMovieIsNowShowing(): void
    {
        $this->insertMovie('Phim Chưa Bán', 'published', 90, null);
        // Suất đã đóng bán → phim không đạt điều kiện "đang chiếu".
        $this->insertShowtime(1, 'open', -7200, -3600, 3600);

        $body = $this->indexBody();

        $this->assertStringContainsString('chưa có phim nào đang chiếu', $body);
        $this->assertStringNotContainsString('Phim Chưa Bán', $body);
    }

    public function testIndexDoesNotShowAgeRatingBadgeWhenMovieHasNone(): void
    {
        $this->insertMovie('Phim Không Phân Loại', 'published', 95, null);
        $this->insertOpenShowtime(1);

        $body = $this->indexBody();

        $this->assertStringContainsString('Phim Không Phân Loại', $body);
        $this->assertStringNotContainsString('badge', $body);
    }

    public function testIndexDoesNotShowSeatsOrPriceBecauseQueryDoesNotProveThem(): void
    {
        $this->insertMovie('Phim Có Lịch', 'published', 100, 'PG');
        $this->insertOpenShowtime(1);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('còn ghế', $body);
        $this->assertStringNotContainsString('VND', $body);
    }

    // ==============================================================
    // Escape
    // ==============================================================

    public function testIndexEscapesHtmlCharactersComingFromTheDatabase(): void
    {
        $this->insertMovie('<script>alert("x")</script>', 'published', 100, null);
        $this->insertOpenShowtime(1);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('<script>', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
        $this->assertStringContainsString('&quot;x&quot;', $body);
    }

    public function testIndexEscapesHtmlCharactersInsideImageAttribute(): void
    {
        $this->insertMovie('Phim Poster', 'published', 100, null, '/poster.jpg" onerror="alert(1)');
        $this->insertOpenShowtime(1);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('onerror="alert(1)"', $body);
        $this->assertStringContainsString('&quot;', $body);
    }

    // ==============================================================
    // Poster
    // ==============================================================

    public function testIndexShowsPlaceholderWhenPosterIsMissing(): void
    {
        $this->insertMovie('Phim Không Poster', 'published', 100, null, null);
        $this->insertOpenShowtime(1);

        $body = $this->indexBody();

        $this->assertStringContainsString('Không có poster', $body);
        $this->assertStringNotContainsString('<img', $body);
    }

    public function testIndexShowsPlaceholderWhenPosterSourceIsUnsafe(): void
    {
        $this->insertMovie('Phim Poster Nguy Hiểm', 'published', 100, null, 'javascript:alert(1)');
        $this->insertOpenShowtime(1);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('javascript:', $body);
        $this->assertStringContainsString('Không có poster', $body);
    }

    public function testIndexAcceptsHttpsPosterUrl(): void
    {
        $this->insertMovie('Phim Poster Hợp Lệ', 'published', 100, null, 'https://cdn.example.com/a.jpg');
        $this->insertOpenShowtime(1);

        $body = $this->indexBody();

        $this->assertStringContainsString('src="https://cdn.example.com/a.jpg"', $body);
    }

    public function testIndexAcceptsInternalPosterPath(): void
    {
        $this->insertMovie('Phim Poster Nội Bộ', 'published', 100, null, '/assets/posters/b.jpg');
        $this->insertOpenShowtime(1);

        $body = $this->indexBody();

        $this->assertStringContainsString('src="/assets/posters/b.jpg"', $body);
    }

    public function testIndexRejectsPosterPathWithBackslashBecauseBrowserNormalisesIt(): void
    {
        // "/\evil.com/x.jpg" → trình duyệt quy backslash về '/' → "//evil.com/x.jpg"
        // (protocol-relative) → gọi ra ngoài. Phải bị loại.
        $this->insertMovie('Phim Poster Backslash', 'published', 100, null, '/\evil.com/x.jpg');
        $this->insertOpenShowtime(1);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('evil.com', $body);
        $this->assertStringContainsString('Không có poster', $body);
    }

    // ==============================================================
    // Lỗi DB
    // ==============================================================

    public function testIndexReturns503WhenDatabaseFails(): void
    {
        // PDO trỏ cổng đóng → PDO ném PDOException thật.
        $db = new Database([
            'host' => '127.0.0.1',
            'port' => 1,
            'name' => 'secret-db',
            'user' => 'app',
            'password' => 'super-secret-password-XYZ',
            'charset' => 'utf8mb4',
            'timeout' => 1,
        ]);
        $controller = new HomeController(new View(), new Movie($db));

        $response = $controller->index(Request::forTest('GET', '/'));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(503, $response->getStatus());

        $body = $response->getBody();
        $this->assertStringContainsString('503', $body);
        // KHÔNG được lộ chi tiết lỗi ra trang công khai.
        $this->assertStringNotContainsString('super-secret-password-XYZ', $body);
        $this->assertStringNotContainsString('secret-db', $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('PDOException', $body);
        // Lỗi KHÔNG được nuốt thành danh sách rỗng.
        $this->assertStringNotContainsString('Chưa có phim nào đang chiếu', $body);
    }

    // ==============================================================
    // Trang chi tiết phim + lịch chiếu (Task 4.2)
    // ==============================================================

    public function testDetailRendersMovieAndGroupedShowtimes(): void
    {
        $movieId = $this->insertMovie('Phim Có Lịch Chiếu', 'published', 118, 'PG-13', null);
        $this->insertShowtime($movieId, 'open', -3600, 7200, 7200);
        $this->insertShowtime($movieId, 'open', -3600, 7200, 10800);

        $response = $this->controller()->detail(Request::forTest('GET', '/movies', [
            'slug' => $this->slugOf($movieId),
        ]));

        $this->assertSame(200, $response->getStatus());
        $body = $response->getBody();
        $this->assertStringContainsString('Phim Có Lịch Chiếu', $body);
        $this->assertStringContainsString('118', $body);
        $this->assertStringContainsString('PG-13', $body);
        $this->assertStringContainsString('Rạp Kiểm Chứng', $body);
        $this->assertStringContainsString('Phòng A1', $body);
    }

    public function testDetailShowsEmptyScheduleMessageWhenMovieHasNoBookableShowtime(): void
    {
        $movieId = $this->insertMovie('Phim Chưa Có Suất', 'published', 90, null);
        // Suất đã đóng bán → không còn suất bán được, nhưng phim vẫn published.
        $this->insertShowtime($movieId, 'open', -7200, -3600, 3600);

        $response = $this->controller()->detail(Request::forTest('GET', '/movies', [
            'slug' => $this->slugOf($movieId),
        ]));

        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('Hiện chưa có suất chiếu', $response->getBody());
    }

    public function testDetailReturns404ForMovieThatDoesNotExist(): void
    {
        $response = $this->controller()->detail(Request::forTest('GET', '/movies', [
            'slug' => 'khong-ton-tai-abc',
        ]));

        $this->assertSame(404, $response->getStatus());
        $this->assertStringContainsString('404', $response->getBody());
    }

    public function testDetailReturns404ForDraftMovie(): void
    {
        $movieId = $this->insertMovie('Phim Nháp', 'draft', 100, null);

        $response = $this->controller()->detail(Request::forTest('GET', '/movies', [
            'slug' => $this->slugOf($movieId),
        ]));

        $this->assertSame(404, $response->getStatus());
    }

    public function testDetailReturns404ForArchivedMovie(): void
    {
        $movieId = $this->insertMovie('Phim Lưu Trữ', 'archived', 100, null);

        $response = $this->controller()->detail(Request::forTest('GET', '/movies', [
            'slug' => $this->slugOf($movieId),
        ]));

        $this->assertSame(404, $response->getStatus());
    }

    /**
     * @dataProvider invalidSlugProvider
     * @param array<string,mixed> $query
     */
    public function testDetailReturns404ForInvalidSlugWithoutTouchingDatabase(array $query): void
    {
        // PDO trỏ cổng đóng: nếu controller tra DB trước khi validate slug,
        // test này sẽ nhận 503 thay vì 404 → chứng minh slug bị loại TRƯỚC query.
        $db = new Database([
            'host' => '127.0.0.1',
            'port' => 1,
            'name' => 'secret-db',
            'user' => 'app',
            'password' => 'super-secret-password-XYZ',
            'charset' => 'utf8mb4',
            'timeout' => 1,
        ]);
        $controller = new HomeController(new View(), new Movie($db));

        $response = $controller->detail(Request::forTest('GET', '/movies', $query));

        $this->assertSame(
            404,
            $response->getStatus(),
            'Slug thiếu/rỗng/sai định dạng phải 404 mà không query DB'
        );
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidSlugProvider(): array
    {
        return [
            'thiếu slug'          => [[]],
            'slug rỗng'          => [['slug' => '']],
            'slug mảng'          => [['slug' => ['abc']]],
            'slug có hoa'        => [['slug' => 'Phim-Co-Hoa']],
            'slug bắt đầu gạch'  => [['slug' => '-lead-dash']],
            'slug chứa dấu chấm' => [['slug' => '../etc/passwd']],
            'slug có khoảng trắng' => [['slug' => 'co khoang trang']],
            'slug qá dài'        => [['slug' => str_repeat('a', 201)]],
        ];
    }

    public function testDetailEscapesHtmlComingFromTheDatabase(): void
    {
        $movieId = $this->insertMovie(
            '<script>alert("x")</script>',
            'published',
            100,
            null,
            null,
            '<img src=x onerror="alert(1)">'
        );
        $this->insertShowtime($movieId, 'open', -3600, 7200, 7200);

        $response = $this->controller()->detail(Request::forTest('GET', '/movies', [
            'slug' => $this->slugOf($movieId),
        ]));

        $body = $response->getBody();
        $this->assertStringNotContainsString('<script>', $body);
        $this->assertStringNotContainsString('onerror="alert(1)"', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
        $this->assertStringContainsString('&lt;img src=x', $body);
    }

    public function testDetailShowsPosterPlaceholderWhenPosterIsUnsafe(): void
    {
        $movieId = $this->insertMovie('Phim Poster Nguy Hiểm', 'published', 100, null, 'javascript:alert(1)');

        $response = $this->controller()->detail(Request::forTest('GET', '/movies', [
            'slug' => $this->slugOf($movieId),
        ]));

        $body = $response->getBody();
        $this->assertStringNotContainsString('javascript:', $body);
        $this->assertStringContainsString('Không có poster', $body);
    }

    public function testDetailConvertsUtcShowtimeToDisplayTimezone(): void
    {
        // 16:30 UTC = 23:30 giờ Việt Nam (UTC+7) — cùng ngày, chỉ khác giờ.
        [$movieId, $target] = $this->movieWithShowtimeAt('Phim Qua Múi Giờ', 16, 30);

        $previous = date_default_timezone_get();
        date_default_timezone_set('Asia/Ho_Chi_Minh');
        try {
            $body = $this->controller()->detail(Request::forTest('GET', '/movies', [
                'slug' => $this->slugOf($movieId),
            ]))->getBody();

            $this->assertStringContainsString('23:30', $body, '16:30 UTC phải hiện 23:30 giờ Việt Nam');
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testDetailMovesShowtimeToNextDayWhenUtcCrossesMidnightInVietnam(): void
    {
        // 18:30 UTC = 01:30 NGÀY KẾ TIẾP ở giờ Việt Nam. Nhóm ngày và giờ phải
        // cùng dùng timezone hiển thị, nếu không suất này sẽ bị xếp sai ngày
        // so với giờ hiển thị.
        [$movieId, $target] = $this->movieWithShowtimeAt('Phim Qua Nửa Đêm', 18, 30);
        $vietnam = new DateTimeZone('Asia/Ho_Chi_Minh');

        $previous = date_default_timezone_get();
        date_default_timezone_set('Asia/Ho_Chi_Minh');
        try {
            $body = $this->controller()->detail(Request::forTest('GET', '/movies', [
                'slug' => $this->slugOf($movieId),
            ]))->getBody();

            $this->assertStringContainsString('01:30', $body);
            // Ngày nhóm phải là ngày theo giờ Việt Nam (lùi 1 ngày so với UTC).
            $this->assertStringContainsString(
                $target->setTimezone($vietnam)->format('d/m/Y'),
                $body,
                'Ngày phải lấy theo timezone hiển thị, không phải ngày UTC'
            );
            $this->assertStringNotContainsString(
                $target->format('d/m/Y'),
                $body,
                'Ngày UTC không được dùng làm khoá nhóm khi đã sang ngày kế tiếp ở VN'
            );
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testDetailDoesNotShowPriceOrSeatAvailability(): void
    {
        $movieId = $this->insertMovie('Phim Có Suất', 'published', 100, null);
        $this->insertShowtime($movieId, 'open', -3600, 7200, 7200);

        $body = $this->controller()->detail(Request::forTest('GET', '/movies', [
            'slug' => $this->slugOf($movieId),
        ]))->getBody();

        $this->assertStringNotContainsString('VND', $body);
        $this->assertStringNotContainsString('còn ghế', $body);
    }

    public function testDetailReturns503WhenDatabaseFails(): void
    {
        $db = new Database([
            'host' => '127.0.0.1',
            'port' => 1,
            'name' => 'secret-db',
            'user' => 'app',
            'password' => 'super-secret-password-XYZ',
            'charset' => 'utf8mb4',
            'timeout' => 1,
        ]);
        $controller = new HomeController(new View(), new Movie($db));

        $response = $controller->detail(Request::forTest('GET', '/movies', ['slug' => 'phim-hop-le-abc']));

        $this->assertSame(503, $response->getStatus());
        $body = $response->getBody();
        $this->assertStringContainsString('503', $body);
        $this->assertStringNotContainsString('super-secret-password-XYZ', $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('PDOException', $body);
        // Lỗi DB KHÔNG được giả thành "chưa có suất chiếu".
        $this->assertStringNotContainsString('Hiện chưa có suất chiếu', $body);
    }

    // ==============================================================
    // Link từ trang chủ (Task 4.2)
    // ==============================================================

    public function testHomePageLinksToMovieDetailUsingEncodedSlug(): void
    {
        $movieId = $this->insertMovie('Phim Có Link', 'published', 100, null);
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $slug = $this->slugOf($movieId);
        $this->assertStringContainsString(
            'href="/movies?slug=' . htmlspecialchars(rawurlencode($slug), ENT_QUOTES, 'UTF-8') . '"',
            $body
        );
    }

    public function testHomePageDoesNotLinkWhenSlugIsNotValid(): void
    {
        // Slug rác trong DB không được dựng link (link đó chắc chắn 404).
        $movieId = $this->insertMovie('Phim Slug Rác', 'published', 100, null);
        $this->pdo->exec(
            "UPDATE movies SET slug = 'Slug Không Hợp Lệ' WHERE id = " . $movieId
        );
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringContainsString('Phim Slug Rác', $body);
        $this->assertStringNotContainsString('/movies?slug=', $body);
    }

    // ==============================================================
    // Trang lỗi (giữ nguyên hợp đồng cũ)
    // ==============================================================

    public function testNotFoundRenders404Page(): void
    {
        $controller = $this->controller();
        $html = $controller->notFound(Request::forTest('GET', '/abc'));
        $this->assertStringContainsString('404', $html);
        $this->assertStringContainsString('Không tìm thấy trang', $html);
    }

    public function testMethodNotAllowedRenders405PageWithMethodAndAllowList(): void
    {
        $controller = $this->controller();
        $html = $controller->methodNotAllowed(
            Request::forTest('POST', '/items'),
            ['GET']
        );
        $this->assertStringContainsString('405', $html);
        $this->assertStringContainsString('POST', $html);
        $this->assertStringContainsString('GET', $html);
    }

    // ==============================================================
    // Helper
    // ==============================================================

    private function controller(): HomeController
    {
        return new HomeController(new View(), new Movie(new Database(null, $this->pdo)));
    }

    private function indexBody(): string
    {
        $response = $this->controller()->index(Request::forTest('GET', '/'));
        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatus());
        return $response->getBody();
    }

    private function insertMovie(
        string $title,
        string $status,
        int $durationMinutes,
        ?string $ageRating,
        ?string $posterPath = null,
        ?string $overview = null
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, age_rating, poster_path, status, overview)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            'slug-' . bin2hex(random_bytes(4)),
            $title,
            $durationMinutes,
            $ageRating,
            $posterPath,
            $status,
            $overview,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Slug đã sinh của fixture — cần cho test gọi `?slug=`. */
    private function slugOf(int $movieId): string
    {
        $stmt = $this->pdo->prepare('SELECT slug FROM movies WHERE id = ?');
        $stmt->execute([$movieId]);

        return (string) $stmt->fetchColumn();
    }

    /**
     * Phim published + 1 suất bán được, đặt đúng giờ UTC `$hour:$minute` và
     * chưa bắt đầu.
     *
     * Nếu giờ đó đã qua hôm nay, lùi sang ngày kế tiếp — suất đã bắt đầu sẽ bị
     * `starts_at > asOf` loại và test thành xanh vô lý đúng lúc múi giờ sai.
     *
     * @return array{0:int,1:DateTimeImmutable} [movieId, thời điểm UTC của suất]
     */
    private function movieWithShowtimeAt(string $title, int $hour, int $minute): array
    {
        $movieId = $this->insertMovie($title, 'published', 100, null);

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $target = $now->setTime($hour, $minute);
        if ($target <= $now) {
            $target = $target->modify('+1 day');
        }

        $this->insertShowtimeAt(
            $movieId,
            'open',
            $now->modify('-1 hour'),
            $target->modify('+2 hours'),
            $target
        );

        return [$movieId, $target];
    }

    /**
     * Suất chiếu hợp lệ: đã mở bán, chưa đóng bán, chưa bắt đầu (so với "bây giờ").
     */
    private function insertOpenShowtime(int $movieId): int
    {
        return $this->insertShowtime($movieId, 'open', -3600, 1800, 3600);
    }

    /**
     * @param int $salesOpenOffset  giây so với "bây giờ" (âm = quá khứ)
     * @param int $salesCloseOffset giây so với "bây giờ"
     * @param int $startsOffset     giây so với "bây giờ"
     */
    private function insertShowtime(
        int $movieId,
        string $status,
        int $salesOpenOffset,
        int $salesCloseOffset,
        int $startsOffset
    ): int {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $this->insertShowtimeAt(
            $movieId,
            $status,
            $now->modify(sprintf('%+d seconds', $salesOpenOffset)),
            $now->modify(sprintf('%+d seconds', $salesCloseOffset)),
            $now->modify(sprintf('%+d seconds', $startsOffset))
        );
    }

    /**
     * Suất chiếu với mốc thời gian TUYỆT ĐỐI (UTC) — dùng khi test cần nhắm
     * đúng một giờ cụ thể trong ngày để kiểm tra chuyển múi giờ hiển thị.
     */
    private function insertShowtimeAt(
        int $movieId,
        string $status,
        DateTimeImmutable $salesOpenAt,
        DateTimeImmutable $salesCloseAt,
        DateTimeImmutable $startsAt
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, status, sales_open_at, sales_close_at, starts_at, format, language)
             VALUES (?, 1, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $movieId,
            $status,
            $this->at($salesOpenAt),
            $this->at($salesCloseAt),
            $this->at($startsAt),
            '2D',
            'vi',
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.u');
    }
}
