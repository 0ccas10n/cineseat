<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm tra lát dọc publish suất qua route admin thật trên MySQL verify cô lập.
 */
final class AdminShowtimePublishTest extends TestCase
{
    use AuthFixtureTrait;

    private const PATH = '/api/admin/showtimes/publish';
    private const SERVER_UUID = '87542772-cf75-11f1-904b-4247dd0471a0';

    private Database $database;
    /** @var array<string,mixed> */
    private array $appConfig;
    /** @var array<string,list<int>> */
    private array $ids = [];
    /** @var array<string,int> */
    private array $baseline = [];
    private bool $identityVerified = false;

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('db', getenv('CINEMA_DB_HOST'));
        $this->assertSame('3306', getenv('CINEMA_DB_PORT'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $identity = $this->authPdo()->query(
            'SELECT @@server_uuid AS server_uuid, VERSION() AS version, DATABASE() AS database_name'
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(self::SERVER_UUID, $identity['server_uuid']);
        $this->assertSame('8.4.11', $identity['version']);
        $this->assertSame('cinema_booking_test', $identity['database_name']);

        $this->database = new Database(null, $this->authPdo());
        $this->appConfig = require dirname(__DIR__, 3) . '/config/app.php';
        $this->baseline = $this->rowCounts();
        $this->identityVerified = true;
    }

    protected function tearDown(): void
    {
        if (!$this->identityVerified) {
            return;
        }

        $this->deleteInventory();
        $this->cleanupTracked();
        foreach (['price_rules', 'showtimes', 'seats', 'seat_types', 'rooms', 'movies', 'cinemas'] as $table) {
            $this->deleteTracked($table);
        }
        $this->assertSame($this->baseline, $this->rowCounts(), 'Cleanup phải giữ nguyên dữ liệu có sẵn.');
    }

    public function testGuestCannotPublishShowtime(): void
    {
        $before = $this->showtimeAndInventoryCounts();

        $response = $this->dispatch(Request::forTest('POST', self::PATH));

        $this->assertJsonResponse($response, 401, ['ok' => false, 'error' => 'unauthenticated']);
        $this->assertSame($before, $this->showtimeAndInventoryCounts());
    }

    public function testCustomerCannotPublishShowtime(): void
    {
        $auth = $this->authenticatedFixture('customer');
        $before = $this->showtimeAndInventoryCounts();

        $response = $this->dispatch($this->request(['showtime_id' => '1'], $auth));

        $this->assertJsonResponse($response, 403, ['ok' => false, 'error' => 'forbidden']);
        $this->assertSame($before, $this->showtimeAndInventoryCounts());
    }

    public function testAdminWithInvalidCsrfCannotPublishShowtime(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $auth['token'] = 'wrong-token';
        $before = $this->showtimeAndInventoryCounts();

        $response = $this->dispatch($this->request(['showtime_id' => '1'], $auth));

        $this->assertJsonResponse($response, 403, ['ok' => false, 'error' => 'invalid_csrf']);
        $this->assertSame($before, $this->showtimeAndInventoryCounts());
    }

    /** @dataProvider invalidShowtimeIdProvider */
    public function testInvalidShowtimeIdReturns422WithoutChangingData(array $payload): void
    {
        $auth = $this->authenticatedFixture('admin');
        $before = $this->showtimeAndInventoryCounts();

        $response = $this->dispatch($this->request($payload, $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($before, $this->showtimeAndInventoryCounts());
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidShowtimeIdProvider(): array
    {
        return [
            'missing' => [[]],
            'array' => [['showtime_id' => ['1']]],
            'zero' => [['showtime_id' => '0']],
            'negative' => [['showtime_id' => '-1']],
            'decimal' => [['showtime_id' => '1.5']],
            'overflow' => [['showtime_id' => '999999999999999999999999999999']],
        ];
    }

    public function testUnknownShowtimeReturns404(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $before = $this->showtimeAndInventoryCounts();

        $response = $this->dispatch($this->request(['showtime_id' => (string) PHP_INT_MAX], $auth));

        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'showtime_not_found']);
        $this->assertSame($before, $this->showtimeAndInventoryCounts());
    }

    public function testInconsistentStateReturns409WithoutCreatingInventory(): void
    {
        $fixture = $this->makePublishableFixture();
        $this->authPdo()->prepare("UPDATE showtimes SET status = 'closed' WHERE id = ?")
            ->execute([$fixture['showtimeId']]);
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->request([
            'showtime_id' => (string) $fixture['showtimeId'],
        ], $auth));

        $this->assertJsonResponse(
            $response,
            409,
            ['ok' => false, 'error' => 'inconsistent_showtime_state']
        );
        $this->assertSame('closed', $this->showtimeStatus($fixture['showtimeId']));
        $this->assertSame([], $this->inventory($fixture['showtimeId']));
    }

    public function testAdminPublishesDraftAndCreatesSeatInventory(): void
    {
        $fixture = $this->makePublishableFixture();
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->request([
            'showtime_id' => (string) $fixture['showtimeId'],
        ], $auth));

        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'created',
            'showtime_id' => $fixture['showtimeId'],
            'status' => 'open',
            'total_seats' => 3,
        ]);
        $this->assertSame('open', $this->showtimeStatus($fixture['showtimeId']));
        $this->assertSame([
            ['code' => 'A1', 'status' => 'available', 'price_vnd' => 75000],
            ['code' => 'A2', 'status' => 'available', 'price_vnd' => 75000],
            ['code' => 'A3', 'status' => 'blocked', 'price_vnd' => 0],
        ], $this->inventory($fixture['showtimeId']));
    }

    public function testPublishReplayReturnsAlreadyOpenWithoutRewritingInventory(): void
    {
        $fixture = $this->makePublishableFixture();
        $auth = $this->authenticatedFixture('admin');
        $request = $this->request(['showtime_id' => (string) $fixture['showtimeId']], $auth);
        $first = $this->dispatch($request);
        $this->assertSame(200, $first->getStatus());
        $before = $this->inventory($fixture['showtimeId']);

        $response = $this->dispatch($request);

        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'already_open',
            'showtime_id' => $fixture['showtimeId'],
            'status' => 'open',
            'total_seats' => 3,
        ]);
        $this->assertSame($before, $this->inventory($fixture['showtimeId']));
        $this->assertSame('open', $this->showtimeStatus($fixture['showtimeId']));
    }

    public function testCommitOutcomeUnknownReturns503WithShowtimeIdWithoutRetrying(): void
    {
        $fixture = $this->makePublishableFixture();
        $auth = $this->authenticatedFixture('admin');
        $ackLost = new AdminShowtimePublishCommitSucceedsThenLosesAckPdo($this->databaseDsn());
        $database = new Database(null, $ackLost);

        $response = $this->dispatch($this->request([
            'showtime_id' => (string) $fixture['showtimeId'],
        ], $auth), $database);

        $this->assertJsonResponse($response, 503, [
            'ok' => false,
            'error' => 'commit_outcome_unknown',
            'showtime_id' => $fixture['showtimeId'],
        ]);
        $this->assertSame(1, $ackLost->commitAttempts);
        $this->assertTrue($ackLost->realCommitSucceeded);
        $this->assertSame('open', $this->showtimeStatus($fixture['showtimeId']));
        $this->assertCount(3, $this->inventory($fixture['showtimeId']));
        $this->assertStringNotContainsString(
            AdminShowtimePublishCommitSucceedsThenLosesAckPdo::MESSAGE_MARKER,
            $response->getBody()
        );
        $this->assertStringNotContainsString('commit_error', $response->getBody());
    }

    /** @return array{showtimeId:int} */
    private function makePublishableFixture(): array
    {
        $tag = bin2hex(random_bytes(6));
        $pdo = $this->authPdo();

        $pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute(['admin-pub-c-' . $tag, 'Admin Publish Test', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->trackId('cinemas');

        $pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 3, 1, 1)'
        )->execute([$cinemaId, 'admin-pub-r-' . $tag, 'Room ' . $tag]);
        $roomId = $this->trackId('rooms');

        $pdo->prepare('INSERT INTO seat_types (code, name, is_active) VALUES (?, ?, 1)')
            ->execute(['admin-pub-st-' . $tag, 'Ghế chuẩn']);
        $seatTypeId = $this->trackId('seat_types');

        $seatStmt = $pdo->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active)
             VALUES (?, ?, ?, "A", 1, ?, ?)'
        );
        foreach ([['A1', 1, 1], ['A2', 2, 1], ['A3', 3, 0]] as [$code, $column, $active]) {
            $seatStmt->execute([$roomId, $seatTypeId, $code, $column, $active]);
            $this->trackId('seats');
        }

        $pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, "published")'
        )->execute(['admin-pub-m-' . $tag, 'Phim ' . $tag]);
        $movieId = $this->trackId('movies');

        $now = new DateTimeImmutable(
            (string) $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn(),
            new DateTimeZone('UTC')
        );
        $startsAt = $now->modify('+3 days');
        $endsAt = $startsAt->modify('+2 hours');
        $pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, cleanup_minutes, format, language, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 120, 15, "2D", "vi", "draft")'
        )->execute([
            $movieId,
            $roomId,
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($endsAt->modify('+15 minutes')),
            $this->at($now->modify('-1 hour')),
            $this->at($startsAt->modify('-1 hour')),
            'Phim ' . $tag,
        ]);
        $showtimeId = $this->trackId('showtimes');

        $pdo->prepare(
            'INSERT INTO price_rules (cinema_id, seat_type_id, format, price_vnd, priority, is_active)
             VALUES (?, ?, "2D", 75000, 0, 1)'
        )->execute([$cinemaId, $seatTypeId]);
        $this->trackId('price_rules');

        return ['showtimeId' => $showtimeId];
    }

    private function trackId(string $table): int
    {
        $id = (int) $this->authPdo()->lastInsertId();
        $this->ids[$table][] = $id;
        return $id;
    }

    private function at(DateTimeImmutable $value): string
    {
        return $value->format('Y-m-d H:i:s.u');
    }

    /** @param array{secret:string,token:string} $auth */
    private function request(array $payload, array $auth): Request
    {
        return Request::forTest(
            'POST',
            self::PATH,
            post: $payload + ['_csrf_token' => $auth['token']],
            cookies: ['cinema_session' => $auth['secret']]
        );
    }

    private function authenticatedFixture(string $roleCode): array
    {
        $userId = $this->seedUserFixture(
            'admin-publish-' . bin2hex(random_bytes(12)) . '@example.com',
            roleCode: $roleCode
        );
        $this->trackUserId($userId);
        $context = new AppContext($this->appConfig, $this->database);
        $session = $context->sessionManager->createSession(
            $userId,
            Request::forTest('POST', self::PATH)
        );
        $this->trackSessionId($session['id']);

        return [
            'secret' => $session['secret'],
            'token' => $context->csrf->getOrCreateToken($session['id']),
        ];
    }

    private function dispatch(Request $request, ?Database $database = null): Response
    {
        $context = new AppContext($this->appConfig, $database ?? $this->database);
        $router = new Router();
        $registerRoutes = require dirname(__DIR__, 3) . '/routes/web.php';
        $registerRoutes($router, $context);
        $response = $router->dispatch($request);
        $this->assertInstanceOf(Response::class, $response);

        return $context->attachSessionCookie($response);
    }

    private function assertJsonResponse(Response $response, int $status, array $expected): void
    {
        $this->assertSame($status, $response->getStatus());
        $this->assertSame(
            'application/json; charset=utf-8',
            $response->getHeaders()['Content-Type'] ?? null
        );
        $this->assertSame($expected, json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    private function showtimeStatus(int $showtimeId): string
    {
        $stmt = $this->authPdo()->prepare('SELECT status FROM showtimes WHERE id = ?');
        $stmt->execute([$showtimeId]);
        return (string) $stmt->fetchColumn();
    }

    /** @return list<array{code:string,status:string,price_vnd:int}> */
    private function inventory(int $showtimeId): array
    {
        $stmt = $this->authPdo()->prepare(
            'SELECT seat_code_snapshot AS code, status, price_vnd
             FROM showtime_seats
             WHERE showtime_id = ?
             ORDER BY col_index_snapshot ASC'
        );
        $stmt->execute([$showtimeId]);

        return array_map(
            static fn(array $row): array => [
                'code' => (string) $row['code'],
                'status' => (string) $row['status'],
                'price_vnd' => (int) $row['price_vnd'],
            ],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array{showtimes:int,showtime_seats:int} */
    private function showtimeAndInventoryCounts(): array
    {
        return [
            'showtimes' => (int) $this->authPdo()->query('SELECT COUNT(*) FROM showtimes')->fetchColumn(),
            'showtime_seats' => (int) $this->authPdo()->query('SELECT COUNT(*) FROM showtime_seats')->fetchColumn(),
        ];
    }

    private function deleteInventory(): void
    {
        $showtimeIds = $this->ids['showtimes'] ?? [];
        if ($showtimeIds === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($showtimeIds), '?'));
        $this->authPdo()->prepare(
            "DELETE FROM showtime_seats WHERE showtime_id IN ({$placeholders})"
        )->execute($showtimeIds);
    }

    private function deleteTracked(string $table): void
    {
        $ids = $this->ids[$table] ?? [];
        if ($ids === []) {
            return;
        }
        $this->assertContains(
            $table,
            ['price_rules', 'showtimes', 'seats', 'seat_types', 'rooms', 'movies', 'cinemas']
        );
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $this->authPdo()->prepare("DELETE FROM {$table} WHERE id IN ({$placeholders})")->execute($ids);
    }

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (
            [
                'users', 'user_roles', 'user_sessions', 'cinemas', 'rooms', 'seat_types',
                'seats', 'movies', 'showtimes', 'price_rules', 'showtime_seats',
            ] as $table
        ) {
            $counts[$table] = (int) $this->authPdo()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }
        return $counts;
    }

    private function databaseDsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT')
        );
    }
}

/** PDO seam commit thật rồi mô phỏng client mất ACK, không đổi production code. */
final class AdminShowtimePublishCommitSucceedsThenLosesAckPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin showtime publish simulated lost commit acknowledgement';

    public bool $realCommitSucceeded = false;
    public int $commitAttempts = 0;

    public function __construct(string $dsn)
    {
        parent::__construct(
            $dsn,
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    #[\ReturnTypeWillChange]
    public function commit(): bool
    {
        $this->commitAttempts++;
        parent::commit();
        $this->realCommitSucceeded = true;

        throw new PDOException(self::MESSAGE_MARKER);
    }
}
