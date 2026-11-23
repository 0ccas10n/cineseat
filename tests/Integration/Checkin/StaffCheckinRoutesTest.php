<?php

declare(strict_types=1);

namespace App\Tests\Integration\Checkin;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\FaultInjectingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/** Kiểm hợp đồng check-in qua router và guard thật. */
final class StaffCheckinRoutesTest extends TestCase
{
    use OutboxFixtureTrait;

    private const PAGE = '/staff/checkin';
    private const API = '/api/staff/checkins';

    /** @var list<int> */
    private array $auditTicketIds = [];
    private int $auditBaseline = 0;

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
        $this->auditBaseline = (int) $this->pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->auditTicketIds as $id) {
                $this->pdo->prepare("DELETE FROM audit_logs WHERE entity_type = 'ticket' AND entity_id = ?
                    AND action = 'ticket.check_in'")->execute([$id]);
            }
        } finally {
            $this->tearDownOutboxFixture(self::class);
        }
        if (isset($this->pdo)) {
            $this->assertSame($this->auditBaseline, (int) $this->pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn());
        }
    }

    public function testStaffAndAdminCanOpenPage(): void
    {
        foreach (['staff', 'admin'] as $role) {
            $account = $this->account($role);
            $response = $this->dispatch($this->request('GET', $account));
            $this->assertSame(200, $response->getStatus());
            $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
            $this->assertSame('text/html; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
            $this->assertStringContainsString('data-csrf-token="' . $account['token'] . '"', $response->getBody());
            $this->assertStringContainsString('aria-live="polite"', $response->getBody());
            $this->assertStringContainsString('href="/staff/checkin">Check-in</a>', $response->getBody());
            $this->assertStringContainsString('href="/logout"', $response->getBody());
        }
    }

    public function testCustomerForbiddenAndGuestRedirected(): void
    {
        $customer = $this->dispatch($this->request('GET', $this->account('customer')));
        $this->assertSame(403, $customer->getStatus());
        $this->assertStringContainsString('href="/logout"', $customer->getBody());
        $this->assertStringNotContainsString('href="/staff/checkin"', $customer->getBody());
        $guest = $this->dispatch($this->request('GET'));
        $this->assertSame(302, $guest->getStatus());
        $this->assertSame('/login', $guest->getHeaders()['Location'] ?? null);
    }

    public function testApiRequiresSessionPermissionAndCsrf(): void
    {
        $pdo = $this->faultPdo();
        $database = new Database(null, $pdo);
        $customer = $this->account('customer');
        $staff = $this->account('staff');
        foreach ([
            [null, null, 401, 'unauthenticated'],
            [$customer, $customer['token'], 403, 'forbidden'],
            [$staff, null, 403, 'invalid_csrf'],
            [$staff, 'wrong-csrf', 403, 'invalid_csrf'],
        ] as [$account, $csrf, $status, $error]) {
            $request = $this->request('POST', $account, $csrf, ['token' => str_repeat('a', 43)]);
            $this->assertSame(['ok' => false, 'error' => $error], $this->json($this->dispatch($request, $database), $status));
        }
        $this->assertSame(0, $pdo->executeCount('/\btickets\b/i'));
    }

    public function testApiOutcomesAndStatusCodes(): void
    {
        $staff = $this->account('staff');
        $admin = $this->account('admin');
        $fixture = $this->confirmedBooking(seatCount: 2);
        [$ticket, $adminTicket] = $fixture['payload']['tickets'];
        foreach ([$ticket, $adminTicket] as $issued) {
            $this->auditTicketIds[] = $issued['ticketId'];
        }
        $booking = $fixture['booking'];
        $request = $this->request('POST', $staff, $staff['token'], ['token' => $ticket['rawToken']]);
        $tooEarly = $this->json($this->dispatch($request), 422);
        $this->assertSame('not_in_window', $tooEarly['result']);
        $this->assertArrayHasKey('windowOpensAtLocal', $tooEarly['ticket']);
        $this->openWindow((int) $booking['showtime_id']);

        $success = $this->json($this->dispatch($request), 200);
        $this->assertTrue($success['ok']);
        $this->assertSame('checked_in', $success['result']);
        $this->assertSame(
            ['seatCode', 'movieTitle', 'roomCode', 'startsAtLocal', 'bookingCodeShort', 'checkedInAtLocal'],
            array_keys($success['ticket'])
        );
        $this->assertSame(substr($booking['public_code'], 0, 8), $success['ticket']['bookingCodeShort']);
        $encoded = json_encode($success, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach ([$ticket['rawToken'], $booking['customer_name'], $booking['customer_email']] as $private) {
            $this->assertFalse(str_contains($encoded, $private), 'Phản hồi chứa thông tin riêng.');
        }
        $again = $this->json($this->dispatch($request), 409);
        $this->assertFalse($again['ok']);
        $this->assertSame('already_checked_in', $again['result']);
        $this->assertSame($success['ticket']['checkedInAtLocal'], $again['ticket']['checkedInAtLocal']);

        $adminRequest = $this->request('POST', $admin, $admin['token'], ['token' => $adminTicket['rawToken']]);
        $this->assertSame('checked_in', $this->json($this->dispatch($adminRequest), 200)['result']);
        $this->pdo->prepare("UPDATE tickets SET state = 'void' WHERE id = ?")->execute([$adminTicket['ticketId']]);
        $this->assertSame('ticket_void', $this->json($this->dispatch($adminRequest), 409)['result']);
        $unknown = $this->request('POST', $staff, $staff['token'], ['token' => str_repeat('a', 43)]);
        $this->assertSame(['ok' => false, 'result' => 'ticket_not_found'], $this->json($this->dispatch($unknown), 404));
    }

    public function testTokenInQueryIgnored(): void
    {
        $staff = $this->account('staff');
        $fixture = $this->confirmedBooking();
        $ticket = $fixture['payload']['tickets'][0];
        $this->auditTicketIds[] = $ticket['ticketId'];
        $this->openWindow((int) $fixture['booking']['showtime_id']);
        $request = $this->request('POST', $staff, $staff['token'], query: ['token' => $ticket['rawToken']]);
        $this->assertSame('ticket_not_found', $this->json($this->dispatch($request), 404)['result']);
        $row = $this->pdo->prepare('SELECT state FROM tickets WHERE id = ?');
        $row->execute([$ticket['ticketId']]);
        $this->assertSame('issued', $row->fetchColumn());
    }

    public function testServiceFailureIs503(): void
    {
        $account = $this->account('staff');
        $pdo = $this->faultPdo();
        $pdo->failExecute('/FROM tickets t\b.*FOR UPDATE/is', 1, 1205);
        $token = str_repeat('b', 43);
        $log = tempnam(sys_get_temp_dir(), 'm5c-route-');
        $this->assertIsString($log);
        $previous = ini_set('error_log', $log);
        $this->assertIsString($previous);
        try {
            $request = $this->request('POST', $account, $account['token'], ['token' => $token]);
            $response = $this->dispatch($request, new Database(null, $pdo));
            $this->assertSame(['ok' => false, 'result' => 'service_unavailable'], $this->json($response, 503));
            $this->assertSame(1, $pdo->executeCount('/\btickets\b/i'));
            $this->assertFalse($pdo->inTransaction());
            $this->assertMatchesRegularExpression('/\A\[[^\n]+\] \[staff\.checkin\] unavailable: PDOException\n\z/', file_get_contents($log));
        } finally {
            ini_set('error_log', $previous);
            unlink($log);
        }
    }

    private function json(Response $response, int $status): array
    {
        $this->assertSame($status, $response->getStatus());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);

        return json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function account(string $role): array
    {
        $id = $this->seedUserFixture('m5c-route-' . bin2hex(random_bytes(8)) . '@example.com', roleCode: $role);
        $this->trackUserId($id);
        $context = $this->context(new Database(null, $this->pdo));
        $session = $context->sessionManager->createSession($id, Request::forTest('GET', '/'));
        $this->trackSessionId($session['id']);

        return ['secret' => $session['secret'], 'token' => $context->csrf->getOrCreateToken($session['id'])];
    }

    private function request(
        string $method,
        ?array $account = null,
        ?string $csrf = null,
        array $post = [],
        array $query = []
    ): Request {
        return Request::forTest(
            $method,
            $method === 'GET' ? self::PAGE : self::API,
            query: $query,
            post: $post,
            server: $csrf === null ? [] : ['HTTP_X_CSRF_TOKEN' => $csrf],
            cookies: $account === null ? [] : ['cinema_session' => $account['secret']]
        );
    }

    private function context(Database $database): AppContext
    {
        return new AppContext(require dirname(__DIR__, 3) . '/config/cinema/app.php', $database);
    }

    private function dispatch(Request $request, ?Database $database = null): Response
    {
        $router = new Router();
        $register = require dirname(__DIR__, 3) . '/routes/legacy.php';
        $register($router, $this->context($database ?? new Database(null, $this->pdo)));
        $response = $router->dispatch($request);
        $this->assertInstanceOf(Response::class, $response);

        return $response;
    }

    private function openWindow(int $id): void
    {
        $this->pdo->prepare(
            'UPDATE showtimes SET starts_at = TIMESTAMPADD(MINUTE, 30, UTC_TIMESTAMP(6)),
                ends_at = TIMESTAMPADD(MINUTE, 90, UTC_TIMESTAMP(6)),
                occupied_until = TIMESTAMPADD(MINUTE, 100, UTC_TIMESTAMP(6)),
                sales_open_at = NULL, sales_close_at = NULL WHERE id = ?'
        )->execute([$id]);
    }

    private function faultPdo(): FaultInjectingPdo
    {
        $config = require dirname(__DIR__, 3) . '/config/cinema/database.php';
        $pdo = new FaultInjectingPdo(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $config['host'],
                $config['port'],
                $config['name'],
                $config['charset']
            ),
            $config['user'],
            $config['password']
        );
        $identity = $pdo->query('SELECT DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid')->fetch(PDO::FETCH_NUM);
        $this->assertSame(
            ['cinema_booking_test', 'cinema_app@%', '8.4.11', getenv('CINEMA_VERIFY_SERVER_UUID')],
            $identity
        );

        return $pdo;
    }
}
