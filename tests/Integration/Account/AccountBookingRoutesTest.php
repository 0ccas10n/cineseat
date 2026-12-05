<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Tests\Support\TestRequest as Request;
use App\Http\Controllers\Account\BookingController;
use App\Tests\Support\TestResponse as Response;
use App\Services\BookingService;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\DispatchesHttp;
use Illuminate\Database\Connection;
use Illuminate\Http\Request as HttpRequest;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @group integration */
final class AccountBookingRoutesTest extends TestCase
{
    use OutboxFixtureTrait;
    use DispatchesHttp;

    private const LIST_PATH = '/account/bookings';
    private const SHOW_PATH = '/account/bookings/show';
    private const BOOKING_QUERY = '/from\s+`?bookings`?\b/i';

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownOutboxFixture('AccountBookingRoutesTest');
    }

    #[DataProvider('loginCases')]
    public function testAccountRequiresLogin(string $path, string $case): void
    {
        $fixture = $this->confirmedBooking(guest: false);
        $booking = $fixture['booking'];
        $userId = (int) $booking['user_id'];
        $session = match ($case) {
            'no cookie' => null,
            'guest' => $this->session(null),
            default => $this->session($userId),
        };
        match ($case) {
            'revoked' => $this->pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(6) WHERE id = ?')
                ->execute([$session['id']]),
            'expired' => $this->pdo->prepare(
                'UPDATE user_sessions SET expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE id = ?'
            )->execute([$session['id']]),
            'locked' => $this->pdo->prepare("UPDATE users SET status = 'locked' WHERE id = ?")->execute([$userId]),
            default => null,
        };

        $response = $this->get($path, ['code' => $booking['public_code']], $session);

        $this->assertSame(302, $response->getStatus());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertFalse(str_contains($response->getBody(), $booking['public_code']));
    }

    public static function loginCases(): iterable
    {
        foreach ([self::LIST_PATH, self::SHOW_PATH] as $path) {
            foreach (['no cookie', 'guest', 'revoked', 'expired', 'locked'] as $case) {
                yield "$path $case" => [$path, $case];
            }
        }
    }

    public function testAccountSessionStorageFailureIs503Html(): void
    {
        $session = $this->session(null);
        $fault = $this->faultConnection();
        $fault->failExecute('/from `user_sessions`/i', 1, 1205);

        $response = $this->get(self::LIST_PATH, [], $session, $fault);

        $this->assertUnavailable($response);
        $this->assertSame(1, $fault->executeCount('/from `user_sessions`/i'));
    }

    public function testIndexListsOnlyOwnBookingsNewestFirst(): void
    {
        $confirmed = $this->confirmedBooking(guest: false)['booking'];
        $owner = $this->session((int) $confirmed['user_id']);
        $pending = $this->pendingBooking($owner);
        $other = $this->pendingBooking($this->session($this->makeCustomer()['userId']));
        $this->pdo->prepare("UPDATE bookings SET created_at = '2000-01-01 00:00:00' WHERE id = ?")
            ->execute([$confirmed['id']]);

        $response = $this->get(self::LIST_PATH, [], $owner);

        $this->assertSuccessfulPage($response);
        $body = $response->getBody();
        $newer = strpos($body, 'href="' . self::SHOW_PATH . '?code=' . $pending['code'] . '"');
        $older = strpos($body, 'href="' . self::SHOW_PATH . '?code=' . $confirmed['public_code'] . '"');
        $this->assertNotFalse($newer);
        $this->assertNotFalse($older);
        $this->assertLessThan($older, $newer);
        $this->assertStringContainsString('>' . substr($pending['code'], 0, 8) . '</a>', $body);
        $this->assertStringContainsString('>' . substr($confirmed['public_code'], 0, 8) . '</a>', $body);
        $this->assertFalse(str_contains($body, $other['code']));
    }

    public function testIndexPaginationAndInvalidPage(): void
    {
        $session = $this->session($this->makeCustomer()['userId']);
        for ($index = 0; $index < 11; ++$index) {
            $this->pendingBooking($session);
        }

        $first = $this->get(self::LIST_PATH, [], $session);
        $second = $this->get(self::LIST_PATH, ['page' => '2'], $session);
        $this->assertSuccessfulPage($first);
        $this->assertSuccessfulPage($second);
        $this->assertSame(10, substr_count($first->getBody(), self::SHOW_PATH . '?code='));
        $this->assertSame(1, substr_count($second->getBody(), self::SHOW_PATH . '?code='));
        $this->assertStringContainsString('Trang sau', $first->getBody());
        $this->assertStringContainsString('Trang trước', $second->getBody());

        $fault = $this->faultConnection();
        foreach (['0', 'abc', ['1'], '10000'] as $page) {
            $this->assertNotFound($this->get(self::LIST_PATH, ['page' => $page], $session, $fault));
        }
        $this->assertSame(0, $fault->executeCount(self::BOOKING_QUERY));
        // Đối chứng: matcher bắt được câu đọc đơn thật.
        $this->assertSuccessfulPage($this->get(self::LIST_PATH, [], $session, $fault));
        $this->assertSame(1, $fault->executeCount(self::BOOKING_QUERY));
    }

    public function testIndexEmptyState(): void
    {
        $response = $this->get(self::LIST_PATH, [], $this->session($this->makeCustomer()['userId']));

        $this->assertSuccessfulPage($response);
        $this->assertStringContainsString('Bạn chưa có đơn đặt vé nào.', $response->getBody());
    }

    public function testShowRendersTicketsWithQr(): void
    {
        $fixture = $this->confirmedBooking(guest: false, seatCount: 2, withConcession: true);
        $booking = $fixture['booking'];
        $response = $this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $this->session((int) $booking['user_id']));

        $this->assertSuccessfulPage($response);
        // Trang mang mã QR: không chạy script từ xa.
        $this->assertStringContainsString("script-src 'self';", $response->getHeaders()['Content-Security-Policy'] ?? '');
        $body = $response->getBody();
        $this->assertSame(2, substr_count($body, '<img src="data:image/svg+xml;base64,'));
        foreach ($this->itemsOf((int) $booking['id']) as $seat) {
            $this->assertStringContainsString('alt="Mã QR vé ghế ' . $seat['seat_code_snapshot'] . '"', $body);
        }
        $this->assertStringContainsString('Combo bắp &amp; nước', $body);
        $this->assertStringContainsString('190.000 đ', $body);
        // Đơn đã xác nhận không còn nút quay lại thanh toán.
        $this->assertStringNotContainsString('Tiếp tục thanh toán', $body);
    }

    /** Đơn chờ thanh toán có nút mở lại checkout; mã đơn chỉ đi trong fragment. */
    public function testShowPendingBookingLinksBackToCheckout(): void
    {
        $session = $this->session($this->makeCustomer()['userId']);
        $code = $this->pendingBooking($session)['code'];
        $statement = $this->pdo->prepare('SELECT showtime_id FROM bookings WHERE public_code = ?');
        $statement->execute([$code]);
        $showtimeId = (int) $statement->fetchColumn();

        $response = $this->get(self::SHOW_PATH, ['code' => $code], $session);

        $this->assertSuccessfulPage($response);
        $this->assertStringContainsString(
            'href="/checkout?showtime_id=' . $showtimeId . '#booking=' . $code . '">Tiếp tục thanh toán</a>',
            $response->getBody()
        );

        // Đã mở lượt thanh toán ⇒ nút về trang chờ của lượt đó (QR), không bắt chọn cổng lại.
        (new PaymentService(
            LaravelConnection::on($this->pdo),
            PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['fake'], 'fake' => ['secret' => 'm5a1-test']], 'test'),
            $this->tokenVault
        ))->startAttempt($code, 'fake', $session['userId'], $session['id']);

        $resumed = $this->get(self::SHOW_PATH, ['code' => $code], $session);

        $this->assertSuccessfulPage($resumed);
        $this->assertStringContainsString(
            'href="/payments/return?provider=fake&amp;code=' . $code . '">Tiếp tục thanh toán</a>',
            $resumed->getBody()
        );
    }

    public function testShowPageNeverContainsRawTicketToken(): void
    {
        $fixture = $this->confirmedBooking(guest: false, seatCount: 2);
        $booking = $fixture['booking'];
        $response = $this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $this->session((int) $booking['user_id']));
        $this->assertSuccessfulPage($response);
        $visible = $response->getBody() . implode("\n", $response->getHeaders());
        $find = $this->pdo->prepare('SELECT public_code FROM tickets WHERE id = ?');
        foreach ($fixture['payload']['tickets'] as $ticket) {
            $find->execute([$ticket['ticketId']]);
            $code = $find->fetchColumn();
            $this->assertIsString($code);
            $raw = $ticket['rawToken'];
            foreach ([$raw, base64_encode($raw), rawurlencode($raw), $code] as $secret) {
                $this->assertFalse(str_contains($visible, $secret), 'Phản hồi chứa dữ liệu nội bộ của vé.');
            }
        }
        $this->assertNull($fixture['payload']['accessToken']);
    }

    public function testShowOtherUsersBookingIs404(): void
    {
        $booking = $this->confirmedBooking(guest: false)['booking'];
        $other = $this->session($this->makeCustomer()['userId']);

        $this->assertNotFound($this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $other));
    }

    public function testShowGuestBookingIs404EvenSameSession(): void
    {
        $fixture = $this->confirmedBooking();
        $booking = $fixture['booking'];
        $id = (int) $booking['session_id'];
        // Đăng nhập trên chính visitor của khách đã đặt vé (thay rotateSession cũ).
        $login = $this->loginCookie($this->makeCustomer()['userId'], $this->pdo, $id);
        $session = ['id' => $login['visitorId'], 'secret' => $login['cookie']];

        $this->assertSame($id, $session['id']);
        $missing = $this->get(self::SHOW_PATH, ['code' => bin2hex(random_bytes(24))], $session);
        $response = $this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $session);
        $this->assertSameNotFound($missing, $response);
        $accessToken = $fixture['payload']['accessToken'];
        $this->assertIsString($accessToken);
        $this->assertFalse(str_contains($response->getBody() . implode("\n", $response->getHeaders()), $accessToken));
    }

    public function testShowInvalidCodeIs404(): void
    {
        $session = $this->session($this->makeCustomer()['userId']);
        $missing = $this->get(self::SHOW_PATH, ['code' => bin2hex(random_bytes(24))], $session);
        $fault = $this->faultConnection();
        $this->assertSameNotFound($missing, $this->get(self::SHOW_PATH, [], $session, $fault));
        foreach (['abc', str_repeat('a', 47), str_repeat('a', 49), str_repeat('A', 48), ['']] as $code) {
            $this->assertSameNotFound($missing, $this->get(self::SHOW_PATH, ['code' => $code], $session, $fault));
        }
        $this->assertSame(0, $fault->executeCount(self::BOOKING_QUERY));
        // Đối chứng: mã đúng dạng thì truy vấn đơn chạy và matcher bắt được.
        $this->assertSameNotFound(
            $missing,
            $this->get(self::SHOW_PATH, ['code' => bin2hex(random_bytes(24))], $session, $fault)
        );
        $this->assertSame(1, $fault->executeCount(self::BOOKING_QUERY));
    }

    public function testNotFoundResponsesAreIdentical(): void
    {
        $booking = $this->confirmedBooking(guest: false)['booking'];
        $other = $this->session($this->makeCustomer()['userId']);
        $forbidden = $this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $other);
        $missing = $this->get(self::SHOW_PATH, ['code' => bin2hex(random_bytes(24))], $other);

        $this->assertSameNotFound($missing, $forbidden);
    }

    /** Quyền được kiểm trước khi dựng vault: khóa sai không biến 404 thành 503. */
    public function test_foreign_booking_stays_404_with_invalid_app_keys(): void
    {
        $booking = $this->confirmedBooking(guest: false)['booking'];
        $other = $this->session($this->makeCustomer()['userId']);
        $missing = $this->get(self::SHOW_PATH, ['code' => bin2hex(random_bytes(24))], $other);

        $this->assertSameNotFound(
            $missing,
            $this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $other, keySpec: '')
        );
    }

    public function test_ticket_mismatch_is_503(): void
    {
        $fixture = $this->confirmedBooking(guest: false, seatCount: 2);
        $booking = $fixture['booking'];
        $this->pdo->prepare('DELETE FROM tickets WHERE id = ?')
            ->execute([$fixture['payload']['tickets'][1]['ticketId']]);

        $this->assertUnavailable(
            $this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $this->session((int) $booking['user_id']))
        );
    }

    public function testShowWithInvalidAppKeysIs503AndIndexStill200(): void
    {
        $booking = $this->confirmedBooking(guest: false)['booking'];
        $session = $this->session((int) $booking['user_id']);

        $this->assertUnavailable($this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $session, keySpec: ''));
        $this->assertSuccessfulPage($this->get(self::LIST_PATH, [], $session, keySpec: ''));
    }

    public function testAccountPagesPerformNoWritesBesidesSessionRefresh(): void
    {
        $booking = $this->confirmedBooking(guest: false, seatCount: 2, withConcession: true)['booking'];
        $session = $this->session((int) $booking['user_id']);
        // Lần gia hạn trước đã quá 60 giây (R5-1) để request đầu thật sự touch visitor.
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = UTC_TIMESTAMP(6) + INTERVAL 1 HOUR WHERE id = ?')
            ->execute([$session['id']]);
        $before = $this->accountTableSnapshot();
        $fault = $this->faultConnection();

        $this->assertSuccessfulPage($this->get(self::LIST_PATH, [], $session, $fault));
        $this->assertSuccessfulPage($this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $session, $fault));

        $this->assertSame($before, $this->accountTableSnapshot());
        // Request đầu gia hạn; request thứ hai trong 60 giây không ghi lại (R5-1).
        $this->assertSame(1, $fault->executeCount('/\A\s*update `user_sessions`/i'));
        // Chỉ miễn `sessions` (session Laravel) và UPDATE gia hạn ở trên; không tạo/xóa visitor.
        $this->assertSame(0, $fault->executeCount(
            '/\A\s*(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+(?!`?(?:user_sessions|sessions)`?[\s(])/i'
        ));
        $this->assertSame(0, $fault->executeCount('/\A\s*(?:insert\s+into|delete\s+from|replace\s+into)\s+`?user_sessions`?/i'));
    }

    public function testLayoutHasMyTicketsLinkForAuthenticatedUser(): void
    {
        $response = $this->get('/');

        $this->assertSame(200, $response->getStatus());
        // Menu chỉ hiện Vé của tôi khi session thuộc người dùng đã đăng nhập.
        $this->assertStringNotContainsString('href="/account/bookings"', $response->getBody());
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());

        $authenticated = $this->get('/', [], $this->session($this->makeCustomer()['userId']));
        $this->assertSame(200, $authenticated->getStatus());
        $this->assertStringContainsString('href="/account/bookings"', $authenticated->getBody());
        $this->assertArrayNotHasKey('Set-Cookie', $authenticated->getHeaders());
    }

    /** Dữ liệu do người dùng/admin nhập được escape ở cả danh sách và chi tiết. */
    public function test_names_are_escaped_on_both_pages(): void
    {
        $booking = $this->confirmedBooking(guest: false, withConcession: true)['booking'];
        $raw = '<b>"An" & \'Bình\'</b>';
        $this->pdo->prepare('UPDATE showtimes SET movie_title_snapshot = ? WHERE id = ?')
            ->execute([$raw, $booking['showtime_id']]);
        $this->pdo->prepare('UPDATE bookings SET customer_name = ? WHERE id = ?')->execute([$raw, $booking['id']]);
        $this->pdo->prepare('UPDATE booking_concessions SET name_snapshot = ? WHERE booking_id = ?')
            ->execute([$raw, $booking['id']]);
        $session = $this->session((int) $booking['user_id']);

        $list = $this->get(self::LIST_PATH, [], $session);
        $show = $this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $session);

        foreach ([[$list, 1], [$show, 3]] as [$response, $times]) {
            $this->assertSuccessfulPage($response);
            $body = $response->getBody();
            $this->assertStringNotContainsString('<b>', $body);
            $this->assertSame($times, substr_count($body, htmlspecialchars($raw, ENT_QUOTES, 'UTF-8')));
        }
    }

    /** @return iterable<string,array{string,bool}> */
    public static function lastPages(): iterable
    {
        yield 'áp chót' => ['9998', true];
        yield 'cuối' => ['9999', false];
    }

    /**
     * Truy vấn trả đủ 11 dòng (còn trang sau) nhưng trang 9999 là trang cuối được phép. Dựng 100.000 đơn thật là
     * không đáng, nên ca này gọi thẳng controller với connection trả sẵn dòng.
     */
    #[DataProvider('lastPages')]
    public function test_next_link_stops_at_the_last_allowed_page(string $page, bool $hasNext): void
    {
        $row = (object) [
            'public_code' => str_repeat('a', 48),
            'status' => 'confirmed',
            'total_vnd' => 1,
            'created_at' => '2030-01-01 00:00:00.000000',
            'movie_title' => 'Phim',
            'starts_at' => '2030-01-02 00:00:00.000000',
        ];
        $connection = $this->createStub(Connection::class);
        $connection->method('select')->willReturn(array_fill(0, 11, $row));
        $app = $this->bootLegacyApp($this->pdo);
        $request = HttpRequest::create(self::LIST_PATH, 'GET', ['page' => $page]);
        $app->instance('request', $request);

        $response = (new BookingController($connection))->index($request);

        $body = (string) $response->getContent();
        $this->releaseLegacyApp($app);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(10, substr_count($body, self::SHOW_PATH . '?code='));
        $this->assertStringContainsString('Trang trước', $body);
        $this->assertSame($hasNext, str_contains($body, 'Trang sau'));
    }

    /** Khóa tài khoản commit ngay sau bước gia hạn visitor: guard phải thấy, như guard cũ đọc lại sau bước đó. */
    public function test_account_locked_during_the_request_is_redirected(): void
    {
        $booking = $this->confirmedBooking(guest: false)['booking'];
        $userId = (int) $booking['user_id'];
        $session = $this->session($userId);
        $this->pdo->prepare('UPDATE user_sessions SET expires_at = UTC_TIMESTAMP(6) + INTERVAL 1 HOUR WHERE id = ?')
            ->execute([$session['id']]);
        $fault = $this->faultConnection();
        $locked = 0;
        $fault->afterExecute('/\A\s*update `user_sessions`/i', function () use ($userId, &$locked): void {
            $lock = $this->pdo->prepare("UPDATE users SET status = 'locked' WHERE id = ?");
            $lock->execute([$userId]);
            $locked = $lock->rowCount();
        });

        $response = $this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $session, $fault);

        $this->assertSame(1, $locked);
        $this->assertSame(302, $response->getStatus());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        $this->assertFalse(str_contains($response->getBody(), 'data:image/svg+xml'));
    }

    public function testBareAccountPathIsUncached404ForAuthenticatedUser(): void
    {
        $this->assertNotFound($this->get('/account', [], $this->session($this->makeCustomer()['userId'])));
    }

    private function session(?int $userId): array
    {
        $login = $userId === null ? $this->guestCookie($this->pdo) : $this->loginCookie($userId, $this->pdo);
        $this->trackSessionId($login['visitorId']);
        return ['id' => $login['visitorId'], 'secret' => $login['cookie'], 'userId' => $userId];
    }

    private function pendingBooking(array $session): array
    {
        $showtime = $this->makeFixture();
        $hold = $this->holdFor($session['id'], $showtime['showtimeId'], [$showtime['seats'][0]]);
        return (new BookingService(LaravelConnection::on($this->pdo)))
            ->createFromHold($session['id'], $session['userId'], $hold, []);
    }

    private function get(string $path, array $query = [], ?array $session = null, ?PDO $pdo = null, ?string $keySpec = null): Response
    {
        $request = Request::forTest(
            'GET',
            $path,
            query: $query,
            cookies: $session === null ? [] : ['cinema_session' => $session['secret']]
        );
        return $this->withLegacyEnv(
            ['CINEMA_APP_KEYS' => $keySpec ?? $this->tokenKeySpec],
            fn (): Response => $this->dispatchLegacy($request, $pdo ?? $this->pdo)
        );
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

    private function accountTableSnapshot(): array
    {
        $snapshot = [];
        foreach (['bookings', 'tickets', 'jobs', 'failed_jobs', 'booking_access_tokens', 'audit_logs'] as $table) {
            // updated_at không tồn tại trên mọi bảng append-only.
            $column = match ($table) {
                'jobs', 'audit_logs' => 'created_at',
                'failed_jobs' => 'failed_at',
                default => 'updated_at',
            };
            $snapshot[$table] = $this->pdo->query("SELECT COUNT(*), MAX($column) FROM $table")->fetch(PDO::FETCH_NUM);
        }
        return $snapshot;
    }

    private function assertSuccessfulPage(Response $response): void
    {
        $this->assertSame(200, $response->getStatus());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame('no-referrer', $response->getHeaders()['Referrer-Policy'] ?? null);
    }

    private function assertNotFound(Response $response): void
    {
        $this->assertSame(404, $response->getStatus());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertStringContainsString('Không tìm thấy trang', $response->getBody());
    }

    private function assertSameNotFound(Response $expected, Response $actual): void
    {
        $this->assertNotFound($expected);
        $this->assertSame($expected->getStatus(), $actual->getStatus());
        $this->assertSame($expected->getHeaders(), $actual->getHeaders());
        $this->assertSame($expected->getBody(), $actual->getBody());
    }

    private function assertUnavailable(Response $response): void
    {
        $this->assertSame(503, $response->getStatus());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame('text/html; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame($this->renderBlade('health.unavailable'), $response->getBody());
    }
}
