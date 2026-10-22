<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controllers;

use App\Controllers\HomeController;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\Movie;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử seam App\Controllers\HomeController (Task 4.1 — trang chủ).
 *
 * Seam: HTTP-ish contract của controller — `index(Request): Response` trả
 * HTML render. Quan sát qua HTML trả về, KHÔNG assert vào SQL nội bộ.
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
                status TEXT,
                sales_open_at TEXT,
                sales_close_at TEXT,
                starts_at TEXT
            )'
        );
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
        ?string $posterPath = null
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, age_rating, poster_path, status)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            'slug-' . bin2hex(random_bytes(4)),
            $title,
            $durationMinutes,
            $ageRating,
            $posterPath,
            $status,
        ]);
        return (int) $this->pdo->lastInsertId();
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
        $stmt = $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, status, sales_open_at, sales_close_at, starts_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $movieId,
            $status,
            $this->at($now, $salesOpenOffset),
            $this->at($now, $salesCloseOffset),
            $this->at($now, $startsOffset),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function at(DateTimeImmutable $now, int $offsetSeconds): string
    {
        return $now->modify(sprintf('%+d seconds', $offsetSeconds))->format('Y-m-d H:i:s.u');
    }
}
