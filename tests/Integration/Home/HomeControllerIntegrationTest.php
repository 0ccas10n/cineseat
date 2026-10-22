<?php

declare(strict_types=1);

namespace App\Tests\Integration\Home;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Integration test luồng trang chủ + trang chi tiết phim (Task 4.1, 4.2)
 * — MySQL thật.
 *
 * @group integration
 *
 * Seam: `Router::dispatch()` với đúng closure của production
 * (`routes/web.php`) → HomeController → Movie → View → Response.
 * Quan sát qua HTML trả về + header, KHÔNG assert SQL nội bộ.
 *
 * Quy tắc:
 * - Chỉ dùng `cinema_booking_test` (guard trước mọi DML).
 * - Fixture do chính test tạo trong transaction, ROLLBACK ở tearDown —
 *   kể cả khi setUp lỗi (PHPUnit không gọi tearDown khi setUp throw).
 * - KHÔNG phụ thuộc seed/dữ liệu dư: assertion chỉ xét dòng có tiền tố
 *   'hometest-' (trạng thái rỗng được kiểm ở unit test với DB cô lập).
 *
 * Hợp đồng thời gian: controller dùng "bây giờ" (UTC); fixture dựng theo
 * đúng thời điểm đó (mở bán quá khứ, đóng bán tương lai, bắt đầu tương lai)
 * nên test ổn định, không phụ thuộc seed còn hạn.
 */
final class HomeControllerIntegrationTest extends TestCase
{
    private const PREFIX = 'hometest-';

    private PDO $pdo;
    private int $cinemaId;
    private int $roomId;

    protected function setUp(): void
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        $this->pdo = new SessionCountingPdo(
            $dsn,
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );

        $actual = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame(
            'cinema_booking_test',
            $actual,
            "BẮT BUỘC chạy trên cinema_booking_test, đang ở '{$actual}'"
        );

        $this->pdo->beginTransaction();
        try {
            $this->cinemaId = $this->createCinema();
            $this->roomId = $this->createRoom();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    // ==============================================================
    // Render từ dữ liệu DB thật
    // ==============================================================

    public function testHomePageRendersMovieComingFromTheDatabase(): void
    {
        $slug = self::PREFIX . 'render';
        $this->createMovie($slug, 'Phim Từ Database Thật', 'published', 123, '13+');
        $this->createOpenShowtime($slug);

        $body = $this->homeBody();

        $this->assertStringContainsString('Phim Từ Database Thật', $body);
        $this->assertStringContainsString('123', $body);
        $this->assertStringContainsString('13+', $body);
    }

    public function testHomePageEscapesHtmlCharactersComingFromTheDatabase(): void
    {
        $slug = self::PREFIX . 'xss';
        $this->createMovie($slug, '<script>alert("x")</script>', 'published', 100, null);
        $this->createOpenShowtime($slug);

        $body = $this->homeBody();

        $this->assertStringNotContainsString('<script>', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
    }

    public function testHomePageDoesNotRenderDraftMovieAsNowShowing(): void
    {
        $slug = self::PREFIX . 'draft';
        $this->createMovie($slug, 'Phim Nháp', 'draft', 100, null);
        $this->createOpenShowtime($slug);

        $body = $this->homeBody();

        $this->assertStringNotContainsString('Phim Nháp', $body);
    }

    // ==============================================================
    // Trang chi tiết phim — GET /movies?slug=... (Task 4.2)
    // ==============================================================

    public function testMovieDetailPageRendersMovieAndShowtimeFromDatabase(): void
    {
        $slug = self::PREFIX . 'detail';
        $this->createMovie($slug, 'Phim Chi Tiết Thật', 'published', 118, 'PG-13');
        $this->createOpenShowtime($slug);

        $response = $this->dispatchDetail($slug);

        $this->assertSame(200, $response->getStatus());
        $body = $response->getBody();
        $this->assertStringContainsString('Phim Chi Tiết Thật', $body);
        $this->assertStringContainsString('118', $body);
        $this->assertStringContainsString('PG-13', $body);
        // Tên rạp + mã phòng tới từ JOIN rooms/cinemas.
        $this->assertStringContainsString('Home Test Cinema', $body);
        $this->assertStringNotContainsString('Hiện chưa có suất chiếu', $body);
    }

    public function testMovieDetailPageShowsEmptyScheduleForPublishedMovieWithoutShowtime(): void
    {
        $slug = self::PREFIX . 'detail-empty';
        $this->createMovie($slug, 'Phim Chưa Có Suất', 'published', 100, null);
        // Cố ý KHÔNG tạo suất: phim published vẫn phải mở được (200).

        $response = $this->dispatchDetail($slug);

        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('Hiện chưa có suất chiếu', $response->getBody());
    }

    public function testMovieDetailPageExcludesShowtimeThatIsNotBookableYet(): void
    {
        $slug = self::PREFIX . 'detail-future';
        $this->createMovie($slug, 'Phim Lịch Sau', 'published', 100, null);
        // Cửa sổ bán mở ở tương lai (chưa bán được) dù suất chưa bắt đầu.
        $this->createCustomShowtime($slug, 'open', '+1 hour', '+2 hours', '+3 hours');

        $body = $this->dispatchDetail($slug)->getBody();

        $this->assertStringContainsString('Hiện chưa có suất chiếu', $body);
    }

    public function testMovieDetailPageReturns404ForDraftMovie(): void
    {
        $slug = self::PREFIX . 'detail-draft';
        $this->createMovie($slug, 'Phim Nháp Chi Tiết', 'draft', 100, null);
        $this->createOpenShowtime($slug);

        $this->assertSame(404, $this->dispatchDetail($slug)->getStatus());
    }

    public function testMovieDetailPageReturns404ForArchivedMovie(): void
    {
        $slug = self::PREFIX . 'detail-archived';
        $this->createMovie($slug, 'Phim Lưu Trữ', 'archived', 100, null);
        $this->createOpenShowtime($slug);

        $this->assertSame(404, $this->dispatchDetail($slug)->getStatus());
    }

    public function testMovieDetailPageReturns404ForUnknownSlug(): void
    {
        $this->assertSame(404, $this->dispatchDetail(self::PREFIX . 'khong-ton-tai')->getStatus());
    }

    public function testMovieDetailPageReturns404ForMissingOrInvalidSlug(): void
    {
        foreach ([[], ['slug' => ''], ['slug' => ['mang']], ['slug' => 'Phim-Co-Hoa']] as $query) {
            $response = $this->dispatch('GET', '/movies', $query);

            $this->assertSame(
                404,
                $response->getStatus(),
                'Slug thiếu/rỗng/dạng mảng/sai định dạng phải 404, không phải 500'
            );
        }
    }

    public function testHomePageLinksToMovieDetailForNowShowingMovie(): void
    {
        $slug = self::PREFIX . 'detail-link';
        $this->createMovie($slug, 'Phim Có Link', 'published', 100, null);
        $this->createOpenShowtime($slug);

        $body = $this->homeBody();

        $this->assertStringContainsString(
            'href="/movies?slug=' . htmlspecialchars(rawurlencode($slug), ENT_QUOTES, 'UTF-8') . '"',
            $body
        );
    }

    public function testGetMovieDetailDoesNotQuerySessionNorEmitCookie(): void
    {
        $slug = self::PREFIX . 'detail-nosession';
        $this->createMovie($slug, 'Phim Public Chi Tiết', 'published', 100, null);
        $this->createOpenShowtime($slug);

        $sessionsBefore = $this->countSessions();
        $this->pdo->sessionQueryCount = 0;

        // Gửi KÈM cookie: nếu `/movies` bị lỡ đưa vào `$identityPaths`, hook sẽ
        // load session và query `user_sessions` ⇒ test này bắt được. Không có
        // cookie thì `getSessionSecret()` trả null TRƯỚC khi query ⇒ assertion
        // 0 query luôn đúng ⇒ không chứng minh được gì.
        $response = $this->dispatchDetail($slug, ['cinema_session' => self::PREFIX . 'khong-ton-tai']);

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(
            0,
            $this->pdo->sessionQueryCount,
            'GET /movies KHÔNG được query bảng user_sessions (public, không load session)'
        );
        $this->assertArrayNotHasKey(
            'Set-Cookie',
            $response->getHeaders(),
            'GET /movies KHÔNG được set cookie session'
        );
        $this->assertSame(
            $sessionsBefore,
            $this->countSessions(),
            'GET /movies KHÔNG được tạo row session mới'
        );
    }

    // ==============================================================
    // Luồng GET / không phát sinh session/cookie
    // ==============================================================

    public function testGetHomeDoesNotQuerySessionNorEmitCookie(): void
    {
        $slug = self::PREFIX . 'nosession';
        $this->createMovie($slug, 'Phim Public', 'published', 100, null);
        $this->createOpenShowtime($slug);

        $sessionsBefore = $this->countSessions();
        $this->pdo->sessionQueryCount = 0;

        // Gửi KÈM cookie — lý do giống test chi tiết: không có cookie thì
        // assertion "0 query user_sessions" luôn đúng và không chứng minh gì.
        $response = $this->dispatchHome(['cinema_session' => self::PREFIX . 'khong-ton-tai']);

        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('Phim Public', $response->getBody());

        $this->assertSame(
            0,
            $this->pdo->sessionQueryCount,
            'GET / KHÔNG được query bảng user_sessions (public, không load session)'
        );
        $this->assertArrayNotHasKey(
            'Set-Cookie',
            $response->getHeaders(),
            'GET / KHÔNG được set cookie session'
        );
        $this->assertSame(
            $sessionsBefore,
            $this->countSessions(),
            'GET / KHÔNG được tạo row session mới'
        );
    }

    public function testGetHealthKeepsWorkingWithoutSessionNorCookie(): void
    {
        $response = $this->dispatch('GET', '/health');

        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('OK', $response->getBody());
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
    }

    // ==============================================================
    // Helper
    // ==============================================================

    private function homeBody(array $cookies = []): string
    {
        $response = $this->dispatchHome($cookies);
        $this->assertSame(200, $response->getStatus());
        return $response->getBody();
    }

    private function dispatchHome(array $cookies = []): Response
    {
        return $this->dispatch('GET', '/', [], $cookies);
    }

    /** Dispatch `GET /movies?slug=...` qua Router + `routes/web.php` thật. */
    private function dispatchDetail(string $slug, array $cookies = []): Response
    {
        return $this->dispatch('GET', '/movies', ['slug' => $slug], $cookies);
    }

    /** Dispatch qua Router thật + `routes/web.php` thật. */
    private function dispatch(string $method, string $path, array $query = [], array $cookies = []): Response
    {
        $context = new AppContext(
            [
                'app_env'  => 'development',
                'timezone' => 'UTC',
                'session'  => [
                    'cookie_name'               => 'cinema_session',
                    'ttl_guest_idle_seconds'    => 86400,
                    'ttl_auth_idle_seconds'     => 86400,
                    'ttl_auth_absolute_seconds' => 604800,
                ],
                'csrf'      => [
                    'field_name'  => '_csrf_token',
                    'header_name' => 'X-CSRF-Token',
                    'payload_key' => 'csrf',
                ],
                'rate_limit' => [
                    'login'    => ['window_seconds' => 900, 'per_session' => 10, 'per_ip' => 50, 'per_email_ip' => 5],
                    'register' => ['window_seconds' => 900, 'per_session' => 5, 'per_ip' => 20, 'per_email_ip' => 3],
                ],
            ],
            new Database(null, $this->pdo)
        );

        $router = new Router();
        $register = require dirname(__DIR__, 3) . '/routes/web.php';
        $register($router, $context);

        $result = $router->dispatch(Request::forTest($method, $path, $query, [], [], $cookies));

        return $result instanceof Response
            ? $context->attachSessionCookie($result)
            : Response::ok(is_string($result) ? $result : '');
    }

    private function countSessions(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn();
    }

    private function createCinema(): int
    {
        // Hậu tố ngẫu nhiên: tránh đụng `uq_cinemas_code` nếu lần chạy trước
        // bị bỏ dở và còn sót dòng.
        $code = 'HOMETEST-' . bin2hex(random_bytes(4));
        $stmt = $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([$code, 'Home Test Cinema', 'Test', 'Asia/Ho_Chi_Minh']);
        return (int) $this->pdo->lastInsertId();
    }

    private function createRoom(): int
    {
        $code = 'HT' . bin2hex(random_bytes(4));
        $stmt = $this->pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version,
                                is_active, created_at, updated_at)
             VALUES (?, ?, ?, 1, 1, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([$this->cinemaId, $code, 'Home Test Room']);
        return (int) $this->pdo->lastInsertId();
    }

    private function createMovie(
        string $slug,
        string $title,
        string $status,
        int $durationMinutes,
        ?string $ageRating
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, age_rating, status,
                                 created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([$slug, $title, $durationMinutes, $ageRating, $status]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Suất chiếu hợp lệ so với "bây giờ": đã mở bán, chưa đóng bán, chưa
     * bắt đầu. Dùng `UTC_TIMESTAMP(6)` để bám đúng thời điểm của DB.
     */
    private function createOpenShowtime(string $movieSlug): int
    {
        $movieId = (int) $this->pdo->query(
            'SELECT id FROM movies WHERE slug = ' . $this->pdo->quote($movieSlug)
        )->fetchColumn();
        $this->assertGreaterThan(0, $movieId, "Không tìm thấy phim fixture {$movieSlug}");

        $stmt = $this->pdo->prepare(
            "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, status, created_at, updated_at)
             VALUES (?, ?,
                     UTC_TIMESTAMP(6) + INTERVAL 2 HOUR,
                     UTC_TIMESTAMP(6) + INTERVAL 3 HOUR,
                     UTC_TIMESTAMP(6) + INTERVAL 3 HOUR + INTERVAL 30 MINUTE,
                     UTC_TIMESTAMP(6) - INTERVAL 1 HOUR,
                     UTC_TIMESTAMP(6) + INTERVAL 1 HOUR,
                     ?, 100, 'open', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        );
        $stmt->execute([$movieId, $this->roomId, $movieSlug]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Suất chiếu với cửa sổ bán tương đối so với "bây giờ" của DB
     * (ví dụ '+1 hour'), dùng khi cần suất chưa mở bán hoặc đã đóng bán.
     */
    private function createCustomShowtime(
        string $movieSlug,
        string $status,
        string $salesOpenOffset,
        string $salesCloseOffset,
        string $startsOffset
    ): int {
        $movieId = (int) $this->pdo->query(
            'SELECT id FROM movies WHERE slug = ' . $this->pdo->quote($movieSlug)
        )->fetchColumn();
        $this->assertGreaterThan(0, $movieId, "Không tìm thấy phim fixture {$movieSlug}");

        // Mốc thời gian tính sẵn ở PHP theo đồng hồ DB rồi bind tham số:
        // nội suy chuỗi vào `INTERVAL` sẽ sinh SQL sai khi offset có dấu `+`
        // (`INTERVAL +3 hours` không hợp lệ).
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $startsAt = $now->modify($startsOffset);
        $endsAt = $startsAt->modify('+2 hours');

        $stmt = $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 100, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([
            $movieId,
            $this->roomId,
            $this->sqlDate($startsAt),
            $this->sqlDate($endsAt),
            $this->sqlDate($endsAt->modify('+30 minutes')),
            $this->sqlDate($now->modify($salesOpenOffset)),
            $this->sqlDate($now->modify($salesCloseOffset)),
            $movieSlug,
            $status,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function sqlDate(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.u');
    }
}

/**
 * PDO đếm số câu chạm bảng `user_sessions` — để chứng minh GET / KHÔNG
 * load session (chỉ đếm, KHÔNG chặn, KHÔNG DDL).
 */
final class SessionCountingPdo extends PDO
{
    public int $sessionQueryCount = 0;

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if (str_contains($query, 'user_sessions')) {
            $this->sessionQueryCount++;
        }
        return parent::prepare($query, $options);
    }
}
