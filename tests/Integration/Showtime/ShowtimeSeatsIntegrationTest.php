<?php

declare(strict_types=1);

namespace App\Tests\Integration\Showtime;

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
 * Integration test sơ đồ ghế (Task 4.3 phần consumer) — MySQL thật.
 *
 * @group integration
 *
 * Seam: `Router::dispatch()` với đúng closure của production (`routes/web.php`)
 * → ShowtimeController → Showtime/ShowtimeSeat → View → Response. Quan sát qua
 * HTTP-ish contract (status + body + header), KHÔNG assert SQL nội bộ.
 *
 * Quy tắc:
 * - Chỉ dùng `cinema_booking_test` (guard trước mọi DML).
 * - Fixture do chính test tạo trong transaction, ROLLBACK ở tearDown — kể cả
 *   khi setUp lỗi. KHÔNG đụng dữ liệu lịch sử (assertion chỉ xét dòng có
 *   tiền tố 'seattest-').
 * - Cột `version`/`layout_version` của schema thật được để mặc định.
 */
final class ShowtimeSeatsIntegrationTest extends TestCase
{
    private const PREFIX = 'seattest-';

    private PDO $pdo;
    private int $cinemaId;
    private int $roomId;
    private int $movieId;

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
            $this->movieId = $this->createMovie('published');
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
    // Trang sơ đồ ghế
    // ==============================================================

    public function testSeatsPageRendersSeatMapFromRealInventory(): void
    {
        $showtimeId = $this->createBookableShowtime();
        $this->createSeat($showtimeId, 'A1', 'A', 1, 'Standard', 75000, 'available');
        $this->createSeat($showtimeId, 'A3', 'A', 3, 'Standard', 75000, 'sold');
        $this->createSeat($showtimeId, 'B1', 'B', 1, 'VIP', 120000, 'held');

        $response = $this->dispatch('GET', '/showtimes/seats', ['showtime_id' => (string) $showtimeId]);

        $this->assertSame(200, $response->getStatus());
        $body = $response->getBody();
        $this->assertStringContainsString('A1', $body);
        $this->assertStringContainsString('A3', $body);
        $this->assertStringContainsString('B1', $body);
        $this->assertStringContainsString('VIP', $body);
        $this->assertStringContainsString('75.000', $body);
        $this->assertStringContainsString('120.000', $body);
        // Lỗ hổng cột 2 phải được giữ: không có button nào đặt ở cột 2.
        $this->assertStringNotContainsString('grid-column: 2;', $body);
    }

    /** Khung giữ ghế cho seat-map.js; trang vẫn công khai, không phát cookie. */
    public function testSeatsPageRendersHoldPanel(): void
    {
        $showtimeId = $this->createBookableShowtime();
        $this->createSeat($showtimeId, 'A1', 'A', 1, 'Standard', 75000, 'available');

        $response = $this->dispatch('GET', '/showtimes/seats', ['showtime_id' => (string) $showtimeId]);

        $body = $response->getBody();
        $this->assertStringContainsString('id="hold-panel"', $body);
        $this->assertStringContainsString('data-hold-api="/api/holds"', $body);
        $this->assertStringContainsString('data-showtime-id="' . $showtimeId . '"', $body);
        $this->assertMatchesRegularExpression('/<button[^>]*id="hold-submit"[^>]*>/', $body);
        $this->assertMatchesRegularExpression('/<button[^>]*id="hold-release"[^>]*hidden>/', $body);
        $this->assertMatchesRegularExpression('/<p[^>]*id="hold-countdown"[^>]*hidden>/', $body);
        $this->assertStringNotContainsString('Bước giữ ghế chưa có', $body);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        // Phần tử ẩn/hiện bằng `hidden` không được mang class display của Bootstrap (đè `[hidden]`).
        preg_match_all('/<[a-z][^>]*\shidden(?:\s[^>]*)?>/i', $body, $tags);
        $this->assertNotEmpty($tags[0]);
        foreach ($tags[0] as $tag) {
            $this->assertDoesNotMatchRegularExpression('/\bclass="[^"]*\bd-(?:[a-z]+-)?(?:block|inline|flex|grid|table)/', $tag);
        }
    }

    public function testSeatsPageShowsEmptyStateWhenShowtimeHasNoInventory(): void
    {
        $showtimeId = $this->createBookableShowtime();
        // Suất hợp lệ nhưng KHÔNG có showtime_seats ⇒ 200 + empty state.

        $response = $this->dispatch('GET', '/showtimes/seats', ['showtime_id' => (string) $showtimeId]);

        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('Chưa có dữ liệu ghế cho suất này', $response->getBody());
        $this->assertStringNotContainsString('hết ghế', $response->getBody());
    }

    public function testSeatsPageReturns404WhenShowtimeIsNotBookable(): void
    {
        $closedAt = $this->createShowtime('open', -7200, -3600, 7200);

        $this->assertSame(
            404,
            $this->dispatch('GET', '/showtimes/seats', ['showtime_id' => (string) $closedAt])->getStatus()
        );
    }

    public function testSeatsPageReturns404WhenMovieIsNotPublished(): void
    {
        $draftMovie = $this->createMovie('draft');
        $showtimeId = $this->createBookableShowtime($draftMovie);

        $this->assertSame(
            404,
            $this->dispatch('GET', '/showtimes/seats', ['showtime_id' => (string) $showtimeId])->getStatus()
        );
    }

    /**
     * @dataProvider invalidIdProvider
     * @param array<string,mixed> $query
     */
    public function testSeatsPageReturns404ForInvalidId(array $query): void
    {
        $this->assertSame(404, $this->dispatch('GET', '/showtimes/seats', $query)->getStatus());
    }

    /**
     * @dataProvider invalidIdProvider
     * @param array<string,mixed> $query
     */
    public function testSeatsApiReturnsJson400ForInvalidId(array $query): void
    {
        $response = $this->dispatch('GET', '/api/showtime-seats', $query);

        $this->assertSame(400, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type']);
        $this->assertSame(
            ['ok' => false, 'error' => 'invalid_request'],
            json_decode($response->getBody(), true)
        );
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidIdProvider(): array
    {
        return [
            'thiếu'        => [[]],
            'rỗng'         => [['showtime_id' => '']],
            'mảng'         => [['showtime_id' => ['1']]],
            'thập phân'    => [['showtime_id' => '1.5']],
            'khoa học'      => [['showtime_id' => '1e3']],
            'âm'           => [['showtime_id' => '-1']],
            'vượt int64'   => [['showtime_id' => '99999999999999999999']],
        ];
    }

    public function testSeatsApiRejectsOverflowIdWithoutRunningOutOfRangeQuery(): void
    {
        // Giá trị vượt PHP_INT_MAX khi ép kiểu sẽ thành PHP_INT_MAX ⇒ nếu không
        // chặn trước, truy vấn sẽ âm thầm hỏi một suất KHÁC ⇒ có thể trả 200
        // cho id mà người dùng không hề gõ. Test chốt đúng điều đó.
        $response = $this->dispatch('GET', '/api/showtime-seats', [
            'showtime_id' => '9223372036854775807',
        ]);

        $this->assertSame(404, $response->getStatus());
        $this->assertSame(
            ['ok' => false, 'error' => 'showtime_unavailable'],
            json_decode($response->getBody(), true),
            'ID không tồn tại trong DB thật ⇒ 404, không phải 400'
        );
    }

    // ==============================================================
    // API
    // ==============================================================

    public function testSeatsApiReturnsAllFiveStatusesFromDatabase(): void
    {
        $showtimeId = $this->createBookableShowtime();
        $this->createSeat($showtimeId, 'S1', 'A', 1, 'Standard', 75000, 'available');
        $this->createSeat($showtimeId, 'S2', 'A', 2, 'Standard', 75000, 'held');
        $this->createSeat($showtimeId, 'S3', 'A', 3, 'Standard', 75000, 'pending_payment');
        $this->createSeat($showtimeId, 'S4', 'A', 4, 'Standard', 75000, 'sold');
        $this->createSeat($showtimeId, 'S5', 'A', 5, 'Standard', 75000, 'blocked');

        $response = $this->dispatch('GET', '/api/showtime-seats', ['showtime_id' => (string) $showtimeId]);

        $this->assertSame(200, $response->getStatus());
        $payload = json_decode($response->getBody(), true);

        $this->assertTrue($payload['ok']);
        $this->assertSame((int) $showtimeId, $payload['showtime_id']);
        $this->assertCount(5, $payload['seats']);

        $selectable = array_column($payload['seats'], 'selectable', 'code');
        $this->assertTrue($selectable['S1'], 'Chỉ available được chọn');
        $this->assertFalse($selectable['S2']);
        $this->assertFalse($selectable['S3']);
        $this->assertFalse($selectable['S4']);
        $this->assertFalse($selectable['S5']);

        $labels = array_column($payload['seats'], 'status_label', 'code');
        $this->assertSame('Trống', $labels['S1']);
        $this->assertNotSame('', $labels['S4'], 'Mọi status phải có nhãn bằng chữ');
    }

    public function testSeatsApiKeepsStructureAndOwnershipHiddenForHeldSeat(): void
    {
        $showtimeId = $this->createBookableShowtime();
        // `sold` + booking_id thật để chứng minh JSON KHÔNG lộ ownership.
        // Fixture tự tạo booking hợp lệ (id ghi ra ngoài không kiểm soát được).
        $this->createSeat($showtimeId, 'H1', 'A', 1, 'Standard', 75000, 'sold');
        $bookingId = (int) $this->pdo->query(
            'SELECT booking_id FROM showtime_seats WHERE showtime_id = ' . $showtimeId . ' AND seat_code_snapshot = \'H1\''
        )->fetchColumn();

        $response = $this->dispatch('GET', '/api/showtime-seats', ['showtime_id' => (string) $showtimeId]);
        $payload = json_decode($response->getBody(), true);

        $this->assertSame(
            ['seat_id', 'code', 'row_label', 'col_index', 'row_index', 'seat_type', 'price_vnd', 'status', 'status_label', 'selectable'],
            array_keys($payload['seats'][0])
        );
        $body = $response->getBody();
        $this->assertStringNotContainsString('hold_id', $body);
        $this->assertStringNotContainsString('booking_id', $body);
        $this->assertStringNotContainsString((string) $bookingId, $body);
        $this->assertFalse($payload['seats'][0]['selectable']);
    }

    public function testSeatsApiReturnsEmptySeatListWithSameStructure(): void
    {
        $showtimeId = $this->createBookableShowtime();

        $response = $this->dispatch('GET', '/api/showtime-seats', ['showtime_id' => (string) $showtimeId]);

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(
            ['ok' => true, 'showtime_id' => (int) $showtimeId, 'seats' => []],
            json_decode($response->getBody(), true)
        );
    }

    /**
     * Hợp đồng đổi ở Task 7 (HoldService): ghế held/pending_payment đã quá hạn hiển thị
     * "Trống" theo hiệu lực, dù chưa có request ghi nào thu hồi; GET không được ghi DB.
     * Trước Task 7 ca này khóa ghế vì chưa có cơ chế thu hồi.
     */
    public function testExpiredHeldSeatShowsAvailableWithoutMutation(): void
    {
        $showtimeId = $this->createBookableShowtime();
        $this->createSeat($showtimeId, 'E1', 'A', 1, 'Standard', 75000, 'held', expiresAt: '2000-01-01 00:00:00.000000');
        $this->createSeat($showtimeId, 'E2', 'A', 2, 'Standard', 75000, 'pending_payment', expiresAt: '2000-01-01 00:00:00.000000');
        $this->createSeat($showtimeId, 'E3', 'A', 3, 'Standard', 75000, 'held');
        $before = $this->seatStatuses($showtimeId);

        $payload = json_decode(
            $this->dispatch('GET', '/api/showtime-seats', ['showtime_id' => (string) $showtimeId])->getBody(),
            true
        );
        $byCode = array_column($payload['seats'], null, 'code');

        foreach (['E1', 'E2'] as $code) {
            $this->assertSame('available', $byCode[$code]['status'], $code);
            $this->assertSame('Trống', $byCode[$code]['status_label'], $code);
            $this->assertTrue($byCode[$code]['selectable'], $code);
        }
        $this->assertSame('held', $byCode['E3']['status'], 'Hold còn hạn vẫn khóa.');
        $this->assertFalse($byCode['E3']['selectable']);
        $this->assertArrayNotHasKey('expires_at', $byCode['E1'], 'Không lộ hạn giữ của người khác.');
        $this->assertSame($before, $this->seatStatuses($showtimeId), 'GET không ghi DB.');

        // Trang HTML dùng cùng quy tắc.
        $html = $this->dispatch('GET', '/showtimes/seats', ['showtime_id' => (string) $showtimeId])->getBody();
        $this->assertMatchesRegularExpression('/data-status="available"[^>]*aria-label="[^"]*ghế E1/u', $html);
    }

    /** @return array<int,string> seat_id => status trong DB */
    private function seatStatuses(int $showtimeId): array
    {
        $statement = $this->pdo->prepare('SELECT seat_id, status FROM showtime_seats WHERE showtime_id = ? ORDER BY seat_id');
        $statement->execute([$showtimeId]);
        return array_column($statement->fetchAll(\PDO::FETCH_ASSOC), 'status', 'seat_id');
    }

    // ==============================================================
    // row_index_snapshot trên MySQL thật
    // ==============================================================

    public function testSnapshotRowIndexOrdersRowsAgainstLabelOrderOnRealMysql(): void
    {
        $showtimeId = $this->createBookableShowtime();
        // Nhãn tự nhiên ra A, B, C — nhưng vị trí vật lý NGƯỢC lại (C, B, A).
        // Nếu consumer đọc sai kiểu (chuỗi thay vì int) hoặc bỏ qua CHECK
        // domain, ca này sẽ ra sai thứ tự.
        $this->createSeat($showtimeId, 'A1', 'A', 1, 'Standard', 75000, 'available', rowIndex: 3);
        $this->createSeat($showtimeId, 'B1', 'B', 1, 'Standard', 75000, 'available', rowIndex: 2);
        $this->createSeat($showtimeId, 'C1', 'C', 1, 'Standard', 75000, 'available', rowIndex: 1);

        $payload = json_decode(
            $this->dispatch('GET', '/api/showtime-seats', ['showtime_id' => (string) $showtimeId])->getBody(),
            true
        );

        $this->assertSame(['C', 'B', 'A'], array_column($payload['seats'], 'row_label'));
        $this->assertSame([1, 2, 3], array_column($payload['seats'], 'row_index'));
    }

    public function testLegacySeatWithNullRowIndexKeepsNullInJsonPayload(): void
    {
        $showtimeId = $this->createBookableShowtime();
        // Inventory CŨ: không có snapshot. Payload phải trả `null` thật (JSON
        // null), KHÔNG phải -1/0/"" — client cần phân biệt "chưa có snapshot".
        $this->createSeat($showtimeId, 'A1', 'A', 1, 'Standard', 75000, 'available');

        $body = $this->dispatch('GET', '/api/showtime-seats', ['showtime_id' => (string) $showtimeId])->getBody();
        $payload = json_decode($body, true);

        $this->assertArrayHasKey('row_index', $payload['seats'][0]);
        $this->assertNull($payload['seats'][0]['row_index']);
        $this->assertStringContainsString('"row_index":null', $body, 'JSON phải mang null, không phải 0/-1');
        // Hành vi cũ: sắp theo nhãn.
        $this->assertSame(['A'], array_column($payload['seats'], 'row_label'));
    }

    public function testMixedNullAndNonNullSnapshotFallsBackOnRealMysql(): void
    {
        $showtimeId = $this->createBookableShowtime();
        // Một ghế có snapshot, một ghế không ⇒ CẢ suất fallback về nhãn.
        $this->createSeat($showtimeId, 'A1', 'A', 1, 'Standard', 75000, 'available', rowIndex: 1);
        $this->createSeat($showtimeId, 'B1', 'B', 1, 'Standard', 75000, 'available', rowIndex: 9);

        $payload = json_decode(
            $this->dispatch('GET', '/api/showtime-seats', ['showtime_id' => (string) $showtimeId])->getBody(),
            true
        );

        $this->assertSame(['A', 'B'], array_column($payload['seats'], 'row_label'), 'Phải theo nhãn, không nhảy B lên trên');
    }

    public function testMysqlRejectsZeroRowIndexSnapshot(): void
    {
        $showtimeId = $this->createBookableShowtime();
        $this->createSeat($showtimeId, 'A1', 'A', 1, 'Standard', 75000, 'available');

        // CHECK phải chặn 0 ở TẦNG DB, không chỉ ở consumer.
        $this->expectException(\PDOException::class);
        $this->pdo->exec(
            'UPDATE showtime_seats SET row_index_snapshot = 0 WHERE showtime_id = '
            . (int) $showtimeId
        );
    }

    public function testMysqlRejectsNegativeRowIndexSnapshot(): void
    {
        $showtimeId = $this->createBookableShowtime();
        $this->createSeat($showtimeId, 'A1', 'A', 1, 'Standard', 75000, 'available');

        $this->expectException(\PDOException::class);
        $this->pdo->exec(
            'UPDATE showtime_seats SET row_index_snapshot = -1 WHERE showtime_id = '
            . (int) $showtimeId
        );
    }

    // ==============================================================
    // Public route: không session, không cookie
    // ==============================================================

    public function testGetSeatsPageDoesNotQuerySessionNorEmitCookie(): void
    {
        $showtimeId = $this->createBookableShowtime();
        $this->createSeat($showtimeId, 'A1', 'A', 1, 'Standard', 75000, 'available');

        $sessionsBefore = $this->countSessions();
        $this->pdo->sessionQueryCount = 0;

        // Gửi KÈM cookie: nếu route bị lỡ đưa vào `$identityPaths`, hook sẽ
        // load session và query `user_sessions`. Không có cookie thì assertion
        // "0 query" luôn đúng và không chứng minh được gì.
        $response = $this->dispatch(
            'GET',
            '/showtimes/seats',
            ['showtime_id' => (string) $showtimeId],
            ['cinema_session' => self::PREFIX . 'khong-ton-tai']
        );

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(
            0,
            $this->pdo->sessionQueryCount,
            'GET /showtimes/seats KHÔNG được query bảng user_sessions'
        );
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        $this->assertSame($sessionsBefore, $this->countSessions(), 'KHÔNG được tạo row session mới');
    }

    public function testGetSeatsApiDoesNotQuerySessionNorEmitCookie(): void
    {
        $showtimeId = $this->createBookableShowtime();
        $this->createSeat($showtimeId, 'A1', 'A', 1, 'Standard', 75000, 'available');

        $sessionsBefore = $this->countSessions();
        $this->pdo->sessionQueryCount = 0;

        $response = $this->dispatch(
            'GET',
            '/api/showtime-seats',
            ['showtime_id' => (string) $showtimeId],
            ['cinema_session' => self::PREFIX . 'khong-ton-tai']
        );

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(0, $this->pdo->sessionQueryCount);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        $this->assertSame($sessionsBefore, $this->countSessions());
    }

    // ==============================================================
    // Link từ lịch chiếu phim
    // ==============================================================

    public function testMovieDetailPageLinksToSeatMapForBookableShowtime(): void
    {
        $slug = self::PREFIX . 'link';
        $movieId = $this->createMovie('published', $slug);
        $showtimeId = $this->createBookableShowtime($movieId);

        $body = $this->dispatch('GET', '/movies', ['slug' => $slug])->getBody();

        $this->assertStringContainsString(
            'href="/showtimes/seats?showtime_id=' . $showtimeId . '"',
            $body,
            'Lịch chiếu phải link tới trang sơ đồ ghế đã tồn tại'
        );
    }

    // ==============================================================
    // Helper
    // ==============================================================

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $cookies
     */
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
        $stmt = $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([
            'SEATTEST-' . bin2hex(random_bytes(4)),
            'Seat Test Cinema',
            'Test',
            'Asia/Ho_Chi_Minh',
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createRoom(): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version,
                                is_active, created_at, updated_at)
             VALUES (?, ?, ?, 6, 6, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([
            $this->cinemaId,
            'ST' . bin2hex(random_bytes(4)),
            'Seat Test Room',
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createMovie(string $status, ?string $slug = null): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status, created_at, updated_at)
             VALUES (?, ?, 100, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([$slug ?? (self::PREFIX . 'movie-' . bin2hex(random_bytes(4))), 'Phim Seat Test', $status]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createBookableShowtime(?int $movieId = null): int
    {
        return $this->createShowtime('open', -3600, 3600, 7200, $movieId ?? $this->movieId);
    }

    private function createShowtime(
        string $status,
        int $salesOpenOffset,
        int $salesCloseOffset,
        int $startsOffset,
        ?int $movieId = null
    ): int {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $startsAt = $now->modify(sprintf('%+d seconds', $startsOffset));
        $endsAt = $startsAt->modify('+2 hours');

        $stmt = $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 100, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([
            $movieId ?? $this->movieId,
            $this->roomId,
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($endsAt->modify('+30 minutes')),
            $this->at($now->modify(sprintf('%+d seconds', $salesOpenOffset))),
            $this->at($now->modify(sprintf('%+d seconds', $salesCloseOffset))),
            'Phim Seat Test',
            $status,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param string $seatTypeLabel nhãn hiển thị ghi vào `seat_type_snapshot`
     *                             (ví dụ 'Standard', 'VIP')
     */
    private function createSeat(
        int $showtimeId,
        string $code,
        string $rowLabel,
        int $colIndex,
        string $seatTypeLabel,
        int $price,
        string $status,
        ?int $holdId = null,
        ?int $bookingId = null,
        ?string $expiresAt = null,
        ?int $rowIndex = null
    ): int {
        $seatId = $this->createPhysicalSeat($code, $rowLabel, $colIndex, $seatTypeLabel);
        $seatTypeCode = $this->seatTypeCode($seatTypeLabel);

        // Schema có CHECK bắt buộc quan hệ null theo status
        // (ck_showtime_seats_{available,blocked,held,pending,sold}_nulls): held cần
        // hold_id + expires_at, pending_payment cần cả booking_id, sold cần
        // booking_id và expires_at NULL, available/blocked phải trống hết.
        //
        // FK đợt 3 (`fk_showtime_seats_hold` / `_booking`) bắt `hold_id`/`booking_id`
        // trỏ dòng thật, nên phải tạo `seat_holds`/`bookings` thật chứ không
        // dùng id bịa. Fixture tự tạo, vẫn ROLLBACK cùng transaction.
        if ($status === 'held') {
            $expiresAt ??= '2099-01-01 00:00:00.000000';
            $holdId ??= $this->createSeatHold($showtimeId, $expiresAt);
            $bookingId = null;
        } elseif ($status === 'pending_payment') {
            $expiresAt ??= '2099-01-01 00:00:00.000000';
            $holdId ??= $this->createSeatHold($showtimeId, $expiresAt);
            $bookingId ??= $this->createBooking($showtimeId, $holdId, 'pending_payment', $expiresAt);
        } elseif ($status === 'sold') {
            $expiresAt = null;
            // CHECK showtime_seats chỉ đòi `booking_id` khác NULL cho `sold`.
            // Booking để `pending_payment` để khỏi cần payment_transaction thật
            // (CHECK ck_bookings_confirmed_payment_required) — batch này không
            // kiểm thử vòng đời booking, chỉ kiểm tra trạng thái ghế.
            $bookingId ??= $this->createBooking($showtimeId, null, 'pending_payment', '2099-01-01 00:00:00.000000');
        } elseif ($status === 'available' || $status === 'blocked') {
            $holdId = null;
            $bookingId = null;
            $expiresAt = null;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id,
                    seat_code_snapshot, row_label_snapshot, col_index_snapshot,
                    row_index_snapshot, seat_type_snapshot, price_vnd, status, hold_id, booking_id,
                    expires_at, version, created_at, updated_at)
             VALUES (?, ?, ?, (SELECT id FROM seat_types WHERE code = ? LIMIT 1),
                     ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        // Mặc định NULL = suất cũ không có snapshot vị trí (hành vi cũ). Ca nào
        // truyền `$rowIndex` thì mô phỏng inventory ĐÃ publish sau migration
        // 2026_10_23_006, nên snapshot có giá trị thật.
        $stmt->execute([
            $showtimeId,
            $seatId,
            $this->roomId,
            $seatTypeCode,
            $code,
            $rowLabel,
            $colIndex,
            $rowIndex,
            // `seat_type_snapshot` là chuỗi hiển thị tự do, khác `seat_types.code`.
            $seatTypeLabel,
            $price,
            $status,
            $holdId,
            $bookingId,
            $expiresAt,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** Tạo ghế vật lý vì `showtime_seats` có FK `RESTRICT` sang `seats`. */
    private function createPhysicalSeat(
        string $code,
        string $rowLabel,
        int $colIndex,
        string $seatTypeLabel
    ): int {
        $rowIndex = (int) (preg_match('/^\d+$/', $rowLabel) === 1 ? $rowLabel : (ord($rowLabel[0]) - 64));

        $stmt = $this->pdo->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index,
                                is_active, created_at, updated_at)
             VALUES (?, (SELECT id FROM seat_types WHERE code = ? LIMIT 1), ?, ?, ?, ?, 1,
                     UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([
            $this->roomId,
            $this->seatTypeCode($seatTypeLabel),
            $code,
            $rowLabel,
            $rowIndex,
            $colIndex,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * `seat_types.code` trong DB seed là ký tự viết thường (`standard`, `vip`)
     * còn nhãn hiển thị là `Standard`/`VIP`. Tự suy ra để fixture không phụ
     * thuộc seed có sẵn: tạo loại ghế nếu chưa có, rồi trả `code`.
     */
    private function seatTypeCode(string $seatTypeLabel): string
    {
        $code = strtolower($seatTypeLabel);
        if (preg_match('/^[a-z0-9_]{1,32}$/', $code) !== 1) {
            $code = 'seat-' . bin2hex(random_bytes(4));
        }

        $this->pdo->prepare(
            'INSERT INTO seat_types (code, name, is_active, created_at, updated_at)
             VALUES (?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE name = VALUES(name)'
        )->execute([$code, $seatTypeLabel]);

        return $code;
    }

    /** Tạo `seat_holds` thật vì `showtime_seats.hold_id` có FK RESTRICT sang đây. */
    private function createSeatHold(int $showtimeId, string $expiresAt): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO seat_holds (public_code, showtime_id, status, expires_at,
                                     hard_expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([
            self::PREFIX . 'hold-' . bin2hex(random_bytes(6)),
            $showtimeId,
            'active',
            $expiresAt,
            // CHECK expires_at <= hard_expires_at
            '2099-01-02 00:00:00.000000',
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** Tạo `bookings` thật vì `showtime_seats.booking_id` có FK RESTRICT sang đây. */
    private function createBooking(int $showtimeId, ?int $holdId, string $status, string $expiresAt): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO bookings (public_code, showtime_id, hold_id, customer_name,
                                   customer_email, subtotal_vnd, total_vnd, status,
                                   expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 75000, 75000, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([
            self::PREFIX . 'booking-' . bin2hex(random_bytes(6)),
            $showtimeId,
            $holdId,
            'Khách Hàng Test',
            'khachhang' . bin2hex(random_bytes(4)) . '@example.com',
            $status,
            $expiresAt,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.u');
    }
}

/**
 * PDO đếm số câu chạm bảng `user_sessions` — để chứng minh route public KHÔNG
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