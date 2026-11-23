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
use RuntimeException;
use Throwable;

/**
 * Kiểm tra lát dọc hủy suất qua route admin thật trên MySQL verify cô lập.
 */
final class AdminShowtimeCancelTest extends TestCase
{
    use AuthFixtureTrait;

    private const PATH = '/api/admin/showtimes/cancel';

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
        $this->assertVerifyDatabaseIdentity();

        $this->database = new Database(null, $this->authPdo());
        $this->appConfig = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $this->baseline = $this->rowCounts();
        $this->identityVerified = true;
    }

    protected function tearDown(): void
    {
        if (!$this->identityVerified) {
            return;
        }

        $errors = [];
        // DELETE trên transaction chưa xác định có thể mất khi connection đóng, nên chặn mọi stage phía sau.
        try {
            $pdo = $this->authPdo();
            if ($pdo->inTransaction() && $pdo->rollBack() !== true) {
                throw new RuntimeException('rollBack() trả về false.');
            }
            if ($pdo->inTransaction()) {
                throw new RuntimeException('Transaction vẫn mở sau rollBack().');
            }
        } catch (Throwable $e) {
            $errors[] = 'rollback: ' . get_class($e) . ': ' . $e->getMessage()
                . ' (đã bỏ qua auth cleanup, fixture DELETE và baseline)';
        }

        $stages = ['auth' => fn() => $this->cleanupTracked()];
        foreach (['showtimes', 'rooms', 'movies', 'cinemas'] as $table) {
            $stages[$table] = fn() => $this->deleteTracked($table);
        }
        $stages['baseline'] = fn() => $this->assertSame(
            $this->baseline,
            $this->rowCounts(),
            'Cleanup phải giữ nguyên dữ liệu có sẵn.'
        );

        if ($errors === []) {
            foreach ($stages as $name => $stage) {
                try {
                    $stage();
                } catch (Throwable $e) {
                    $errors[] = $name . ': ' . get_class($e) . ': ' . $e->getMessage();
                }
            }
        }

        if ($errors !== []) {
            $message = 'Cleanup chưa hoàn tất: ' . implode(' | ', $errors);
            // Lỗi của test có thể che lỗi tearDown trong báo cáo PHPUnit, nên ghi log thêm.
            error_log('[AdminShowtimeCancelTest] ' . $message);
            $this->fail($message);
        }
    }

    public function testAdminCancelsDraftShowtime(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->request([
            'showtime_id' => (string) $fixture['showtimeId'],
        ], $auth));

        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'cancelled',
            'showtime_id' => $fixture['showtimeId'],
            'status' => 'cancelled',
        ]);
        $this->assertSame('cancelled', $this->showtimeRow($fixture['showtimeId'])['status']);
    }

    public function testCancelReplayReturnsAlreadyCancelledWithoutTouchingUpdatedAt(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $request = $this->request(['showtime_id' => (string) $fixture['showtimeId']], $auth);
        $first = $this->dispatch($request);
        $this->assertSame(200, $first->getStatus());
        $before = $this->showtimeRow($fixture['showtimeId']);
        $this->assertSame('cancelled', $before['status']);

        $response = $this->dispatch($request);

        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'already_cancelled',
            'showtime_id' => $fixture['showtimeId'],
            'status' => 'cancelled',
        ]);
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
    }

    public function testGuestCannotCancelShowtime(): void
    {
        $fixture = $this->makeDraftFixture();
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $beforeCounts = $this->rowCounts();

        $response = $this->dispatch(Request::forTest('POST', self::PATH, post: [
            'showtime_id' => (string) $fixture['showtimeId'],
        ]));

        $this->assertJsonResponse($response, 401, ['ok' => false, 'error' => 'unauthenticated']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeCounts, $this->rowCounts());
    }

    public function testCustomerCannotCancelShowtime(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('customer');
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $beforeCounts = $this->rowCounts();

        $response = $this->dispatch($this->request([
            'showtime_id' => (string) $fixture['showtimeId'],
        ], $auth));

        $this->assertJsonResponse($response, 403, ['ok' => false, 'error' => 'forbidden']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeCounts, $this->rowCounts());
    }

    public function testAdminWithInvalidCsrfCannotCancelShowtime(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        // Cùng định dạng hợp lệ nhưng chắc chắn khác token thật, để ca này không dừng ở bước kiểm tra định dạng.
        $auth['token'] = str_repeat($auth['token'][0] === 'a' ? 'b' : 'a', 32);
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $beforeCounts = $this->rowCounts();

        $response = $this->dispatch($this->request([
            'showtime_id' => (string) $fixture['showtimeId'],
        ], $auth));

        $this->assertJsonResponse($response, 403, ['ok' => false, 'error' => 'invalid_csrf']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeCounts, $this->rowCounts());
    }

    /** @dataProvider invalidShowtimeIdProvider */
    public function testInvalidShowtimeIdReturns422WithoutChangingData(array $payload): void
    {
        $control = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $beforeRow = $this->showtimeRow($control['showtimeId']);
        $beforeCounts = $this->rowCounts();

        $response = $this->dispatch($this->request($payload, $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($beforeRow, $this->showtimeRow($control['showtimeId']));
        $this->assertSame($beforeCounts, $this->rowCounts());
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
            'trailing LF' => [['showtime_id' => "1\n"]],
            'trailing CRLF' => [['showtime_id' => "1\r\n"]],
            'trailing space' => [['showtime_id' => '1 ']],
            'leading space' => [['showtime_id' => ' 1']],
            'plus sign' => [['showtime_id' => '+1']],
            'leading zero' => [['showtime_id' => '01']],
        ];
    }

    public function testUnknownShowtimeReturns404(): void
    {
        $control = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $beforeRow = $this->showtimeRow($control['showtimeId']);
        $beforeCounts = $this->rowCounts();

        $response = $this->dispatch($this->request(['showtime_id' => (string) PHP_INT_MAX], $auth));

        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'showtime_not_found']);
        $this->assertSame($beforeRow, $this->showtimeRow($control['showtimeId']));
        $this->assertSame($beforeCounts, $this->rowCounts());
    }

    public function testOpenShowtimeReturns409WithoutChangingData(): void
    {
        $fixture = $this->makeDraftFixture();
        $this->authPdo()->prepare("UPDATE showtimes SET status = 'open' WHERE id = ?")
            ->execute([$fixture['showtimeId']]);
        $auth = $this->authenticatedFixture('admin');
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $beforeCounts = $this->rowCounts();

        $response = $this->dispatch($this->request([
            'showtime_id' => (string) $fixture['showtimeId'],
        ], $auth));

        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'showtime_not_cancellable']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame('open', $beforeRow['status']);
        $this->assertSame($beforeCounts, $this->rowCounts());
    }

    public function testCommitOutcomeUnknownReturns503WithShowtimeIdWithoutRetrying(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $ackLost = new AdminShowtimeCancelCommitSucceedsThenLosesAckPdo($this->databaseDsn());

        $response = $this->dispatch($this->request([
            'showtime_id' => (string) $fixture['showtimeId'],
        ], $auth), new Database(null, $ackLost));

        $this->assertJsonResponse($response, 503, [
            'ok' => false,
            'error' => 'commit_outcome_unknown',
            'showtime_id' => $fixture['showtimeId'],
        ]);
        $this->assertSame(1, $ackLost->commitAttempts);
        $this->assertTrue($ackLost->realCommitSucceeded);
        $this->assertSame('cancelled', $this->showtimeRow($fixture['showtimeId'])['status']);
        $this->assertStringNotContainsString(
            AdminShowtimeCancelCommitSucceedsThenLosesAckPdo::MESSAGE_MARKER,
            $response->getBody()
        );
        $this->assertStringNotContainsString('commit_error', $response->getBody());
    }

    /**
     * Suất draft chưa có inventory: chỉ cần cinema, room, movie và showtime.
     *
     * @return array{showtimeId:int}
     */
    private function makeDraftFixture(): array
    {
        $tag = bin2hex(random_bytes(6));
        $pdo = $this->authPdo();

        $pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute(['admin-can-c-' . $tag, 'Admin Cancel Test', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->trackId('cinemas');

        $pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 1, 1)'
        )->execute([$cinemaId, 'admin-can-r-' . $tag, 'Room ' . $tag]);
        $roomId = $this->trackId('rooms');

        $pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, "published")'
        )->execute(['admin-can-m-' . $tag, 'Phim ' . $tag]);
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
                                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                                    format, language, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 120, 15, 1, "2D", "vi", "draft")'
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
        // seedUserFixture ghi users rồi user_roles mà không có transaction: nếu ném lỗi giữa chừng,
        // caller không nhận được ID để dọn. Transaction này để tearDown rollback phần đã ghi;
        // track trước commit để vẫn dọn được theo ID nếu commit mất ACK.
        $pdo = $this->authPdo();
        $pdo->beginTransaction();
        $userId = $this->seedUserFixture(
            'admin-cancel-' . bin2hex(random_bytes(12)) . '@example.com',
            roleCode: $roleCode
        );
        $this->trackUserId($userId);
        if ($pdo->commit() !== true) {
            throw new RuntimeException('commit() trả về false khi seed user fixture.');
        }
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
        $registerRoutes = require dirname(__DIR__, 3) . '/routes/legacy.php';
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

    /** @return array{status:string,updated_at:string} */
    private function showtimeRow(int $showtimeId): array
    {
        $stmt = $this->authPdo()->prepare('SELECT status, updated_at FROM showtimes WHERE id = ?');
        $stmt->execute([$showtimeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return ['status' => (string) $row['status'], 'updated_at' => (string) $row['updated_at']];
    }

    private function deleteTracked(string $table): void
    {
        $ids = $this->ids[$table] ?? [];
        if ($ids === []) {
            return;
        }
        $this->assertContains($table, ['showtimes', 'rooms', 'movies', 'cinemas']);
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

/** PDO seam trên connection riêng: commit thật rồi mô phỏng client mất ACK, không đổi production code. */
final class AdminShowtimeCancelCommitSucceedsThenLosesAckPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin showtime cancel simulated lost commit acknowledgement';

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
