<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use App\Tests\Support\DispatchesHttp;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Integration test khung trang `/checkout` (Task 8.3, M1c) — MySQL thật.
 *
 * @group integration
 *
 * Seam: kernel Laravel thật → `Booking\CheckoutController` → `PublicCatalogService::bookableShowtime`
 * → Blade `booking.checkout` → Response.
 * Trang KHÔNG đọc ghế/hold/booking (JS tự tải qua API đã có) nên fixture chỉ
 * cần cinema/room/movie/showtime — khuôn rút gọn từ `ShowtimeSeatsIntegrationTest`.
 *
 * Quy tắc: chỉ dùng `cinema_booking_test` (guard trước mọi DML); fixture trong
 * transaction, ROLLBACK ở tearDown kể cả khi setUp lỗi.
 */
final class CheckoutPageTest extends TestCase
{
    use DispatchesHttp;

    private const PREFIX = 'checkouttest-';

    private PDO $pdo;
    private int $cinemaId;
    private int $roomId;
    private int $movieId;
    private array $paymentConfig = ['enabled_providers' => ['fake'], 'fake' => ['secret' => 'page-test']];

    public function testCheckoutProvidesOnlyImplementedEnabledProviders(): void
    {
        $id = $this->createBookableShowtime();
        $offered = [
            'fake' => ['code' => 'fake', 'label' => 'Thanh toán giả lập (dev/test)'],
            'vnpay' => [
                'code' => 'vnpay', 'label' => 'VNPay (sandbox)',
                'redirect_prefix' => 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html',
            ],
        ];
        foreach ([['fake', 'vnpay', 'momo'], ['vnpay', 'momo'], ['momo'], []] as $enabled) {
            $this->paymentConfig['enabled_providers'] = $enabled;
            $html = $this->dispatch('GET', '/checkout', ['showtime_id' => (string) $id])->getBody();
            $this->assertSame(1, preg_match('/data-payment-providers="([^"]*)"/', $html, $match));
            $providers = json_decode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(array_values(array_intersect_key($offered, array_flip($enabled))), $providers);
            $this->assertStringNotContainsString('page-vnpay-secret', $html);
            $this->assertStringContainsString('id="checkout-pay" hidden', $html);
        }
    }

    /** Khách phải thấy cảnh báo tiền thật trước khi chọn payOS (Q22). */
    public function testPayosCarriesTheRealMoneyNotice(): void
    {
        $id = $this->createBookableShowtime();
        $this->paymentConfig['enabled_providers'] = ['payos'];
        $html = $this->dispatch('GET', '/checkout', ['showtime_id' => (string) $id])->getBody();
        $this->assertSame(1, preg_match('/data-payment-providers="([^"]*)"/', $html, $match));
        $providers = json_decode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['payos'], array_column($providers, 'code'));
        $this->assertStringContainsString('tiền thật', $providers[0]['notice']);
        foreach (['page-client', 'page-api-key', 'page-checksum-key'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }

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

    public function testValidShowtimeRendersCheckoutShell(): void
    {
        $showtimeId = $this->createBookableShowtime();

        $response = $this->dispatch('GET', '/checkout', ['showtime_id' => (string) $showtimeId]);

        $this->assertSame(200, $response->getStatus());
        $body = $response->getBody();
        $this->assertStringContainsString('data-showtime-id="' . $showtimeId . '"', $body);
        $this->assertStringContainsString('data-bookings-api="/api/bookings"', $body);
        $this->assertStringContainsString('data-holds-api="/api/holds"', $body);
        $this->assertStringContainsString('data-concessions-api="/api/concessions"', $body);
        $this->assertStringContainsString('Phim Checkout Test', $body);
        $this->assertStringContainsString('id="contact-name"', $body);
        $this->assertStringContainsString('id="contact-email"', $body);
        $this->assertStringContainsString('id="contact-phone"', $body);
        $this->assertStringContainsString('id="checkout-submit"', $body);
        $this->assertStringContainsString('id="checkout-cancel"', $body);
        $this->assertStringContainsString('/assets/js/checkout.js', $body);
        $this->assertStringNotContainsString('<?php', $body, 'View phải render sạch, không lộ mã PHP chưa parse');
    }

    public function testHeadAndValidVisitorCookieRenderLikeGet(): void
    {
        $query = ['showtime_id' => (string) $this->createBookableShowtime()];
        $guest = $this->guestCookie($this->pdo);
        $sessions = $this->countSessions();

        foreach (['GET', 'HEAD'] as $method) {
            $this->assertSame(200, $this->dispatch($method, '/checkout', $query)->getStatus());
            $this->assertHeadHasNoBody($method);
            $this->assertNull($this->visitorIdFromCookie((string) $this->lastKernelSessionCookie()));

            $this->pdo->sessionQueryCount = 0;
            $response = $this->dispatch($method, '/checkout', $query, ['cinema_session' => $guest['cookie']]);

            $this->assertSame(200, $response->getStatus());
            $this->assertHeadHasNoBody($method);
            $this->assertGreaterThan(0, $this->pdo->sessionQueryCount, 'Visitor của cookie phải được đọc.');
            $this->assertSame(
                $guest['visitorId'],
                $this->visitorIdFromCookie((string) $this->lastKernelSessionCookie())
            );
        }
        $this->assertSame($sessions, $this->countSessions(), 'Không được tạo visitor mới.');
    }

    /** Suất đang bán thật nên 404 chỉ đến từ path không đúng nguyên văn, không phải từ suất. */
    public function testInexactPathIs404(): void
    {
        $query = ['showtime_id' => (string) $this->createBookableShowtime()];
        $this->assertSame(200, $this->dispatch('GET', '/checkout', $query)->getStatus());

        foreach (['/checkout/', '/%63heckout'] as $path) {
            $response = $this->dispatch('GET', $path, $query);

            $this->assertSame(404, $response->getStatus(), $path);
            $this->assertStringContainsStringIgnoringCase(
                'text/html',
                (string) $this->legacyLastKernelResponse->headers->get('Content-Type'),
                $path
            );
            $this->assertStringContainsString('404', $response->getBody(), $path);
            $this->assertStringNotContainsString('data-showtime-id', $response->getBody(), $path);
        }
    }

    public function testInvalidPaymentConfigIs503(): void
    {
        $query = ['showtime_id' => (string) $this->createBookableShowtime()];
        $log = (string) tempnam(sys_get_temp_dir(), 'checkout-config-');
        $previous = ini_set('error_log', $log);
        try {
            // Production không được bật provider fake: registry ném lỗi cấu hình.
            $response = $this->withLegacyEnv(
                ['CINEMA_APP_ENV' => 'production'],
                fn (): Response => $this->dispatch('GET', '/checkout', $query)
            );
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertSame(503, $response->getStatus());
        $this->assertStringNotContainsString('data-showtime-id', $response->getBody());
        $this->assertStringContainsString('[checkout.page]', $logged);
        $this->assertStringNotContainsString('page-test', $logged);
    }

    public function testMissingShowtimeIdIs404(): void
    {
        $this->assertSame(404, $this->dispatch('GET', '/checkout')->getStatus());
    }

    /** @dataProvider invalidIdProvider */
    public function testInvalidShowtimeIdIs404(string $raw): void
    {
        $this->assertSame(404, $this->dispatch('GET', '/checkout', ['showtime_id' => $raw])->getStatus());
    }

    /** @return array<string,array{0:string}> */
    public static function invalidIdProvider(): array
    {
        return [
            'rỗng'       => [''],
            'thập phân'  => ['1.5'],
            'khoa học'   => ['1e3'],
            'âm'         => ['-1'],
            'vượt int64' => ['99999999999999999999'],
        ];
    }

    public function testShowtimeNotOnSaleIs404(): void
    {
        // Suất đã đóng bán (sales_close_at trong quá khứ).
        $closedId = $this->createShowtime('open', -7200, -3600, 7200);

        $this->assertSame(404, $this->dispatch('GET', '/checkout', ['showtime_id' => (string) $closedId])->getStatus());
    }

    public function testUnknownShowtimeIdIs404(): void
    {
        $response = $this->dispatch('GET', '/checkout', ['showtime_id' => '9223372036854775807']);

        $this->assertSame(404, $response->getStatus());
    }

    public function testPageOnlySelectsSessionAndDoesNotSetCookie(): void
    {
        $showtimeId = $this->createBookableShowtime();
        $sessionsBefore = $this->countSessions();
        $this->pdo->sessionQueryCount = 0;

        // Trang checkout chỉ đọc session từ cookie để hiển thị menu.
        $response = $this->dispatch(
            'GET',
            '/checkout',
            ['showtime_id' => (string) $showtimeId],
            ['cinema_session' => self::PREFIX . 'khong-ton-tai']
        );

        $this->assertSame(200, $response->getStatus());
        // P4: cookie lạ không giải mã được ⇒ phiên Laravel mới, không có visitor nên không đọc user_sessions.
        $this->assertSame(0, $this->pdo->sessionQueryCount);
        $this->assertSame(0, $this->pdo->sessionNonSelectCount);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        $kernelCookie = $this->lastKernelSessionCookie();
        $this->assertNotNull($kernelCookie, 'Laravel vẫn lưu phiên và phát cookie (Q-P4-5).');
        $this->assertNull($this->visitorIdFromCookie($kernelCookie), 'Cookie lạ không được gắn visitor.');
        $this->assertSame($sessionsBefore, $this->countSessions(), 'KHÔNG được tạo row session mới');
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
        return $this->withLegacyEnv([
            'CINEMA_PAYMENT_PROVIDERS' => implode(',', $this->paymentConfig['enabled_providers']),
            'CINEMA_PAYMENT_FAKE_SECRET' => $this->paymentConfig['fake']['secret'],
            'CINEMA_VNPAY_TMN_CODE' => 'TESTTMN1',
            'CINEMA_VNPAY_HASH_SECRET' => 'page-vnpay-secret',
            'CINEMA_PAYOS_CLIENT_ID' => 'page-client',
            'CINEMA_PAYOS_API_KEY' => 'page-api-key',
            'CINEMA_PAYOS_CHECKSUM_KEY' => 'page-checksum-key',
        ], fn (): Response => $this->dispatchLegacy(Request::forTest($method, $path, $query, [], [], $cookies), $this->pdo));
    }

    private function assertHeadHasNoBody(string $method): void
    {
        if ($method === 'HEAD') {
            $this->assertSame('', (string) $this->legacyLastKernelResponse->getContent(), 'HEAD không có body.');
        }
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
            'CHKTEST-' . bin2hex(random_bytes(4)),
            'Checkout Test Cinema',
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
            'CK' . bin2hex(random_bytes(4)),
            'Checkout Test Room',
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createMovie(string $status): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status, created_at, updated_at)
             VALUES (?, ?, 100, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([self::PREFIX . 'movie-' . bin2hex(random_bytes(4)), 'Phim Checkout Test', $status]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createBookableShowtime(): int
    {
        return $this->createShowtime('open', -3600, 3600, 7200);
    }

    private function createShowtime(
        string $status,
        int $salesOpenOffset,
        int $salesCloseOffset,
        int $startsOffset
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
            $this->movieId,
            $this->roomId,
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($endsAt->modify('+30 minutes')),
            $this->at($now->modify(sprintf('%+d seconds', $salesOpenOffset))),
            $this->at($now->modify(sprintf('%+d seconds', $salesCloseOffset))),
            'Phim Checkout Test',
            $status,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.u');
    }
}

/**
 * PDO đếm câu lệnh chạm bảng `user_sessions` để kiểm tra hợp đồng chỉ đọc.
 */
final class SessionCountingPdo extends PDO
{
    public int $sessionQueryCount = 0;
    public int $sessionNonSelectCount = 0;

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if (str_contains($query, 'user_sessions')) {
            $this->sessionQueryCount++;
            if (preg_match('/^\s*SELECT\b/i', $query) !== 1) {
                $this->sessionNonSelectCount++;
            }
        }
        return parent::prepare($query, $options);
    }
}
