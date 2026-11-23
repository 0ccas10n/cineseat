<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\View;
use App\Services\BookingService;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @group integration */
final class AccountBookingRoutesTest extends TestCase
{
    use OutboxFixtureTrait;

    private const LIST_PATH = '/account/bookings';
    private const SHOW_PATH = '/account/bookings/show';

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
        $fault->failExecute('/FROM user_sessions/', 1, 1205);

        $response = $this->get(self::LIST_PATH, [], $session, $fault);

        $this->assertUnavailable($response);
        $this->assertSame(1, $fault->executeCount('/FROM user_sessions/'));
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
        $this->assertSame(0, $fault->executeCount('/FROM bookings/i'));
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
        $body = $response->getBody();
        $this->assertSame(2, substr_count($body, '<img src="data:image/svg+xml;base64,'));
        foreach ($this->itemsOf((int) $booking['id']) as $seat) {
            $this->assertStringContainsString('alt="Mã QR vé ghế ' . $seat['seat_code_snapshot'] . '"', $body);
        }
        $this->assertStringContainsString('Combo bắp &amp; nước', $body);
        $this->assertStringContainsString('190.000 đ', $body);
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
        $request = Request::forTest('GET', '/login');
        $manager = (new AppContext($this->appConfig(), new Database(null, $this->pdo)))->sessionManager;
        $secret = bin2hex(random_bytes(32));
        $id = (int) $booking['session_id'];
        $hash = hash('sha256', $secret);
        $this->pdo->prepare('UPDATE user_sessions SET sid_hash = UNHEX(?) WHERE id = ?')->execute([$hash, $id]);
        $session = $manager->rotateSession($id, $hash, $this->makeCustomer()['userId'], '{}', $request);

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
        $this->assertSame(0, $fault->executeCount('/FROM bookings/i'));
    }

    public function testNotFoundResponsesAreIdentical(): void
    {
        $booking = $this->confirmedBooking(guest: false)['booking'];
        $other = $this->session($this->makeCustomer()['userId']);
        $forbidden = $this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $other);
        $missing = $this->get(self::SHOW_PATH, ['code' => bin2hex(random_bytes(24))], $other);

        $this->assertSameNotFound($missing, $forbidden);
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
        $before = $this->accountTableSnapshot();
        $fault = $this->faultConnection();

        $this->assertSuccessfulPage($this->get(self::LIST_PATH, [], $session, $fault));
        $this->assertSuccessfulPage($this->get(self::SHOW_PATH, ['code' => $booking['public_code']], $session, $fault));

        $this->assertSame($before, $this->accountTableSnapshot());
        $this->assertSame(2, $fault->executeCount('/UPDATE user_sessions/i'));
        $this->assertSame(0, $fault->executeCount('/\A\s*(?:INSERT|UPDATE|DELETE|REPLACE)\s+(?!user_sessions\b)/i'));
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

    public function testBareAccountPathIsUncached404ForAuthenticatedUser(): void
    {
        $this->assertNotFound($this->get('/account', [], $this->session($this->makeCustomer()['userId'])));
    }

    private function session(?int $userId): array
    {
        $context = new AppContext($this->appConfig(), new Database(null, $this->pdo));
        $session = $context->sessionManager->createSession($userId, Request::forTest('GET', '/login'));
        $this->trackSessionId($session['id']);
        return $session + ['userId' => $userId];
    }

    private function pendingBooking(array $session): array
    {
        $showtime = $this->makeFixture();
        $hold = $this->holdFor($session['id'], $showtime['showtimeId'], [$showtime['seats'][0]]);
        return (new BookingService(new Database(null, $this->pdo)))
            ->createFromHold($session['id'], $session['userId'], $hold, []);
    }

    private function get(string $path, array $query = [], ?array $session = null, ?PDO $pdo = null, ?string $keySpec = null): Response
    {
        $context = new AppContext($this->appConfig($keySpec), new Database(null, $pdo ?? $this->pdo));
        $router = new Router();
        (require dirname(__DIR__, 3) . '/routes/legacy.php')($router, $context);
        $request = Request::forTest(
            'GET',
            $path,
            query: $query,
            cookies: $session === null ? [] : ['cinema_session' => $session['secret']]
        );
        $response = $router->dispatch($request);
        $this->assertInstanceOf(Response::class, $response);
        return $context->attachSessionCookie($response);
    }

    private function appConfig(?string $keySpec = null): array
    {
        $config = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $config['app_env'] = 'test';
        $config['app_keys'] = $keySpec ?? $this->tokenKeySpec;
        return $config;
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
            ['cinema_booking_test', 'cinema_app@%', '8.4.11', getenv('CINEMA_VERIFY_SERVER_UUID')],
            $pdo->query('SELECT DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid')->fetch(PDO::FETCH_NUM)
        );
        return $pdo;
    }

    private function accountTableSnapshot(): array
    {
        $snapshot = [];
        foreach (['bookings', 'tickets', 'outbox_messages', 'booking_access_tokens', 'audit_logs'] as $table) {
            // updated_at không tồn tại trên mọi bảng append-only.
            $column = in_array($table, ['outbox_messages', 'audit_logs'], true) ? 'created_at' : 'updated_at';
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
        $this->assertSame((new View())->setLayout('')->render('health/unavailable'), $response->getBody());
    }
}
