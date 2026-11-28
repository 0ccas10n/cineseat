<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Support\TestDatabase as Database;
use App\Tests\Support\TestRequest as Request;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `POST /api/admin/movies/archive` ("xóa" = lưu trữ) qua route thật trên DB verify. */
final class AdminMovieArchiveTest extends TestCase
{
    use AdminMovieFixtureTrait;

    private const PATH = '/api/admin/movies/archive';
    private const TOKEN = '2030-01-02T03:04:05.654321Z';

    protected function setUp(): void
    {
        $this->movieFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->movieFixtureTearDown('AdminMovieArchiveTest');
    }

    public function testGuestCustomerAndBadCsrfCannotArchive(): void
    {
        $movieId = $this->insertMovie();
        $customer = $this->authenticatedFixture('customer');
        $admin = $this->authenticatedFixture('admin');
        $payload = $this->payload($movieId);
        $before = $this->businessRows();

        $cases = [
            'guest' => [$this->post(self::PATH, $payload, null), 401, 'unauthenticated'],
            'customer' => [$this->post(self::PATH, $payload, $customer), 403, 'forbidden'],
            'missing csrf' => [$this->post(self::PATH, $payload, $admin, ''), 403, 'invalid_csrf'],
            'wrong csrf' => [$this->post(self::PATH, $payload, $admin, 'wrong'), 403, 'invalid_csrf'],
        ];
        foreach ($cases as $name => [$request, $status, $error]) {
            $this->assertJsonResponse($this->dispatch($request), $status, ['ok' => false, 'error' => $error]);
        }
        $this->assertSame($before, $this->businessRows());
    }

    /** @param list<string> $statuses */
    #[DataProvider('blockingShowtimesProvider')]
    public function testArchiveIsBlockedByDraftOrOpenShowtimes(array $statuses, int $drafts, int $opens): void
    {
        $movieId = $this->insertMovie();
        $place = $this->insertCinemaRoom();
        foreach ($statuses as $index => $status) {
            $this->insertShowtime($place['roomId'], $movieId, $status, 3 + $index);
        }
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId), $auth));

        $this->assertJsonResponse($response, 409, [
            'ok' => false,
            'error' => 'movie_has_active_showtimes',
            'draft_showtimes' => $drafts,
            'open_showtimes' => $opens,
        ]);
        $this->assertSame($before, $this->businessRows());
    }

    /** @return array<string,array{list<string>,int,int}> */
    public static function blockingShowtimesProvider(): array
    {
        return [
            'one draft' => [['draft'], 1, 0],
            'one open' => [['open'], 0, 1],
            'draft open and inactive' => [['draft', 'open', 'open', 'cancelled', 'completed'], 1, 2],
        ];
    }

    public function testArchiveSucceedsWithOnlyInactiveShowtimesAndKeepsRelations(): void
    {
        $movieId = $this->insertMovie();
        $place = $this->insertCinemaRoom();
        foreach (['cancelled', 'closed', 'completed'] as $index => $status) {
            $this->insertShowtime($place['roomId'], $movieId, $status, 3 + $index);
        }
        $movieBefore = $this->movieRow($movieId);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId), $auth));

        $after = $this->movieRow($movieId);
        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'archived',
            'movie_id' => $movieId,
            'status' => 'archived',
            'updated_at' => $this->apiToken($after['updated_at']),
        ]);
        $this->assertSame('archived', $after['status']);
        $this->assertGreaterThan($movieBefore['updated_at'], $after['updated_at']);
        $this->assertSame(
            array_diff_key($movieBefore, ['status' => true, 'updated_at' => true]),
            array_diff_key($after, ['status' => true, 'updated_at' => true]),
            'Lưu trữ chỉ đổi status và updated_at.'
        );
        $afterRows = $this->businessRows();
        foreach (['showtimes', 'showtime_seats', 'seat_holds', 'bookings'] as $table) {
            $this->assertSame($before[$table], $afterRows[$table], "{$table} phải giữ nguyên.");
        }
    }

    public function testReplayIsNoWriteButStillChecksTokenAndInvariant(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $first = $this->dispatch($this->post(self::PATH, $this->payload($movieId), $auth));
        $this->assertSame(200, $first->getStatus(), $first->getBody());
        $token = $this->jsonBody($first)['updated_at'];
        $before = $this->businessRows();

        $replay = $this->dispatch($this->post(self::PATH, $this->payload($movieId, $token), $auth));
        $this->assertJsonResponse($replay, 200, [
            'ok' => true,
            'outcome' => 'already_archived',
            'movie_id' => $movieId,
            'status' => 'archived',
            'updated_at' => $token,
        ]);
        $this->assertSame($before, $this->businessRows(), 'Replay không ghi lại dữ liệu.');

        $stale = $this->dispatch($this->post(self::PATH, $this->payload($movieId, self::TOKEN), $auth));
        $this->assertJsonResponse($stale, 409, ['ok' => false, 'error' => 'stale_movie']);

        // Dữ liệu ngoài protocol: phim archived mà vẫn có suất draft ⇒ replay không xác nhận "đã lưu trữ".
        $place = $this->insertCinemaRoom();
        $this->insertShowtime($place['roomId'], $movieId, 'draft');
        $inconsistent = $this->dispatch($this->post(self::PATH, $this->payload($movieId, $token), $auth));
        $this->assertJsonResponse($inconsistent, 409, [
            'ok' => false,
            'error' => 'movie_has_active_showtimes',
            'draft_showtimes' => 1,
            'open_showtimes' => 0,
        ]);
    }

    public function testLegacyNullArchivedReplayIsAlreadyArchivedWithoutWrite(): void
    {
        $movieId = $this->insertMovie(['status' => 'archived', 'updated_at' => null]);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $replay = $this->dispatch($this->post(self::PATH, $this->payload($movieId, ''), $auth));

        $this->assertJsonResponse($replay, 200, [
            'ok' => true,
            'outcome' => 'already_archived',
            'movie_id' => $movieId,
            'status' => 'archived',
            'updated_at' => null,
        ]);
        $this->assertSame($before, $this->businessRows(), 'Replay legacy không DML, updated_at vẫn NULL.');

        $stale = $this->dispatch($this->post(self::PATH, $this->payload($movieId, self::TOKEN), $auth));
        $this->assertJsonResponse($stale, 409, ['ok' => false, 'error' => 'stale_movie']);
        $this->assertSame($before, $this->businessRows());
    }

    public function testStaleTokenIsRejected(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId, '2030-01-02T03:04:05.654322Z'), $auth));

        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'stale_movie']);
        $this->assertSame($before, $this->businessRows());
    }

    public function testArchivedMovieIsHiddenPubliclyAndRejectedForNewShowtimes(): void
    {
        $movieId = $this->insertMovie(['status' => 'published']);
        $slug = (string) $this->movieRow($movieId)['slug'];
        $place = $this->insertCinemaRoom();
        $auth = $this->authenticatedFixture('admin');
        $this->assertSame(200, $this->dispatch(Request::forTest('GET', '/movies', query: ['slug' => $slug]))->getStatus());

        $archived = $this->dispatch($this->post(self::PATH, $this->payload($movieId), $auth));
        $this->assertSame(200, $archived->getStatus(), $archived->getBody());

        $this->assertSame(404, $this->dispatch(Request::forTest('GET', '/movies', query: ['slug' => $slug]))->getStatus());
        $startsAt = $this->dbNow()->modify('+4 days');
        $before = $this->businessRows();
        $create = $this->dispatch($this->post('/api/admin/showtimes', [
            'movie_id' => (string) $movieId,
            'room_id' => (string) $place['roomId'],
            'starts_at' => $startsAt->format('Y-m-d\TH:i:s.u\Z'),
            'sales_open_at' => $startsAt->modify('-2 days')->format('Y-m-d\TH:i:s.u\Z'),
            'sales_close_at' => $startsAt->modify('-1 hour')->format('Y-m-d\TH:i:s.u\Z'),
            'format' => '2D',
            'language' => 'vi',
            'cleanup_minutes' => '15',
        ], $auth));
        $this->assertJsonResponse($create, 422, ['ok' => false, 'error' => 'invalid_showtime']);
        $this->assertSame($before, $this->businessRows());
    }

    public function testUnknownMovieReturns404(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->payload(PHP_INT_MAX), $auth));

        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'movie_not_found']);
    }

    /** @param array<string,mixed> $payload */
    #[DataProvider('malformedProvider')]
    public function testMalformedRequestReturns400(array $payload): void
    {
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $payload, $auth));

        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($before, $this->businessRows());
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function malformedProvider(): array
    {
        return [
            'missing movie id' => [['expected_updated_at' => self::TOKEN]],
            'movie id zero' => [['movie_id' => '0', 'expected_updated_at' => self::TOKEN]],
            'movie id array' => [['movie_id' => ['1'], 'expected_updated_at' => self::TOKEN]],
            'missing token' => [['movie_id' => '1']],
            'token without microseconds' => [['movie_id' => '1', 'expected_updated_at' => '2030-01-02T03:04:05Z']],
            'forged status' => [['movie_id' => '1', 'expected_updated_at' => self::TOKEN, 'updated_at' => self::TOKEN]],
        ];
    }

    public function testPersistenceFailureDuringCheckRollsBack(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $fault = new AdminMovieArchiveCountFailingPdo($this->databaseDsn());

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->payload($movieId), $auth),
            new Database(null, $fault)
        ));

        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $fault->triggerCount);
        $this->assertSame($before, $this->businessRows());
    }

    public function testCommitOutcomeUnknownReturns503WithMovieId(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $ackLost = new AdminMovieArchiveCommitLosesAckPdo($this->databaseDsn());

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->payload($movieId), $auth),
            new Database(null, $ackLost)
        ));

        $this->assertJsonResponse($response, 503, [
            'ok' => false,
            'error' => 'commit_outcome_unknown',
            'movie_id' => $movieId,
        ]);
        $this->assertSame(1, $ackLost->commitAttempts);
        $this->assertSame('archived', $this->movieRow($movieId)['status']);
    }

    /** @return array<string,string> */
    private function payload(int $movieId, string $token = self::TOKEN): array
    {
        return ['movie_id' => (string) $movieId, 'expected_updated_at' => $token];
    }
}

/** Ném tại câu đếm suất draft/open (đã khóa phim, chưa ghi); guard vẫn dùng DB thật. */
final class AdminMovieArchiveCountFailingPdo extends PDO
{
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
        if (str_contains(strtolower($query), 'as draft_count')) {
            $this->triggerCount++;
            throw new PDOException('admin movie archive simulated count failure');
        }

        return parent::prepare($query, $options);
    }
}

/** Commit thật rồi mô phỏng client mất ACK. */
final class AdminMovieArchiveCommitLosesAckPdo extends PDO
{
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

    public function commit(): bool
    {
        $this->commitAttempts++;
        parent::commit();
        throw new PDOException('admin movie archive simulated lost commit acknowledgement');
    }
}
