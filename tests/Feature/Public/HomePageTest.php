<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Tests\Support\TestResponse as Response;
use App\Tests\Feature\Models\ModelTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Trang chủ và trang chi tiết phim qua HTTP trên MySQL, port từ `HomeControllerTest` (giữ assertion).
 * Logic chuẩn hoá thuần nằm ở `MoviePresenterTest`. Fixture rollback cùng transaction của `ModelTestCase`.
 */
final class HomePageTest extends ModelTestCase
{
    private PDO $pdo;
    private int $roomId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = $this->transactionPdo;
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->prepare(
            "INSERT INTO cinemas (code, name, address, timezone, is_active, created_at, updated_at)
             VALUES (?, 'Rạp Kiểm Chứng', 'Test', 'Asia/Ho_Chi_Minh', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute(['HP-' . bin2hex(random_bytes(4))]);
        $this->pdo->prepare(
            "INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active,
                                created_at, updated_at)
             VALUES (?, 'A1', 'Phòng A1', 1, 1, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute([(int) $this->pdo->lastInsertId()]);
        $this->roomId = (int) $this->pdo->lastInsertId();
    }

    // ==============================================================
    // Danh sách phim
    // ==============================================================

    public function testIndexRendersMoviesComingFromTheModel(): void
    {
        $movieId = $this->insertMovie('Phim Kiểm Chứng', 'published', 120, '13+');
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringContainsString('Phim Kiểm Chứng', $body);
        $this->assertStringContainsString('120', $body);
        $this->assertStringContainsString('13+', $body);
        $this->assertStringContainsString('Phim đang chiếu', $body);
    }

    public function test_english_cookie_shows_english_title_and_unknown_cookie_shows_vietnamese(): void
    {
        $movieId = $this->insertMovie('Ma Trận Kiểm Chứng', 'published', 120, null, '/assets/posters/vi-check.jpg',
            'Mô tả tiếng Việt');
        $this->pdo->prepare('UPDATE movies SET title_en = ?, overview_en = ?, poster_path_en = ? WHERE id = ?')
            ->execute(['The Matrix Check', 'English overview', '/assets/posters/en-check.jpg', $movieId]);
        // Có ảnh nền thì phim lên hero: hero cũng phải đổi tên, mô tả, poster theo ngôn ngữ.
        $this->setBackdrop($movieId, '/assets/backdrops/check.jpg');
        $this->insertOpenShowtime($movieId);
        $detail = '/movies?slug=' . rawurlencode($this->slugOf($movieId));
        $english = (string) $this->withUnencryptedCookie('cb_locale', 'en')->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('cb-hero-overview">English overview', $english);
        $this->assertStringNotContainsString('Mô tả tiếng Việt', $english);

        $home = (string) $this->withUnencryptedCookie('cb_locale', 'en')->get('/')->assertOk()->getContent();
        $page = (string) $this->withUnencryptedCookie('cb_locale', 'en')->get($detail)->assertOk()->getContent();
        $this->assertStringContainsString('The Matrix Check', $home);
        $this->assertStringNotContainsString('Ma Trận Kiểm Chứng', $home);
        $this->assertStringContainsString('/assets/posters/en-check.jpg', $home);
        $this->assertStringNotContainsString('/assets/posters/vi-check.jpg', $home);
        $this->assertStringContainsString('/assets/posters/en-check.jpg', $page);
        $this->assertStringContainsString('<title>The Matrix Check', $page);
        $this->assertStringContainsString('<meta name="description" content="English overview">', $page);
        $this->assertStringContainsString('<p class="cb-reading">English overview</p>', $page);
        $this->assertStringNotContainsString('Mô tả tiếng Việt', $page);

        $page = (string) $this->withUnencryptedCookie('cb_locale', 'xx')->get($detail)->assertOk()->getContent();
        $this->assertStringContainsString('<title>Ma Trận Kiểm Chứng', $page);
        $this->assertStringContainsString('Mô tả tiếng Việt', $page);
        $this->assertStringNotContainsString('The Matrix Check', $page);
        $this->assertStringContainsString('/assets/posters/vi-check.jpg', $page);
        $this->assertStringNotContainsString('/assets/posters/en-check.jpg', $page);
    }

    public function testIndexShowsEmptyStateWhenNoMovieIsNowShowing(): void
    {
        $movieId = $this->insertMovie('Phim Chưa Bán', 'published', 90, null);
        // Suất đã đóng bán → phim không đạt điều kiện "đang chiếu".
        $this->insertShowtime($movieId, 'open', -7200, -3600, 3600);

        $body = $this->indexBody();

        $this->assertStringContainsString('chưa có phim nào đang chiếu', $body);
        $this->assertStringNotContainsString('Phim Chưa Bán', $body);
    }

    public function testIndexDoesNotShowAgeRatingBadgeWhenMovieHasNone(): void
    {
        $movieId = $this->insertMovie('Phim Không Phân Loại', 'published', 95, null);
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringContainsString('Phim Không Phân Loại', $body);
        $this->assertStringNotContainsString('badge', $body);
    }

    public function testIndexDoesNotShowSeatsOrPriceBecauseQueryDoesNotProveThem(): void
    {
        $movieId = $this->insertMovie('Phim Có Lịch', 'published', 100, 'PG');
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('còn ghế', $body);
        $this->assertStringNotContainsString('VND', $body);
    }

    // ==============================================================
    // Escape
    // ==============================================================

    public function testIndexEscapesHtmlCharactersComingFromTheDatabase(): void
    {
        $movieId = $this->insertMovie('<script>alert("x")</script>', 'published', 100, null);
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('<script>', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
        $this->assertStringContainsString('&quot;x&quot;', $body);
    }

    public function testIndexEscapesHtmlCharactersInsideImageAttribute(): void
    {
        $movieId = $this->insertMovie('Phim Poster', 'published', 100, null, '/poster.jpg" onerror="alert(1)');
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('onerror="alert(1)"', $body);
        $this->assertStringContainsString('&quot;', $body);
    }

    // ==============================================================
    // Poster
    // ==============================================================

    public function testIndexShowsPlaceholderWhenPosterIsMissing(): void
    {
        $movieId = $this->insertMovie('Phim Không Poster', 'published', 100, null, null);
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringContainsString('Không có poster', $body);
        $this->assertStringNotContainsString('<img', $body);
    }

    public function testIndexShowsPlaceholderWhenPosterSourceIsUnsafe(): void
    {
        $movieId = $this->insertMovie('Phim Poster Nguy Hiểm', 'published', 100, null, 'javascript:alert(1)');
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('javascript:', $body);
        $this->assertStringContainsString('Không có poster', $body);
    }

    public function testIndexAcceptsHttpsPosterUrl(): void
    {
        $movieId = $this->insertMovie('Phim Poster Hợp Lệ', 'published', 100, null, 'https://cdn.example.com/a.jpg');
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringContainsString('src="https://cdn.example.com/a.jpg"', $body);
    }

    public function testIndexAcceptsInternalPosterPath(): void
    {
        $movieId = $this->insertMovie('Phim Poster Nội Bộ', 'published', 100, null, '/assets/posters/b.jpg');
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringContainsString('src="/assets/posters/b.jpg"', $body);
    }

    public function testIndexRejectsPosterPathWithBackslashBecauseBrowserNormalisesIt(): void
    {
        // "/\evil.com/x.jpg" → trình duyệt quy backslash về '/' → "//evil.com/x.jpg"
        // (protocol-relative) → gọi ra ngoài. Phải bị loại.
        $movieId = $this->insertMovie('Phim Poster Backslash', 'published', 100, null, '/\evil.com/x.jpg');
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('evil.com', $body);
        $this->assertStringContainsString('Không có poster', $body);
    }

    // ==============================================================
    // Banner phim nổi bật
    // ==============================================================

    public function testIndexShowsHeroWithBackdrop(): void
    {
        $movieId = $this->insertMovie('Phim Nổi Bật', 'published', 100, null);
        $this->setBackdrop($movieId, 'https://cdn.example.com/b.jpg');
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringContainsString('class="cb-hero"', $body);
        $this->assertStringContainsString('src="https://cdn.example.com/b.jpg"', $body);
        $this->assertStringContainsString('Đặt vé', $body);
        // Một phim thì không có nút trượt và không tự chuyển.
        $this->assertStringNotContainsString('data-bs-slide', $body);
        $this->assertStringNotContainsString('data-bs-ride', $body);
    }

    public function testIndexSlidesThroughEveryHeroMovie(): void
    {
        foreach (['Phim Trượt Một' => 'https://cdn.example.com/1.jpg', 'Phim Trượt Hai' => 'https://cdn.example.com/2.jpg'] as $title => $url) {
            $movieId = $this->insertMovie($title, 'published', 100, null);
            $this->setBackdrop($movieId, $url);
            $this->insertOpenShowtime($movieId);
        }

        $body = $this->indexBody();

        $this->assertSame(2, substr_count($body, 'class="cb-hero"'));
        $this->assertSame(1, substr_count($body, 'carousel-item active'));
        $this->assertStringContainsString('data-bs-slide="next"', $body);
        $this->assertStringContainsString('data-bs-slide-to="1"', $body);
        $this->assertStringContainsString('/assets/js/home-hero.js', $body);
    }

    public function testIndexHasNoHeroWithUnsafeBackdrop(): void
    {
        $movieId = $this->insertMovie('Phim Backdrop Nguy Hiểm', 'published', 100, null);
        $this->setBackdrop($movieId, 'javascript:alert(1)');
        $this->insertOpenShowtime($movieId);

        $body = $this->indexBody();

        $this->assertStringNotContainsString('cb-hero', $body);
        $this->assertStringNotContainsString('<img', $body);
        $this->assertStringNotContainsString('javascript:', $body);
    }

    // ==============================================================
    // Lỗi DB
    // ==============================================================

    public function testIndexReturns503WhenDatabaseFails(): void
    {
        // Câu đọc phim bị tiêm lỗi: slug sai mà vẫn truy vấn thì nhận 503 thay vì 404.
        $this->failMovieQueries();

        $response = $this->page('/');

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

        $response = $this->page('/movies', [
            'slug' => $this->slugOf($movieId),
        ]);

        $this->assertSame(200, $response->getStatus());
        $body = $response->getBody();
        $this->assertStringContainsString('Phim Có Lịch Chiếu', $body);
        $this->assertStringContainsString('118', $body);
        $this->assertStringContainsString('PG-13', $body);
        $this->assertStringContainsString('Rạp Kiểm Chứng', $body);
        $this->assertStringContainsString('Phòng A1', $body);
    }

    public function testDetailShowsDayNavOnlyForSeveralDays(): void
    {
        $movieId = $this->insertMovie('Phim Nhiều Ngày', 'published', 100, null);
        $this->insertShowtime($movieId, 'open', -3600, 7200, 7200);

        $oneDay = $this->page('/movies', ['slug' => $this->slugOf($movieId)])->getBody();

        $this->assertStringNotContainsString('cb-day-nav', $oneDay);

        // Cách suất đầu hơn một ngày nên chắc chắn thuộc nhóm ngày khác.
        $this->insertShowtime($movieId, 'open', -3600, 7200, 172800);

        $twoDays = $this->page('/movies', ['slug' => $this->slugOf($movieId)])->getBody();

        $this->assertStringContainsString('cb-day-nav', $twoDays);
        preg_match_all('/href="#(ngay-\d{4}-\d{2}-\d{2})"/', $twoDays, $links);
        preg_match_all('/<section class="cb-day-group" id="(ngay-\d{4}-\d{2}-\d{2})"/', $twoDays, $groups);
        $this->assertCount(2, array_unique($groups[1]));
        // Mỗi nút trỏ đúng một nhóm ngày, cùng thứ tự.
        $this->assertSame($groups[1], $links[1]);
    }

    public function testDetailShowsEmptyScheduleMessageWhenMovieHasNoBookableShowtime(): void
    {
        $movieId = $this->insertMovie('Phim Chưa Có Suất', 'published', 90, null);
        // Suất đã đóng bán → không còn suất bán được, nhưng phim vẫn published.
        $this->insertShowtime($movieId, 'open', -7200, -3600, 3600);

        $response = $this->page('/movies', [
            'slug' => $this->slugOf($movieId),
        ]);

        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('Hiện chưa có suất chiếu', $response->getBody());
    }

    public function testDetailReturns404ForMovieThatDoesNotExist(): void
    {
        $response = $this->page('/movies', [
            'slug' => 'khong-ton-tai-abc',
        ]);

        $this->assertSame(404, $response->getStatus());
        $this->assertStringContainsString('404', $response->getBody());
    }

    public function testDetailReturns404ForDraftMovie(): void
    {
        $movieId = $this->insertMovie('Phim Nháp', 'draft', 100, null);

        $response = $this->page('/movies', [
            'slug' => $this->slugOf($movieId),
        ]);

        $this->assertSame(404, $response->getStatus());
    }

    public function testDetailReturns404ForArchivedMovie(): void
    {
        $movieId = $this->insertMovie('Phim Lưu Trữ', 'archived', 100, null);

        $response = $this->page('/movies', [
            'slug' => $this->slugOf($movieId),
        ]);

        $this->assertSame(404, $response->getStatus());
    }

    /** @param array<string,mixed> $query */
    #[DataProvider('invalidSlugProvider')]
    public function testDetailReturns404ForInvalidSlugWithoutTouchingDatabase(array $query): void
    {
        // Câu đọc phim bị tiêm lỗi: slug sai mà vẫn truy vấn thì nhận 503 thay vì 404.
        $this->failMovieQueries();

        $response = $this->page('/movies', $query);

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

        $response = $this->page('/movies', [
            'slug' => $this->slugOf($movieId),
        ]);

        $body = $response->getBody();
        $this->assertStringNotContainsString('<script>', $body);
        $this->assertStringNotContainsString('onerror="alert(1)"', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
        $this->assertStringContainsString('&lt;img src=x', $body);
    }

    public function testDetailShowsPosterPlaceholderWhenPosterIsUnsafe(): void
    {
        $movieId = $this->insertMovie('Phim Poster Nguy Hiểm', 'published', 100, null, 'javascript:alert(1)');

        $response = $this->page('/movies', [
            'slug' => $this->slugOf($movieId),
        ]);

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
            $body = $this->page('/movies', [
                'slug' => $this->slugOf($movieId),
            ])->getBody();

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
            $body = $this->page('/movies', [
                'slug' => $this->slugOf($movieId),
            ])->getBody();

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

        $body = $this->page('/movies', [
            'slug' => $this->slugOf($movieId),
        ])->getBody();

        $this->assertStringNotContainsString('VND', $body);
        $this->assertStringNotContainsString('còn ghế', $body);
    }

    public function testDetailReturns503WhenDatabaseFails(): void
    {
        // Câu đọc phim bị tiêm lỗi: slug sai mà vẫn truy vấn thì nhận 503 thay vì 404.
        $this->failMovieQueries();

        $response = $this->page('/movies', ['slug' => 'phim-hop-le-abc']);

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
        $html = $this->page('/abc')->getBody();
        $this->assertStringContainsString('404', $html);
        $this->assertStringContainsString('Không tìm thấy trang', $html);
    }

    public function testMethodNotAllowedRenders405PageWithMethodAndAllowList(): void
    {
        $html = (string) $this->post('/movies')->assertStatus(405)->getContent();
        $this->assertStringContainsString('405', $html);
        $this->assertStringContainsString('POST', $html);
        $this->assertStringContainsString('GET', $html);
    }

    // ==============================================================
    // Helper
    // ==============================================================

    /** @param array<string,mixed> $query */
    private function page(string $path, array $query = []): Response
    {
        $response = $this->get($path . ($query === [] ? '' : '?' . http_build_query($query)));

        return new Response($response->getStatusCode(), [], (string) $response->getContent());
    }

    /** Mọi câu đọc bảng `movies` ném lỗi mang chuỗi bí mật giả; câu khác (session) chạy bình thường. */
    private function failMovieQueries(): void
    {
        $this->connection->beforeExecuting(static function (string $sql, array $bindings): void {
            if (str_contains($sql, 'from `movies`')) {
                throw new QueryException('mysql', $sql, $bindings, new PDOException(
                    'SQLSTATE[HY000] secret-db super-secret-password-XYZ'
                ));
            }
        });
    }

    private function indexBody(): string
    {
        $response = $this->page('/');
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
            'INSERT INTO movies (slug, title, duration_minutes, age_rating, poster_path, status, overview,
                                 created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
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

    private function setBackdrop(int $movieId, string $path): void
    {
        $this->pdo->prepare('UPDATE movies SET backdrop_path = ? WHERE id = ?')->execute([$path, $movieId]);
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
            $target,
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
            "INSERT INTO showtimes (movie_id, room_id, status, sales_open_at, sales_close_at, starts_at, ends_at,
                                    occupied_until, format, language, movie_title_snapshot,
                                    duration_minutes_snapshot, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, '2D', 'vi', 'Fixture', 100, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        );
        $stmt->execute([
            $movieId,
            $this->roomId,
            $status,
            $this->at($salesOpenAt),
            $this->at($salesCloseAt),
            $this->at($startsAt),
            $this->at($startsAt->modify('+2 hours')),
            $this->at($startsAt->modify('+150 minutes')),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.u');
    }
}
