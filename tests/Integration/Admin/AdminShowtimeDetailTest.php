<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm tra API admin đọc chi tiết suất qua production route và MySQL verify.
 */
final class AdminShowtimeDetailTest extends TestCase
{
    use AuthFixtureTrait;

    private const PATH = '/api/admin/showtimes/detail';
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

        try {
            $this->deleteInventoryForTrackedShowtimes();
            foreach (['showtimes', 'seats', 'seat_types', 'movies', 'rooms', 'cinemas'] as $table) {
                $this->deleteTracked($table);
            }
        } finally {
            // Auth phải được dọn kể cả khi cleanup fixture lịch gặp lỗi FK.
            $this->cleanupTracked();
        }
        $this->assertSame($this->baseline, $this->rowCounts(), 'Cleanup phải giữ nguyên dữ liệu có sẵn.');
    }

    public function testGuestCannotReadShowtimeDetail(): void
    {
        $this->assertJsonResponse(
            $this->dispatch(Request::forTest('GET', self::PATH, ['showtime_id' => '1'])),
            401,
            ['ok' => false, 'error' => 'unauthenticated']
        );
    }

    public function testCustomerCannotReadShowtimeDetail(): void
    {
        $auth = $this->authenticatedFixture('customer');

        $this->assertJsonResponse(
            $this->dispatch($this->request(['showtime_id' => '1'], $auth['secret'])),
            403,
            ['ok' => false, 'error' => 'forbidden']
        );
    }

    public function testAdminReadsCancelledShowtimeWithUtcWhitelistWithoutCsrfOrWrites(): void
    {
        $fixture = $this->makeDetailFixture();
        $auth = $this->authenticatedFixture('admin');
        $beforeShowtimes = $this->showtimeRows($fixture['showtimeIds']);
        $beforeInventory = $this->inventoryRows($fixture['showtimeIds']);
        $beforeInventoryCount = $this->inventoryCount();
        $this->assertCount(1, $beforeInventory, 'Fixture inventory phải không rỗng trước GET.');

        $response = $this->dispatch($this->request([
            'showtime_id' => (string) $fixture['cancelledShowtimeId'],
        ], $auth['secret']));

        $this->assertSame(200, $response->getStatus());
        $payload = $this->jsonBody($response);
        $this->assertTrue($payload['ok']);
        $this->assertSame([
            'id', 'movie_id', 'movie_title_snapshot', 'room_id', 'cinema_name', 'room_code',
            'starts_at', 'ends_at', 'occupied_until', 'sales_open_at', 'sales_close_at',
            'format', 'language', 'status', 'updated_at', 'duration_minutes_snapshot',
            'cleanup_minutes', 'layout_version', 'created_at',
        ], array_keys($payload['showtime']));
        $this->assertSame([
            'id' => $fixture['cancelledShowtimeId'],
            'movie_id' => $fixture['movieId'],
            'movie_title_snapshot' => 'Phim snapshot <detail>',
            'room_id' => $fixture['roomId'],
            'cinema_name' => 'Admin Detail Cinema',
            'room_code' => $fixture['roomCode'],
            'starts_at' => '2099-02-02T12:00:00.123456Z',
            'ends_at' => '2099-02-02T14:03:00.123456Z',
            'occupied_until' => '2099-02-02T14:20:00.123456Z',
            'sales_open_at' => '2099-01-01T00:00:00.654321Z',
            'sales_close_at' => '2099-02-02T11:30:00.123456Z',
            'format' => 'IMAX',
            'language' => 'en',
            'status' => 'cancelled',
            'updated_at' => '2099-01-03T04:05:06.654321Z',
            'duration_minutes_snapshot' => 123,
            'cleanup_minutes' => 17,
            'layout_version' => 7,
            'created_at' => '2099-01-02T03:04:05.123456Z',
        ], $payload['showtime']);

        $this->assertSame($beforeShowtimes, $this->showtimeRows($fixture['showtimeIds']));
        $this->assertSame($beforeInventory, $this->inventoryRows($fixture['showtimeIds']));
        $this->assertSame($beforeInventoryCount, $this->inventoryCount());
    }

    public function testAdminReadsDraftAndPreservesNullableTimestamps(): void
    {
        $fixture = $this->makeDetailFixture();
        $auth = $this->authenticatedFixture('admin');

        $payload = $this->jsonBody($this->dispatch($this->request([
            'showtime_id' => (string) $fixture['draftShowtimeId'],
        ], $auth['secret'])));

        $this->assertTrue($payload['ok']);
        $this->assertSame('draft', $payload['showtime']['status']);
        $this->assertNull($payload['showtime']['sales_open_at']);
        $this->assertNull($payload['showtime']['sales_close_at']);
        $this->assertNull($payload['showtime']['created_at']);
        $this->assertNull($payload['showtime']['updated_at']);
        $this->assertSame(7, $payload['showtime']['layout_version']);
    }

    #[DataProvider('invalidShowtimeIdProvider')]
    public function testInvalidShowtimeIdReturns400(array $query): void
    {
        $auth = $this->authenticatedFixture('admin');

        $this->assertJsonResponse(
            $this->dispatch($this->request($query, $auth['secret'])),
            400,
            ['ok' => false, 'error' => 'invalid_request']
        );
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidShowtimeIdProvider(): array
    {
        return [
            'missing' => [[]],
            'array' => [['showtime_id' => ['1']]],
            'integer value' => [['showtime_id' => 1]],
            'empty' => [['showtime_id' => '']],
            'zero' => [['showtime_id' => '0']],
            'negative' => [['showtime_id' => '-1']],
            'decimal' => [['showtime_id' => '1.5']],
            'scientific' => [['showtime_id' => '1e3']],
            'leading zero' => [['showtime_id' => '01']],
            'overflow' => [['showtime_id' => '999999999999999999999999999999']],
        ];
    }

    public function testMissingShowtimeReturns404(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $this->assertJsonResponse(
            $this->dispatch($this->request(['showtime_id' => (string) PHP_INT_MAX], $auth['secret'])),
            404,
            ['ok' => false, 'error' => 'showtime_not_found']
        );
    }

    public function testDetailPersistenceFailureReturnsSafe503(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $fault = new AdminShowtimeDetailFailingPdo($this->databaseDsn());

        $response = $this->dispatch(
            $this->request(['showtime_id' => '1'], $auth['secret']),
            new Database(null, $fault)
        );

        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $fault->triggerCount);
        $this->assertStringNotContainsString(AdminShowtimeDetailFailingPdo::MESSAGE_MARKER, $response->getBody());
        $this->assertStringNotContainsString('SELECT', $response->getBody());
    }

    /** @return array{showtimeIds:list<int>,draftShowtimeId:int,cancelledShowtimeId:int,movieId:int,roomId:int,roomCode:string} */
    private function makeDetailFixture(): array
    {
        $tag = bin2hex(random_bytes(6));
        $pdo = $this->authPdo();
        $pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute(['admin-detail-c-' . $tag, 'Admin Detail Cinema', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->trackId('cinemas');

        $roomCode = 'admin-detail-r-' . $tag;
        $pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 7, 1)'
        )->execute([$cinemaId, $roomCode, 'Admin Detail Room']);
        $roomId = $this->trackId('rooms');

        $pdo->prepare('INSERT INTO seat_types (code, name, is_active) VALUES (?, ?, 1)')
            ->execute(['admin-detail-st-' . $tag, 'Admin Detail Seat Type']);
        $seatTypeId = $this->trackId('seat_types');

        $pdo->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active,
                                created_at, updated_at)
             VALUES (?, ?, ?, "A", 1, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([$roomId, $seatTypeId, 'A1']);
        $seatId = $this->trackId('seats');

        $pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 123, "published")'
        )->execute(['admin-detail-m-' . $tag, 'Current title must not leak']);
        $movieId = $this->trackId('movies');

        $stmt = $pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                                    format, language, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 123, 17, 7, "IMAX", "en", ?, ?, ?)'
        );
        $stmt->execute([
            $movieId,
            $roomId,
            '2099-02-01 12:00:00.123456',
            '2099-02-01 14:03:00.123456',
            '2099-02-01 14:20:00.123456',
            null,
            null,
            'Phim snapshot <detail>',
            'draft',
            null,
            null,
        ]);
        $draftShowtimeId = $this->trackId('showtimes');

        $stmt->execute([
            $movieId,
            $roomId,
            '2099-02-02 12:00:00.123456',
            '2099-02-02 14:03:00.123456',
            '2099-02-02 14:20:00.123456',
            '2099-01-01 00:00:00.654321',
            '2099-02-02 11:30:00.123456',
            'Phim snapshot <detail>',
            'cancelled',
            '2099-01-02 03:04:05.123456',
            '2099-01-03 04:05:06.654321',
        ]);
        $cancelledShowtimeId = $this->trackId('showtimes');

        $pdo->prepare(
            'INSERT INTO showtime_seats (
                 showtime_id, seat_id, room_id, seat_type_id,
                 seat_code_snapshot, row_label_snapshot, col_index_snapshot, row_index_snapshot,
                 seat_type_snapshot, price_vnd, status, hold_id, booking_id, expires_at,
                 version, created_at, updated_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 99000, "available", NULL, NULL, NULL, 4, ?, ?)'
        )->execute([
            $cancelledShowtimeId,
            $seatId,
            $roomId,
            $seatTypeId,
            'A1',
            'A',
            1,
            1,
            'Admin Detail Seat Type',
            '2099-01-04 05:06:07.123456',
            '2099-01-05 06:07:08.654321',
        ]);

        return [
            'showtimeIds' => [$draftShowtimeId, $cancelledShowtimeId],
            'draftShowtimeId' => $draftShowtimeId,
            'cancelledShowtimeId' => $cancelledShowtimeId,
            'movieId' => $movieId,
            'roomId' => $roomId,
            'roomCode' => $roomCode,
        ];
    }

    /** @param array<string,mixed> $query */
    private function request(array $query, string $secret): Request
    {
        return Request::forTest(
            'GET',
            self::PATH,
            query: $query,
            cookies: ['cinema_session' => $secret]
        );
    }

    /** @return array{secret:string} */
    private function authenticatedFixture(string $roleCode): array
    {
        $userId = $this->seedUserFixture(
            'admin-detail-' . bin2hex(random_bytes(12)) . '@example.com',
            roleCode: $roleCode
        );
        $this->trackUserId($userId);
        $context = new AppContext($this->appConfig, $this->database);
        $session = $context->sessionManager->createSession(
            $userId,
            Request::forTest('GET', self::PATH)
        );
        $this->trackSessionId($session['id']);

        return ['secret' => $session['secret']];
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

    /** @param array<string,mixed> $expected */
    private function assertJsonResponse(Response $response, int $status, array $expected): void
    {
        $this->assertSame($status, $response->getStatus());
        $this->assertSame($expected, $this->jsonBody($response));
    }

    /** @return array<string,mixed> */
    private function jsonBody(Response $response): array
    {
        $this->assertSame(
            'application/json; charset=utf-8',
            $response->getHeaders()['Content-Type'] ?? null
        );
        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function trackId(string $table): int
    {
        $id = (int) $this->authPdo()->lastInsertId();
        $this->ids[$table][] = $id;
        return $id;
    }

    private function deleteTracked(string $table): void
    {
        $ids = $this->ids[$table] ?? [];
        if ($ids === []) {
            return;
        }
        $this->assertContains($table, ['showtimes', 'seats', 'seat_types', 'movies', 'rooms', 'cinemas']);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $this->authPdo()->prepare("DELETE FROM {$table} WHERE id IN ({$placeholders})")->execute($ids);
    }

    private function deleteInventoryForTrackedShowtimes(): void
    {
        $ids = $this->ids['showtimes'] ?? [];
        if ($ids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $this->authPdo()->prepare(
            "DELETE FROM showtime_seats WHERE showtime_id IN ({$placeholders})"
        )->execute($ids);
    }

    /** @param list<int> $ids @return list<array<string,mixed>> */
    private function showtimeRows(array $ids): array
    {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->authPdo()->prepare(
            "SELECT * FROM showtimes WHERE id IN ({$placeholders}) ORDER BY id ASC"
        );
        $stmt->execute($ids);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<int> $showtimeIds @return list<array<string,mixed>> */
    private function inventoryRows(array $showtimeIds): array
    {
        $placeholders = implode(',', array_fill(0, count($showtimeIds), '?'));
        $stmt = $this->authPdo()->prepare(
            "SELECT showtime_id, seat_id, room_id, seat_type_id,
                    seat_code_snapshot, row_label_snapshot, col_index_snapshot, row_index_snapshot,
                    seat_type_snapshot, price_vnd, status, hold_id, booking_id, expires_at,
                    version, created_at, updated_at
             FROM showtime_seats
             WHERE showtime_id IN ({$placeholders})
             ORDER BY showtime_id ASC, seat_id ASC"
        );
        $stmt->execute($showtimeIds);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function inventoryCount(): int
    {
        return (int) $this->authPdo()->query('SELECT COUNT(*) FROM showtime_seats')->fetchColumn();
    }

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (
            [
                'users', 'user_roles', 'user_sessions', 'cinemas', 'rooms', 'seat_types',
                'seats', 'movies', 'showtimes', 'showtime_seats',
            ]
            as $table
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

/** PDO test double chỉ ném tại SELECT detail; guard vẫn dùng DB thật. */
final class AdminShowtimeDetailFailingPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin showtime detail simulated persistence failure';

    public int $triggerCount = 0;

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
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $sql = strtolower(preg_replace('/\s+/', ' ', trim($query)) ?? $query);
        if (str_starts_with($sql, 'select s.id, s.movie_id, s.movie_title_snapshot')) {
            $this->triggerCount++;
            throw new PDOException(self::MESSAGE_MARKER . ': SELECT showtime detail');
        }

        return parent::prepare($query, $options);
    }
}
