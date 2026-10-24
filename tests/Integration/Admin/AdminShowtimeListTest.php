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
 * Kiểm tra API admin đọc danh sách suất qua production route và MySQL verify.
 */
final class AdminShowtimeListTest extends TestCase
{
    use AuthFixtureTrait;

    private const PATH = '/api/admin/showtimes';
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
            // User/session độc lập với fixture lịch nhưng vẫn phải được dọn nếu cleanup lịch ném lỗi.
            $this->cleanupTracked();
        }
        $this->assertSame($this->baseline, $this->rowCounts(), 'Cleanup phải giữ nguyên dữ liệu có sẵn.');
    }

    public function testGuestCannotListShowtimes(): void
    {
        $this->assertJsonResponse(
            $this->dispatch(Request::forTest('GET', self::PATH)),
            401,
            ['ok' => false, 'error' => 'unauthenticated']
        );
    }

    public function testCustomerCannotListShowtimes(): void
    {
        $auth = $this->authenticatedFixture('customer');

        $this->assertJsonResponse(
            $this->dispatch($this->request([], $auth['secret'])),
            403,
            ['ok' => false, 'error' => 'forbidden']
        );
    }

    public function testAdminListsEveryStatusWithUtcWhitelistWithoutCsrfOrWrites(): void
    {
        $fixture = $this->makeListFixture();
        $auth = $this->authenticatedFixture('admin');
        $beforeRows = $this->showtimeRows($fixture['showtimeIds']);
        $beforeInventoryRows = $this->inventoryRows($fixture['showtimeIds']);
        $beforeInventoryCount = $this->inventoryCount();
        $this->assertCount(1, $beforeInventoryRows, 'Fixture inventory phải không rỗng trước GET.');

        $response = $this->dispatch($this->request([], $auth['secret']));

        $this->assertSame(200, $response->getStatus());
        $payload = $this->jsonBody($response);
        $this->assertTrue($payload['ok']);
        $this->assertSame(['page' => 1, 'per_page' => 20, 'has_more' => false], $payload['pagination']);

        $items = array_values(array_filter(
            $payload['items'],
            static fn(array $item): bool => in_array($item['id'], $fixture['showtimeIds'], true)
        ));
        $this->assertSame(array_reverse($fixture['showtimeIds']), array_column($items, 'id'));
        $this->assertSame(
            ['completed', 'cancelled', 'closed', 'open', 'draft'],
            array_column($items, 'status')
        );
        $this->assertSame([
            'id', 'movie_id', 'movie_title_snapshot', 'room_id', 'cinema_name', 'room_code',
            'starts_at', 'ends_at', 'occupied_until', 'sales_open_at', 'sales_close_at',
            'format', 'language', 'status', 'updated_at',
        ], array_keys($items[0]));
        $this->assertSame('Phim snapshot <list>', $items[0]['movie_title_snapshot']);
        $this->assertSame('2099-01-05T12:00:00.123456Z', $items[0]['starts_at']);
        $this->assertSame('2099-01-05T14:00:00.123456Z', $items[0]['ends_at']);
        $this->assertSame('2099-01-05T14:15:00.123456Z', $items[0]['occupied_until']);
        $this->assertNull($items[0]['sales_open_at']);
        $this->assertNull($items[0]['sales_close_at']);
        $this->assertNull($items[0]['updated_at']);

        $this->assertSame($beforeRows, $this->showtimeRows($fixture['showtimeIds']));
        $this->assertSame($beforeInventoryRows, $this->inventoryRows($fixture['showtimeIds']));
        $this->assertSame($beforeInventoryCount, $this->inventoryCount());
    }

    public function testPaginationUsesStableOrderAndDropsProbeRow(): void
    {
        $fixture = $this->makeListFixture();
        $auth = $this->authenticatedFixture('admin');

        $first = $this->jsonBody($this->dispatch($this->request([
            'page' => '1',
            'per_page' => '2',
        ], $auth['secret'])));
        $second = $this->jsonBody($this->dispatch($this->request([
            'page' => '2',
            'per_page' => '2',
        ], $auth['secret'])));

        $this->assertSame(array_slice(array_reverse($fixture['showtimeIds']), 0, 2), array_column($first['items'], 'id'));
        $this->assertSame(['page' => 1, 'per_page' => 2, 'has_more' => true], $first['pagination']);
        $this->assertSame(array_slice(array_reverse($fixture['showtimeIds']), 2, 2), array_column($second['items'], 'id'));
        $this->assertSame(['page' => 2, 'per_page' => 2, 'has_more' => true], $second['pagination']);
    }

    public function testPageBeyondDataReturnsEmptyItems(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $payload = $this->jsonBody($this->dispatch($this->request([
            'page' => '1000000',
            'per_page' => '100',
        ], $auth['secret'])));

        $this->assertSame([], $payload['items']);
        $this->assertSame(['page' => 1000000, 'per_page' => 100, 'has_more' => false], $payload['pagination']);
    }

    #[DataProvider('invalidPaginationProvider')]
    public function testInvalidPaginationReturns400(array $query): void
    {
        $auth = $this->authenticatedFixture('admin');

        $this->assertJsonResponse(
            $this->dispatch($this->request($query, $auth['secret'])),
            400,
            ['ok' => false, 'error' => 'invalid_request']
        );
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidPaginationProvider(): array
    {
        return [
            'page array' => [['page' => ['1']]],
            'page zero' => [['page' => '0']],
            'page negative' => [['page' => '-1']],
            'page decimal' => [['page' => '1.5']],
            'page scientific' => [['page' => '1e3']],
            'page leading zero' => [['page' => '01']],
            'page overflow' => [['page' => '999999999999999999999999999999']],
            'per page array' => [['per_page' => ['20']]],
            'per page zero' => [['per_page' => '0']],
            'per page decimal' => [['per_page' => '2.5']],
            'per page scientific' => [['per_page' => '2e1']],
            'per page overflow' => [['per_page' => '101']],
            'offset overflow' => [['page' => (string) PHP_INT_MAX, 'per_page' => '100']],
        ];
    }

    public function testListPersistenceFailureReturnsSafe503(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $fault = new AdminShowtimeListFailingPdo($this->databaseDsn());

        $response = $this->dispatch(
            $this->request([], $auth['secret']),
            new Database(null, $fault)
        );

        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $fault->triggerCount);
        $this->assertStringNotContainsString(AdminShowtimeListFailingPdo::MESSAGE_MARKER, $response->getBody());
        $this->assertStringNotContainsString('SELECT', $response->getBody());
    }

    /** @return array{showtimeIds:list<int>} */
    private function makeListFixture(): array
    {
        $tag = bin2hex(random_bytes(6));
        $pdo = $this->authPdo();
        $pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute(['admin-list-c-' . $tag, 'Admin List Cinema', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->trackId('cinemas');

        $pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 1, 1)'
        )->execute([$cinemaId, 'admin-list-r-' . $tag, 'Admin List Room']);
        $roomId = $this->trackId('rooms');

        $pdo->prepare('INSERT INTO seat_types (code, name, is_active) VALUES (?, ?, 1)')
            ->execute(['admin-list-st-' . $tag, 'Admin List Seat Type']);
        $seatTypeId = $this->trackId('seat_types');

        $pdo->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active,
                                created_at, updated_at)
             VALUES (?, ?, ?, "A", 1, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([$roomId, $seatTypeId, 'A1']);
        $seatId = $this->trackId('seats');

        $pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, "published")'
        )->execute(['admin-list-m-' . $tag, 'Current title must not leak']);
        $movieId = $this->trackId('movies');

        $stmt = $pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, cleanup_minutes, format, language, status,
                                    created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 120, 15, "2D", "vi", ?, UTC_TIMESTAMP(6), ?)'
        );
        $statuses = ['draft', 'open', 'closed', 'cancelled', 'completed'];
        foreach ($statuses as $index => $status) {
            // Hai suất đầu cùng giờ để chứng minh tie-break `id DESC`.
            $day = $index < 2 ? 1 : $index + 1;
            $prefix = sprintf('2099-01-%02d', $day);
            $nullable = $status === 'completed';
            $stmt->execute([
                $movieId,
                $roomId,
                $prefix . ' 12:00:00.123456',
                $prefix . ' 14:00:00.123456',
                $prefix . ' 14:15:00.123456',
                $nullable ? null : '2098-12-01 00:00:00.654321',
                $nullable ? null : $prefix . ' 11:30:00.123456',
                'Phim snapshot <list>',
                $status,
                $nullable ? null : '2098-12-02 03:04:05.654321',
            ]);
            $this->trackId('showtimes');
        }

        $pdo->prepare(
            'INSERT INTO showtime_seats (
                 showtime_id, seat_id, room_id, seat_type_id,
                 seat_code_snapshot, row_label_snapshot, col_index_snapshot, seat_type_snapshot,
                 price_vnd, status, hold_id, booking_id, expires_at, version, created_at, updated_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 75000, "available", NULL, NULL, NULL, 3, ?, ?)'
        )->execute([
            $this->ids['showtimes'][1],
            $seatId,
            $roomId,
            $seatTypeId,
            'A1',
            'A',
            1,
            'Admin List Seat Type',
            '2098-12-03 04:05:06.123456',
            '2098-12-04 05:06:07.654321',
        ]);

        return ['showtimeIds' => $this->ids['showtimes']];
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
            'admin-list-' . bin2hex(random_bytes(12)) . '@example.com',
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
        $showtimeIds = $this->ids['showtimes'] ?? [];
        if ($showtimeIds === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($showtimeIds), '?'));
        $this->authPdo()->prepare(
            "DELETE FROM showtime_seats WHERE showtime_id IN ({$placeholders})"
        )->execute($showtimeIds);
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
                    seat_code_snapshot, row_label_snapshot, col_index_snapshot, seat_type_snapshot,
                    price_vnd, status, hold_id, booking_id, expires_at, version, created_at, updated_at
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

/** PDO test double chỉ ném tại SELECT danh sách; guard vẫn dùng DB thật. */
final class AdminShowtimeListFailingPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin showtime list simulated persistence failure';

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
            throw new PDOException(self::MESSAGE_MARKER . ': SELECT showtimes');
        }

        return parent::prepare($query, $options);
    }
}
