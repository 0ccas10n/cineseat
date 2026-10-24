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
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm tra lát dọc tạo draft qua route admin thật trên MySQL verify cô lập.
 */
final class AdminShowtimeCreateTest extends TestCase
{
    use AuthFixtureTrait;

    private const PATH = '/api/admin/showtimes';
    private const SERVER_UUID = '87542772-cf75-11f1-904b-4247dd0471a0';

    private Database $database;
    /** @var array<string,mixed> */
    private array $appConfig;
    /** @var list<int> */
    private array $cinemaIds = [];
    /** @var list<int> */
    private array $roomIds = [];
    /** @var list<int> */
    private array $movieIds = [];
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

        if ($this->roomIds !== []) {
            $placeholders = implode(',', array_fill(0, count($this->roomIds), '?'));
            $showtimeIds = $this->authPdo()->prepare(
                "SELECT id FROM showtimes WHERE room_id IN ({$placeholders})"
            );
            $showtimeIds->execute($this->roomIds);
            $ids = array_map('intval', $showtimeIds->fetchAll(PDO::FETCH_COLUMN));
            if ($ids !== []) {
                $showtimePlaceholders = implode(',', array_fill(0, count($ids), '?'));
                $this->authPdo()->prepare(
                    "DELETE FROM showtime_seats WHERE showtime_id IN ({$showtimePlaceholders})"
                )->execute($ids);
                $this->authPdo()->prepare(
                    "DELETE FROM showtimes WHERE id IN ({$showtimePlaceholders})"
                )->execute($ids);
            }
        }

        $this->cleanupTracked();
        $this->deleteTracked('movies', $this->movieIds);
        $this->deleteTracked('rooms', $this->roomIds);
        $this->deleteTracked('cinemas', $this->cinemaIds);
        $this->assertSame($this->baseline, $this->rowCounts(), 'Cleanup phải giữ nguyên dữ liệu có sẵn.');
    }

    public function testGuestCannotCreateDraft(): void
    {
        $before = $this->countShowtimes();
        $response = $this->dispatch(Request::forTest('POST', self::PATH));

        $this->assertJsonResponse($response, 401, ['ok' => false, 'error' => 'unauthenticated']);
        $this->assertSame($before, $this->countShowtimes());
    }

    public function testCustomerCannotCreateDraft(): void
    {
        $fixture = $this->makeSchedulingFixture();
        $auth = $this->authenticatedFixture('customer');
        $before = $this->countDraftsForRoom($fixture['roomId']);

        $response = $this->dispatch($this->request($this->validPayload($fixture), $auth));

        $this->assertJsonResponse($response, 403, ['ok' => false, 'error' => 'forbidden']);
        $this->assertSame($before, $this->countDraftsForRoom($fixture['roomId']));
    }

    public function testAdminWithInvalidCsrfCannotCreateDraft(): void
    {
        $fixture = $this->makeSchedulingFixture();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->countDraftsForRoom($fixture['roomId']);
        $auth['token'] = 'wrong-token';

        $response = $this->dispatch($this->request($this->validPayload($fixture), $auth));

        $this->assertJsonResponse($response, 403, ['ok' => false, 'error' => 'invalid_csrf']);
        $this->assertSame($before, $this->countDraftsForRoom($fixture['roomId']));
    }

    public function testInvalidInputReturns422WithoutCreatingDraft(): void
    {
        $fixture = $this->makeSchedulingFixture();
        $auth = $this->authenticatedFixture('admin');
        $payload = $this->validPayload($fixture);
        $payload['movie_id'] = 'not-an-id';
        $before = $this->countDraftsForRoom($fixture['roomId']);

        $response = $this->dispatch($this->request($payload, $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($before, $this->countDraftsForRoom($fixture['roomId']));
    }

    public function testInvalidSalesWindowReturnsInvalidShowtime422WithoutCreatingDraft(): void
    {
        $fixture = $this->makeSchedulingFixture();
        $auth = $this->authenticatedFixture('admin');
        $payload = $this->validPayload($fixture);
        $payload['sales_open_at'] = $payload['sales_close_at'];
        $before = $this->countDraftsForRoom($fixture['roomId']);

        // Kiểm chứng đúng lý do từ chối trước khi kiểm mapping HTTP với cùng payload.
        try {
            (new \App\Services\ShowtimeCreator($this->database))->createDraft(
                $fixture['movieId'],
                $fixture['roomId'],
                new DateTimeImmutable($payload['starts_at']),
                new DateTimeImmutable($payload['sales_open_at']),
                new DateTimeImmutable($payload['sales_close_at']),
                $payload['format'],
                $payload['language'],
                (int) $payload['cleanup_minutes']
            );
            $this->fail('Creator phải từ chối cửa sổ bán có hai mốc bằng nhau.');
        } catch (\App\Services\CreateShowtimeException $e) {
            $this->assertSame(\App\Services\CreateShowtimeException::INVALID_TIME_WINDOW, $e->reason());
            $this->assertArrayHasKey('sales_open_at', $e->context());
            $this->assertSame($e->context()['sales_open_at'], $e->context()['sales_close_at']);
        }
        $this->assertSame($before, $this->countDraftsForRoom($fixture['roomId']));

        $response = $this->dispatch($this->request($payload, $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_showtime']);
        $this->assertSame($before, $this->countDraftsForRoom($fixture['roomId']));
    }

    /**
     * @dataProvider validRfc3339Provider
     */
    public function testValidRfc3339PreservesTheRepresentedInstant(
        string $startsAt,
        string $expectedUtc
    ): void {
        $fixture = $this->makeSchedulingFixture();
        $auth = $this->authenticatedFixture('admin');
        $payload = $this->validPayload($fixture);
        $payload['starts_at'] = $startsAt;
        $payload['sales_open_at'] = '2099-06-14T00:00:00Z';
        $payload['sales_close_at'] = '2099-06-15T19:00:00Z';

        $response = $this->dispatch($this->request($payload, $auth));

        $this->assertSame(201, $response->getStatus());
        $showtimeId = $this->decode($response)['showtime_id'] ?? null;
        $this->assertIsInt($showtimeId);
        $this->assertSame($expectedUtc, $this->startsAtOf($showtimeId));
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function validRfc3339Provider(): array
    {
        return [
            'UTC Z' => ['2099-06-15T20:00:00Z', '2099-06-15 20:00:00.000000'],
            'positive offset' => ['2099-06-16T03:00:00+07:00', '2099-06-15 20:00:00.000000'],
            'negative offset' => ['2099-06-15T14:30:00-05:30', '2099-06-15 20:00:00.000000'],
            'fractional Z' => ['2099-06-15T20:00:00.123Z', '2099-06-15 20:00:00.123000'],
            'fractional offset' => ['2099-06-16T03:00:00.123456+07:00', '2099-06-15 20:00:00.123456'],
        ];
    }

    /**
     * @dataProvider invalidRfc3339Provider
     */
    public function testInvalidRfc3339Returns422WithoutCreatingDraft(string $startsAt): void
    {
        $fixture = $this->makeSchedulingFixture();
        $auth = $this->authenticatedFixture('admin');
        $payload = $this->validPayload($fixture);
        $payload['starts_at'] = $startsAt;
        $before = $this->countDraftsForRoom($fixture['roomId']);

        $response = $this->dispatch($this->request($payload, $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($before, $this->countDraftsForRoom($fixture['roomId']));
    }

    /** @return array<string,array{0:string}> */
    public static function invalidRfc3339Provider(): array
    {
        return [
            'invalid calendar date' => ['2099-02-29T20:00:00Z'],
            'hour 24' => ['2099-06-15T24:00:00Z'],
            'minute 60' => ['2099-06-15T20:60:00Z'],
            'second 61' => ['2099-06-15T20:00:61Z'],
            'offset hour 24' => ['2099-06-15T20:00:00+24:00'],
            'offset minute 60' => ['2099-06-15T20:00:00+07:60'],
            'missing timezone' => ['2099-06-15T20:00:00'],
            'space separator' => ['2099-06-15 20:00:00Z'],
            'empty fraction' => ['2099-06-15T20:00:00.Z'],
            'offset without colon' => ['2099-06-15T20:00:00+0700'],
            'trailing content' => ['2099-06-15T20:00:00Z junk'],
        ];
    }

    public function testAdminCreatesExactlyOneDraftWithoutInventory(): void
    {
        $fixture = $this->makeSchedulingFixture();
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->request($this->validPayload($fixture), $auth));

        $this->assertSame(201, $response->getStatus());
        $body = $this->decode($response);
        $this->assertSame(true, $body['ok'] ?? null);
        $this->assertSame('draft', $body['status'] ?? null);
        $this->assertIsInt($body['showtime_id'] ?? null);
        $showtimeId = $body['showtime_id'];

        $stmt = $this->authPdo()->prepare(
            'SELECT movie_id, room_id, status FROM showtimes WHERE id = ?'
        );
        $stmt->execute([$showtimeId]);
        $this->assertSame(
            [
                'movie_id' => $fixture['movieId'],
                'room_id' => $fixture['roomId'],
                'status' => 'draft',
            ],
            array_map(
                static fn (mixed $value): int|string => is_numeric($value) ? (int) $value : (string) $value,
                $stmt->fetch(PDO::FETCH_ASSOC)
            )
        );
        $this->assertSame(1, $this->countDraftsForRoom($fixture['roomId']));
        $this->assertSame(0, $this->countInventory($showtimeId));
    }

    public function testOverlapReturns409WithoutCreatingSecondDraft(): void
    {
        $fixture = $this->makeSchedulingFixture();
        $auth = $this->authenticatedFixture('admin');
        $request = $this->request($this->validPayload($fixture), $auth);
        $first = $this->dispatch($request);
        $this->assertSame(201, $first->getStatus());

        $second = $this->dispatch($request);

        $this->assertJsonResponse($second, 409, ['ok' => false, 'error' => 'room_busy']);
        $this->assertSame(1, $this->countDraftsForRoom($fixture['roomId']));
    }

    public function testPersistenceFailureReturnsSafe503WithoutCreatingDraft(): void
    {
        $fixture = $this->makeSchedulingFixture();
        $auth = $this->authenticatedFixture('admin');
        $fault = new AdminShowtimeFailingPdo($this->databaseDsn());
        $before = $this->countDraftsForRoom($fixture['roomId']);

        $response = $this->dispatch(
            $this->request($this->validPayload($fixture), $auth),
            new Database(null, $fault)
        );

        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $fault->triggerCount);
        $this->assertSame($before, $this->countDraftsForRoom($fixture['roomId']));
        $this->assertStringNotContainsString(AdminShowtimeFailingPdo::MESSAGE_MARKER, $response->getBody());
        $this->assertStringNotContainsString('INSERT INTO showtimes', $response->getBody());
    }

    public function testLostCommitAcknowledgementReturnsUnknownWithCandidateIdWithoutRetry(): void
    {
        $fixture = $this->makeSchedulingFixture();
        $auth = $this->authenticatedFixture('admin');
        $ackLost = new AdminShowtimeCommitSucceedsThenLosesAckPdo($this->databaseDsn());

        $response = $this->dispatch(
            $this->request($this->validPayload($fixture), $auth),
            new Database(null, $ackLost)
        );

        $this->assertJsonResponse($response, 503, [
            'ok' => false,
            'error' => 'commit_outcome_unknown',
            'showtime_id' => $ackLost->showtimeIdFromInsert,
        ]);
        $this->assertTrue($ackLost->realCommitSucceeded, 'Test seam phải commit thật trước khi mất ACK.');
        $this->assertSame(1, $ackLost->commitAttempts, 'Endpoint không được tự retry commit/create.');
        $this->assertGreaterThan(0, $ackLost->showtimeIdFromInsert);
        $this->assertSame(1, $this->countDraftsForRoom($fixture['roomId']));
        $this->assertSame(0, $this->countInventory($ackLost->showtimeIdFromInsert));
        $this->assertStringNotContainsString(
            AdminShowtimeCommitSucceedsThenLosesAckPdo::MESSAGE_MARKER,
            $response->getBody()
        );
        $this->assertStringNotContainsString('INSERT', $response->getBody());
    }

    /** @return array{movieId:int,roomId:int} */
    private function makeSchedulingFixture(): array
    {
        $tag = bin2hex(random_bytes(8));
        $this->authPdo()->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute(['admin-create-c-' . $tag, 'Admin Create Test', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = (int) $this->authPdo()->lastInsertId();
        $this->cinemaIds[] = $cinemaId;

        $this->authPdo()->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 1, 1)'
        )->execute([$cinemaId, 'admin-create-r-' . $tag, 'Room ' . $tag]);
        $roomId = (int) $this->authPdo()->lastInsertId();
        $this->roomIds[] = $roomId;

        $this->authPdo()->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, "published")'
        )->execute(['admin-create-m-' . $tag, 'Phim ' . $tag]);
        $movieId = (int) $this->authPdo()->lastInsertId();
        $this->movieIds[] = $movieId;

        return ['movieId' => $movieId, 'roomId' => $roomId];
    }

    /** @return array<string,string> */
    private function validPayload(array $fixture): array
    {
        $now = new DateTimeImmutable(
            (string) $this->authPdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn(),
            new DateTimeZone('UTC')
        );
        $startsAt = $now->modify('+3 days');

        return [
            'movie_id' => (string) $fixture['movieId'],
            'room_id' => (string) $fixture['roomId'],
            'starts_at' => $startsAt->format(DATE_ATOM),
            'sales_open_at' => $now->modify('+1 day')->format(DATE_ATOM),
            'sales_close_at' => $startsAt->modify('-1 hour')->format(DATE_ATOM),
            'format' => '2D',
            'language' => 'vi',
            'cleanup_minutes' => '15',
        ];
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

    /** Tạo user/session thật; guard production tự xác thực role và CSRF. */
    private function authenticatedFixture(string $roleCode): array
    {
        $userId = $this->seedUserFixture(
            'admin-create-' . bin2hex(random_bytes(12)) . '@example.com',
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
        $this->assertSame($expected, $this->decode($response));
    }

    /** @return array<string,mixed> */
    private function decode(Response $response): array
    {
        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function countDraftsForRoom(int $roomId): int
    {
        $stmt = $this->authPdo()->prepare(
            'SELECT COUNT(*) FROM showtimes WHERE room_id = ? AND status = "draft"'
        );
        $stmt->execute([$roomId]);
        return (int) $stmt->fetchColumn();
    }

    private function countInventory(int $showtimeId): int
    {
        $stmt = $this->authPdo()->prepare('SELECT COUNT(*) FROM showtime_seats WHERE showtime_id = ?');
        $stmt->execute([$showtimeId]);
        return (int) $stmt->fetchColumn();
    }

    private function startsAtOf(int $showtimeId): string
    {
        $stmt = $this->authPdo()->prepare('SELECT starts_at FROM showtimes WHERE id = ?');
        $stmt->execute([$showtimeId]);
        return (string) $stmt->fetchColumn();
    }

    private function countShowtimes(): int
    {
        return (int) $this->authPdo()->query('SELECT COUNT(*) FROM showtimes')->fetchColumn();
    }

    /** @param list<int> $ids */
    private function deleteTracked(string $table, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->assertContains($table, ['movies', 'rooms', 'cinemas']);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $this->authPdo()->prepare("DELETE FROM {$table} WHERE id IN ({$placeholders})")->execute($ids);
    }

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['users', 'user_roles', 'user_sessions', 'cinemas', 'rooms', 'movies', 'showtimes', 'showtime_seats'] as $table) {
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

/** PDO test double chỉ ném tại INSERT của Creator; guard vẫn dùng DB thật. */
final class AdminShowtimeFailingPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin showtime simulated persistence failure';

    public int $triggerCount = 0;

    public function __construct(string $dsn)
    {
        parent::__construct(
            $dsn,
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $sql = strtolower(preg_replace('/\s+/', ' ', trim($query)) ?? $query);
        if (str_starts_with($sql, 'insert into showtimes')) {
            $this->triggerCount++;
            throw new PDOException(self::MESSAGE_MARKER . ': INSERT INTO showtimes');
        }

        return parent::prepare($query, $options);
    }
}

/** PDO seam commit thật rồi mô phỏng client mất ACK, không đổi production code. */
final class AdminShowtimeCommitSucceedsThenLosesAckPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin showtime simulated lost commit acknowledgement';

    public bool $realCommitSucceeded = false;
    public int $commitAttempts = 0;
    public int $showtimeIdFromInsert = 0;

    public function __construct(string $dsn)
    {
        parent::__construct(
            $dsn,
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }

    #[\ReturnTypeWillChange]
    public function commit(): bool
    {
        $this->commitAttempts++;
        $this->showtimeIdFromInsert = (int) $this->lastInsertId();
        parent::commit();
        $this->realCommitSucceeded = true;

        throw new PDOException(self::MESSAGE_MARKER);
    }
}
