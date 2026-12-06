<?php

declare(strict_types=1);

namespace App\Tests\Integration\GuestView;

use App\Tests\Support\TestDatabase as Database;
use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use App\Services\Payment\PaymentRecordQueries;
use App\Services\Ticket\TicketQrRenderer;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\DispatchesHttp;
use DOMDocument;
use DOMXPath;
use PDO;
use PHPUnit\Framework\TestCase;

/** @group integration */
final class GuestBookingViewRoutesTest extends TestCase
{
    use OutboxFixtureTrait;
    use DispatchesHttp;

    private const PAGE = '/bookings/view';
    private const API = '/api/bookings/view';
    private const TOKEN_LOOKUP = '/FROM booking_access_tokens/';

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownOutboxFixture('GuestBookingViewRoutesTest');
    }

    public function testPageCreatesGuestSessionAndEmbedsCsrf(): void
    {
        $before = $this->sessionCount();
        $page = $this->dispatch('GET', self::PAGE);
        $session = $this->trackPageSession($page);

        $this->assertSame(200, $page->getStatus());
        $this->assertPrivate($page, 'text/html');
        // Trang giữ token trong fragment: không chạy script từ xa.
        $this->assertStringContainsString("script-src 'self';", $page->getHeaders()['Content-Security-Policy'] ?? '');
        $this->assertSame($before + 1, $this->sessionCount());
        $this->assertSame($session['csrf'], $this->pageCsrf($page));
        $this->assertStringContainsString('data-view-api="/api/bookings/view"', $page->getBody());
        $this->assertStringContainsString('data-csrf-header="X-CSRF-Token"', $page->getBody());
    }

    public function testPageReusesExistingSession(): void
    {
        $session = $this->session();
        $before = $this->sessionCount();
        $page = $this->dispatch('GET', self::PAGE, $session);

        $this->assertSame(200, $page->getStatus());
        $this->assertSame($session['csrf'], $this->pageCsrf($page));
        $this->assertSame($before, $this->sessionCount());
        $this->assertArrayNotHasKey('Set-Cookie', $page->getHeaders());
    }

    public function testGuestPageLoadsOnlyLocalBookingScriptAndPinnedBootstrapCss(): void
    {
        $page = $this->dispatch('GET', self::PAGE, $this->session());

        $html = $this->assertPinnedLayoutAssets($page);
        // Layout luôn nạp theme.js và locale.js (cùng origin); ngoài ra trang chỉ nạp booking-view.js.
        $sources = [];
        foreach ($html->query('//script') as $script) {
            $sources[] = $script->getAttribute('src');
        }
        $this->assertSame(['/assets/js/theme.js', '/assets/js/locale.js', '/assets/js/booking-view.js'], $sources);
        $this->assertSame(0, $html->query('//script[not(@src)]')->length, 'Không có script inline.');
        $this->assertTrue($html->query('//script[@src="/assets/js/booking-view.js"]')->item(0)->hasAttribute('defer'));
    }

    public function testAccountDetailLoadsNoRemoteScriptsAndPinsBootstrapCss(): void
    {
        $booking = $this->confirmedBooking(guest: false)['booking'];
        $page = $this->dispatch(
            'GET',
            '/account/bookings/show',
            $this->session((int) $booking['user_id']),
            query: ['code' => $booking['public_code']]
        );

        $this->assertPinnedLayoutAssets($page);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $page->getBody());
    }

    public function testGetBookingsViewWithQueryTokenDoesNotAuthorize(): void
    {
        $fixture = $this->confirmedBooking();
        $session = $this->session();
        $page = $this->dispatch('GET', self::PAGE, $session);
        $queryPage = $this->dispatch('GET', self::PAGE, $session, query: ['token' => $fixture['payload']['accessToken']]);

        $this->assertSame(200, $queryPage->getStatus());
        $this->assertSame($page->getBody(), $queryPage->getBody());
        $showtime = $this->pdo->prepare('SELECT movie_title_snapshot FROM showtimes WHERE id = ?');
        $showtime->execute([$fixture['booking']['showtime_id']]);
        $movieTitle = $showtime->fetchColumn();
        $this->assertIsString($movieTitle);
        foreach ([$fixture['booking']['public_code'], $movieTitle, 'data:image/svg+xml'] as $value) {
            $this->assertFalse(str_contains($queryPage->getBody(), $value));
        }
    }

    public function testPostViewRequiresCsrfAndBodyToken(): void
    {
        $fixture = $this->confirmedBooking();
        $post = ['token' => $fixture['payload']['accessToken']];
        $session = $this->session();
        $fault = $this->faultConnection();

        $noSession = $this->dispatch('POST', self::API, post: $post, pdo: $fault);
        $this->assertSame(401, $noSession->getStatus());
        $this->assertSame(['ok' => false, 'error' => 'no_session'], $this->json($noSession));

        foreach ([null, 'incorrect'] as $csrf) {
            $invalid = $this->dispatch('POST', self::API, ['csrf' => $csrf] + $session, $post, pdo: $fault);
            $this->assertSame(403, $invalid->getStatus());
            $this->assertSame(['ok' => false, 'error' => 'invalid_csrf'], $this->json($invalid));
        }

        $this->assertSame(0, $fault->executeCount(self::TOKEN_LOOKUP));
        $this->assertLookupIsObserved($fault, $session, $post);
    }

    /** Ca E04: token xem đơn chỉ để đọc; không mở được hủy đơn hay check-in, dù gửi kèm ở body. */
    public function testViewTokenCannotCancelOrCheckIn(): void
    {
        $fixture = $this->confirmedBooking();
        $token = $fixture['payload']['accessToken'];
        $bookingId = (int) $fixture['booking']['id'];
        $session = $this->session();
        $state = fn (): array => [
            $this->pdo->query("SELECT status FROM bookings WHERE id = {$bookingId}")->fetchColumn(),
            $this->pdo->query("SELECT GROUP_CONCAT(state ORDER BY id) FROM tickets WHERE booking_id = {$bookingId}")->fetchColumn(),
        ];
        $before = $state();
        $this->assertSame('confirmed', $before[0]);

        foreach ([['code' => $fixture['booking']['public_code'], 'token' => $token], ['code' => $token]] as $post) {
            $cancel = $this->dispatch('POST', '/api/bookings/cancel', $session, $post);
            $this->assertSame(404, $cancel->getStatus());
            $this->assertSame('{"ok":false,"error":"booking_not_found"}', $cancel->getBody());
        }
        $checkin = $this->dispatch('POST', '/api/staff/checkins', $session, ['token' => $token]);
        $this->assertSame([401, '{"ok":false,"error":"unauthenticated"}'], [$checkin->getStatus(), $checkin->getBody()]);

        $this->assertSame($before, $state(), 'Đơn và vé không được đổi.');
    }

    public function testPostTokenInQueryIsIgnored(): void
    {
        $fixture = $this->confirmedBooking();
        $session = $this->session();
        $fault = $this->faultConnection();
        $query = ['token' => $fixture['payload']['accessToken']];
        $actual = $this->dispatch('POST', self::API, $session, query: $query, pdo: $fault);

        $this->assertNotFound($actual);
        $this->assertSame(0, $fault->executeCount(self::TOKEN_LOOKUP));
        $this->assertLookupIsObserved($fault, $session, $query);
    }

    public function testValidTokenReturnsBookingWithQr(): void
    {
        $fixture = $this->confirmedBooking(seatCount: 2, withConcession: true);
        $response = $this->dispatch('POST', self::API, $this->session(), ['token' => $fixture['payload']['accessToken']]);
        $this->assertSame(200, $response->getStatus());
        $this->assertPrivate($response, 'application/json');
        $data = $this->json($response);
        $this->assertTrue($data['ok']);
        $booking = $data['booking'];
        $this->assertSame($fixture['booking']['public_code'], $booking['code']);
        $this->assertCount(2, $booking['seats']);
        $this->assertCount(2, $booking['tickets']);
        $renderer = new TicketQrRenderer();
        foreach ($fixture['payload']['tickets'] as $index => $ticket) {
            $this->assertSame($booking['seats'][$index]['seatCode'], $booking['tickets'][$index]['seatCode']);
            $this->assertTrue($renderer->dataUri($ticket['rawToken']) === $booking['tickets'][$index]['qrDataUri']);
        }
        $this->assertSame(
            [['name' => 'Combo bắp & nước', 'quantity' => 2, 'lineTotalText' => '40.000 đ']],
            $booking['concessions']
        );
        $this->assertSame(number_format((int) $fixture['booking']['total_vnd'], 0, ',', '.') . ' đ', $booking['totalText']);
    }

    public function testInvalidTokensShareOneNotFound(): void
    {
        $fixture = $this->confirmedBooking();
        $raw = $fixture['payload']['accessToken'];
        $hash = TokenVault::hashToken($raw);
        $session = $this->session();
        $unknown = $this->dispatch('POST', self::API, $session, ['token' => $this->unknownToken()]);
        $this->assertNotFound($unknown);

        $fault = $this->faultConnection();
        $prefix = str_repeat('a', 42);
        foreach ([[], ['token' => [$raw]], ['token' => $prefix], ['token' => $prefix . 'aa'],
            ['token' => $prefix . '+'], ['token' => $prefix . '/'], ['token' => $prefix . '=']] as $post) {
            $this->assertSameNotFound($unknown, $this->dispatch('POST', self::API, $session, $post, pdo: $fault));
        }
        $this->assertSame(0, $fault->executeCount(self::TOKEN_LOOKUP));
        $this->assertLookupIsObserved($fault, $session, ['token' => $raw]);

        $this->pdo->prepare('UPDATE booking_access_tokens
            SET expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE token_hash = ?')->execute([$hash]);
        $this->assertSameNotFound($unknown, $this->dispatch('POST', self::API, $session, ['token' => $raw]));
        $this->pdo->prepare('UPDATE booking_access_tokens
            SET expires_at = UTC_TIMESTAMP(6) + INTERVAL 1 DAY, revoked_at = UTC_TIMESTAMP(6)
            WHERE token_hash = ?')->execute([$hash]);
        $this->assertSameNotFound($unknown, $this->dispatch('POST', self::API, $session, ['token' => $raw]));

        $this->assertDeletedBookingNotFound($unknown, $session, (int) $fixture['booking']['showtime_id']);
    }

    /** Token được kiểm trước khi dựng vault: khóa thiếu không biến 404 thành 503. */
    public function test_unknown_token_stays_404_with_missing_app_keys(): void
    {
        $session = $this->session();
        $expected = $this->dispatch('POST', self::API, $session, ['token' => $this->unknownToken()]);

        $this->assertNotFound($expected);
        $this->assertSameNotFound(
            $expected,
            $this->dispatch('POST', self::API, $session, ['token' => $this->unknownToken()], keySpec: '')
        );
    }

    public function test_ticket_mismatch_is_503_without_qr(): void
    {
        $fixture = $this->confirmedBooking(seatCount: 2);
        $this->pdo->prepare('DELETE FROM tickets WHERE id = ?')
            ->execute([$fixture['payload']['tickets'][1]['ticketId']]);

        $response = $this->dispatch('POST', self::API, $this->session(), ['token' => $fixture['payload']['accessToken']]);

        $this->assertSame(503, $response->getStatus());
        $this->assertSame(['ok' => false, 'error' => 'service_unavailable'], $this->json($response));
        $this->assertPrivate($response, 'application/json');
    }

    public function testTokenFromOtherBookingTypeNotAccepted(): void
    {
        $fixture = $this->confirmedBooking();
        $session = $this->session();
        $expected = $this->dispatch('POST', self::API, $session, ['token' => $this->unknownToken()]);
        $ticketToken = $fixture['payload']['tickets'][0]['rawToken'];
        $this->assertNotFound($expected);
        $this->assertSameNotFound($expected, $this->dispatch('POST', self::API, $session, ['token' => $ticketToken]));
    }

    public function testFreshBrowserFlowWorks(): void
    {
        $fixture = $this->confirmedBooking();
        $page = $this->dispatch('GET', self::PAGE);
        $session = $this->trackPageSession($page);
        $session['csrf'] = $this->pageCsrf($page);
        $response = $this->dispatch('POST', self::API, $session, ['token' => $fixture['payload']['accessToken']]);

        $this->assertSame(200, $page->getStatus());
        $this->assertSame(200, $response->getStatus());
        $this->assertSame($fixture['booking']['public_code'], $this->json($response)['booking']['code']);
    }

    public function testViewLogsNoTokens(): void
    {
        $fixture = $this->confirmedBooking();
        $raw = $fixture['payload']['accessToken'];
        $ticket = $fixture['payload']['tickets'][0]['rawToken'];
        $session = $this->session();
        $file = tempnam(sys_get_temp_dir(), 'guest-view-');
        $previous = ini_get('error_log');
        $this->assertIsString($file);

        try {
            ini_set('error_log', $file);
            $valid = $this->dispatch('POST', self::API, $session, ['token' => $raw]);
            $unknown = $this->dispatch('POST', self::API, $session, ['token' => $this->unknownToken()]);
            $broken = $this->dispatch('POST', self::API, $session, ['token' => $raw], keySpec: 'k1:' . base64_encode(random_bytes(32)));
            $missing = $this->dispatch('POST', self::API, $session, ['token' => $raw], keySpec: '');

            $this->assertSame(200, $valid->getStatus());
            $this->assertNotFound($unknown);
            $this->assertSame(200, $broken->getStatus());
            $this->assertNull($this->json($broken)['booking']['tickets'][0]['qrDataUri']);
            $this->assertSame(503, $missing->getStatus());
            $this->assertPrivate($missing, 'application/json');
            $this->assertSame(['ok' => false, 'error' => 'service_unavailable'], $this->json($missing));
            $log = file_get_contents($file);
            $this->assertStringContainsString('[bookings.view] unavailable: ' . TokenVaultException::class, $log);
            $observed = $log;
            foreach ([$valid, $unknown, $broken, $missing] as $response) {
                $observed .= $response->getBody() . implode("\n", $response->getHeaders());
            }
            foreach ([$raw, base64_encode($raw), rawurlencode($raw), $ticket, base64_encode($ticket)] as $secret) {
                $this->assertFalse(str_contains($observed, $secret), 'Phản hồi hoặc log chứa token.');
            }
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }
    }

    public function testViewPerformsNoWritesBesidesSessionRefresh(): void
    {
        $fixture = $this->confirmedBooking();
        $session = $this->session();
        // Lần gia hạn trước đã quá 60 giây (R5-1) để request đầu thật sự touch visitor.
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = UTC_TIMESTAMP(6) + INTERVAL 1 HOUR WHERE id = ?')
            ->execute([$session['id']]);
        $fault = $this->faultConnection();
        $before = $this->viewTableSnapshot();
        $valid = $this->dispatch('POST', self::API, $session, ['token' => $fixture['payload']['accessToken']], pdo: $fault);
        $unknown = $this->dispatch('POST', self::API, $session, ['token' => $this->unknownToken()], pdo: $fault);

        $this->assertSame(200, $valid->getStatus());
        $this->assertNotFound($unknown);
        $this->assertSame($before, $this->viewTableSnapshot());
        // Request đầu gia hạn; request thứ hai trong 60 giây không ghi lại (R5-1).
        $this->assertSame(1, $fault->executeCount('/^\s*update `user_sessions`/i'));
        // Chỉ miễn `sessions` (session Laravel) và UPDATE gia hạn ở trên; không tạo/xóa visitor.
        $this->assertSame(0, $fault->executeCount(
            '/^\s*(?:INSERT\s+INTO|DELETE\s+FROM|REPLACE\s+INTO|UPDATE)\s+(?!`?(?:user_sessions|sessions)`?[\s(])/i'
        ));
        $this->assertSame(0, $fault->executeCount('/^\s*(?:insert\s+into|delete\s+from|replace\s+into)\s+`?user_sessions`?/i'));
    }

    public function testPageSessionStorageFailureIs503Html(): void
    {
        $session = $this->session();
        $fault = $this->faultConnection();
        $fault->failExecute('/from `user_sessions`/i', 1, 1205);
        $file = tempnam(sys_get_temp_dir(), 'guest-page-');
        $previous = ini_get('error_log');
        $this->assertIsString($file);

        try {
            ini_set('error_log', $file);
            $response = $this->dispatch('GET', self::PAGE, $session, pdo: $fault);
            $log = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }

        $this->assertSame(503, $response->getStatus());
        $this->assertPrivate($response, 'text/html');
        $this->assertSame($this->renderBlade('health.unavailable'), $response->getBody());
        // Visitor đọc qua Eloquent: log vẫn ghi tên lỗi driver, không ghi lớp bọc.
        $this->assertStringContainsString('[bookings.view] unavailable: PDOException', $log);
    }

    public function testViewIsReadOnlyCapability(): void
    {
        $fixture = $this->confirmedBooking();
        $response = $this->dispatch('POST', '/api/bookings/cancel', $this->session(), [
            'token' => $fixture['payload']['accessToken'],
        ]);

        $this->assertSame(422, $response->getStatus());
        $this->assertSame('confirmed', $this->bookingByCode($fixture['booking']['public_code'])['status']);

        $owner = $this->session();
        $reader = $this->session();
        $showtime = $this->makeFixture();
        $hold = $this->holdFor($owner['id'], $showtime['showtimeId'], [$showtime['seats'][0]]);
        $database = new Database(null, $this->pdo);
        $service = new BookingService(LaravelConnection::on($database->pdo()));
        $created = $service->createFromHold($owner['id'], null, $hold, [
            'name' => 'Khách vãng lai',
            'email' => 'guest@example.test',
        ], []);
        $code = $created['code'];
        $booking = $this->bookingByCode($code);
        $this->assertSame('pending_payment', $booking['status']);
        $token = $this->unknownToken();
        (new PaymentRecordQueries(LaravelConnection::on($this->pdo)))->insertAccessToken([
            'bookingId' => (int) $booking['id'],
            'tokenHash' => TokenVault::hashToken($token),
            'expiresAt' => $booking['expires_at'],
            'now' => $service->serverNow(),
        ]);

        $view = $this->dispatch('POST', self::API, $reader, ['token' => $token]);
        $this->assertSame(200, $view->getStatus());
        $this->assertSame($code, $this->json($view)['booking']['code']);

        $denied = $this->dispatch('POST', '/api/bookings/cancel', $reader, ['code' => $code, 'token' => $token]);
        $this->assertSame(404, $denied->getStatus());
        $this->assertSame(['ok' => false, 'error' => 'booking_not_found'], $this->json($denied));
        $this->assertSame('pending_payment', $this->bookingByCode($code)['status']);

        $cancelled = $this->dispatch('POST', '/api/bookings/cancel', $owner, ['code' => $code]);
        $this->assertSame(200, $cancelled->getStatus());
        $this->assertSame(['code' => $code, 'status' => 'cancelled'], $this->json($cancelled)['booking']);
        $this->assertSame('cancelled', $this->bookingByCode($code)['status']);
    }

    public function testPathsDoNotMatchNeighbours(): void
    {
        $this->assertSame(404, $this->dispatch('GET', '/bookings/views')->getStatus());
        $this->assertSame(404, $this->dispatch('GET', '/bookings/view/x')->getStatus());
        $this->assertSame(404, $this->dispatch('POST', '/api/bookings/views', $this->session())->getStatus());
    }

    /** Đối chứng dương: request hợp lệ trên đúng PDO đó chạy câu tra token và bộ đếm thấy nó. */
    private function assertLookupIsObserved(FaultInjectingPdo $fault, array $session, array $post): void
    {
        $this->assertSame(200, $this->dispatch('POST', self::API, $session, $post, pdo: $fault)->getStatus());
        $this->assertSame(1, $fault->executeCount(self::TOKEN_LOOKUP));
    }

    private function assertDeletedBookingNotFound(Response $expected, array $session, int $showtimeId): void
    {
        // Chỉ tạo hàng fixture do test sở hữu để tái hiện lúc đơn biến mất giữa hai SELECT.
        $this->pdo->prepare("INSERT INTO bookings
            (public_code, showtime_id, customer_name, customer_email, subtotal_vnd, total_vnd, expires_at)
            VALUES (?, ?, 'Khách kiểm thử', 'guest@example.test', 0, 0, UTC_TIMESTAMP(6) + INTERVAL 1 DAY)")
            ->execute([bin2hex(random_bytes(24)), $showtimeId]);
        $id = $this->track('bookings');
        $raw = $this->unknownToken();
        $now = $this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        (new PaymentRecordQueries(LaravelConnection::on($this->pdo)))->insertAccessToken([
            'bookingId' => $id,
            'tokenHash' => TokenVault::hashToken($raw),
            'expiresAt' => $this->pdo->query('SELECT UTC_TIMESTAMP(6) + INTERVAL 1 DAY')->fetchColumn(),
            'now' => $now,
        ]);

        $fault = $this->faultConnection();
        $fault->afterExecute(self::TOKEN_LOOKUP, function () use ($id): void {
            $delete = $this->pdo->prepare('DELETE FROM bookings WHERE id = ?');
            $delete->execute([$id]);
            $this->assertSame(1, $delete->rowCount());
        });
        $actual = $this->dispatch('POST', self::API, $session, ['token' => $raw], pdo: $fault);
        $this->assertSame(1, $fault->executeCount(self::TOKEN_LOOKUP));
        $this->assertSame(1, $fault->executeCount('/from\s+`?bookings`?\b/i'));
        $this->assertSameNotFound($expected, $actual);
    }

    private function assertPinnedLayoutAssets(Response $page): DOMXPath
    {
        $this->assertSame(200, $page->getStatus());
        $document = new DOMDocument();
        $this->assertTrue($document->loadHTML($page->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING));
        $html = new DOMXPath($document);
        foreach ($html->query('//script/@src') as $src) {
            $url = str_replace(["\t", "\n", "\r", '\\'], ['', '', '', '/'], trim($src->nodeValue));
            $this->assertDoesNotMatchRegularExpression('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $url);
        }

        $bootstrap = $html->query('//link[@rel="stylesheet" and '
            . '@href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"]');
        $this->assertSame(1, $bootstrap->length);
        $this->assertSame(
            'sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH',
            $bootstrap->item(0)->getAttribute('integrity')
        );
        $this->assertSame('anonymous', $bootstrap->item(0)->getAttribute('crossorigin'));

        return $html;
    }

    private function dispatch(
        string $method,
        string $path,
        ?array $session = null,
        array $post = [],
        array $query = [],
        ?PDO $pdo = null,
        ?string $keySpec = null
    ): Response {
        $request = Request::forTest(
            $method,
            $path,
            query: $query,
            post: $post,
            server: isset($session['csrf']) ? ['HTTP_X_CSRF_TOKEN' => $session['csrf']] : [],
            cookies: $session === null ? [] : ['cinema_session' => $session['secret']]
        );
        return $this->withLegacyEnv(
            ['CINEMA_APP_KEYS' => $keySpec ?? $this->tokenKeySpec],
            fn (): Response => $this->dispatchLegacy($request, $pdo ?? $this->pdo)
        );
    }

    private function session(?int $userId = null): array
    {
        $session = $userId === null ? $this->guestCookie($this->pdo) : $this->loginCookie($userId, $this->pdo);
        $this->trackSessionId($session['visitorId']);
        return ['secret' => $session['cookie'], 'id' => $session['visitorId'], 'csrf' => $session['token']];
    }

    private function trackPageSession(Response $page): array
    {
        $cookie = $page->getHeaders()['Set-Cookie'] ?? '';
        $this->assertTrue(preg_match('/^cinema_session=([^;]+)/', $cookie, $matches) === 1);
        $secret = rawurldecode($matches[1]);
        $this->trackSessionBySecret($secret);
        return ['secret' => $secret, 'csrf' => $this->csrfTokenFromCookie($secret)];
    }

    private function pageCsrf(Response $page): string
    {
        $this->assertTrue(preg_match('/data-csrf-token="([^"]+)"/', $page->getBody(), $matches) === 1);
        return html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
    }

    private function sessionCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn();
    }

    private function faultConnection(): FaultInjectingPdo
    {
        $config = require dirname(__DIR__, 3) . '/config/cinema/database.php';
        $pdo = new FaultInjectingPdo(
            'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['name'] . ';charset=utf8mb4',
            $config['user'],
            $config['password']
        );
        $this->assertSame(
            ['cinema_booking_test', 'cinema_app@%', '8.4.13', getenv('CINEMA_VERIFY_SERVER_UUID')],
            $pdo->query('SELECT DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid')->fetch(PDO::FETCH_NUM)
        );
        return $pdo;
    }

    private function viewTableSnapshot(): array
    {
        $snapshot = [];
        foreach (['bookings', 'tickets', 'booking_access_tokens', 'jobs', 'failed_jobs', 'audit_logs'] as $table) {
            $column = $table === 'failed_jobs' ? 'failed_at' : 'created_at';
            $snapshot[$table] = $this->pdo->query("SELECT COUNT(*), MAX($column) FROM $table")->fetch(PDO::FETCH_NUM);
        }
        return $snapshot;
    }

    private function unknownToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function json(Response $response): array
    {
        return json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertNotFound(Response $response): void
    {
        $this->assertSame(404, $response->getStatus());
        $this->assertPrivate($response, 'application/json');
        $this->assertSame('{"ok":false,"error":"booking_not_found"}', $response->getBody());
    }

    private function assertSameNotFound(Response $expected, Response $actual): void
    {
        $this->assertSame($expected->getStatus(), $actual->getStatus());
        $this->assertSame($expected->getHeaders(), $actual->getHeaders());
        $this->assertSame($expected->getBody(), $actual->getBody());
    }

    private function assertPrivate(Response $response, string $type): void
    {
        $this->assertSame($type . '; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame('no-referrer', $response->getHeaders()['Referrer-Policy'] ?? null);
    }
}
