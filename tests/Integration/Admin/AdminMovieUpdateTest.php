<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Support\TestDatabase as Database;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `POST /api/admin/movies/update` qua route thật trên DB verify. */
final class AdminMovieUpdateTest extends TestCase
{
    use AdminMovieFixtureTrait;

    private const PATH = '/api/admin/movies/update';
    private const PRESERVED_COLUMNS = [
        'id', 'tmdb_id', 'slug', 'backdrop_path', 'trailer_key', 'metadata_locale', 'metadata_synced_at', 'created_at',
    ];

    protected function setUp(): void
    {
        $this->movieFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->movieFixtureTearDown('AdminMovieUpdateTest');
    }

    public function testGuestCustomerAndBadCsrfCannotUpdate(): void
    {
        $movieId = $this->insertMovie();
        $customer = $this->authenticatedFixture('customer');
        $admin = $this->authenticatedFixture('admin');
        $payload = $this->payload($movieId, ['title' => 'Không được ghi']);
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

    public function testAdminUpdatesFormFieldsAndPreservesEverythingElse(): void
    {
        $movieId = $this->insertMovie();
        $before = $this->movieRow($movieId);
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId, [
            'title' => 'Tên mới <i>không</i> đổi slug',
            'original_title' => '',
            'overview' => 'Tóm tắt mới',
            'duration_minutes' => '131',
            'release_date' => '2032-12-31',
            'age_rating' => 'C18',
            'poster_path' => 'http://cdn.example.com/a.png',
            'status' => 'draft',
        ]), $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $payload = $this->jsonBody($response);
        $after = $this->movieRow($movieId);
        $this->assertSame([
            'ok' => true,
            'outcome' => 'updated',
            'movie_id' => $movieId,
            'updated_at' => $this->apiToken($after['updated_at']),
        ], $payload);
        $this->assertGreaterThan($before['updated_at'], $after['updated_at']);
        foreach (self::PRESERVED_COLUMNS as $column) {
            $this->assertSame($before[$column], $after[$column], "{$column} phải giữ nguyên.");
        }
        $this->assertSame('Tên mới <i>không</i> đổi slug', $after['title']);
        $this->assertNull($after['original_title']);
        $this->assertSame(131, (int) $after['duration_minutes']);
        $this->assertSame('2032-12-31', $after['release_date']);
        $this->assertSame('draft', $after['status']);
    }

    public function test_update_blank_english_fields_store_null(): void
    {
        $movieId = $this->insertMovie(['title_en' => 'Old English', 'overview_en' => 'Old overview']);
        $auth = $this->authenticatedFixture('admin');

        $first = $this->dispatch($this->post(self::PATH, $this->payload($movieId, ['title_en' => 'New English']), $auth));
        $this->assertSame(200, $first->getStatus(), $first->getBody());
        $this->assertSame(['New English', 'Old overview'],
            [$this->movieRow($movieId)['title_en'], $this->movieRow($movieId)['overview_en']]);

        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId, [
            'title_en' => '  ',
            'overview_en' => '',
        ]), $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('updated', $this->jsonBody($response)['outcome']);
        $row = $this->movieRow($movieId);
        $this->assertSame([null, null], [$row['title_en'], $row['overview_en']]);
    }

    public function testNoOpKeepsTokenAndRow(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId), $auth));

        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'unchanged',
            'movie_id' => $movieId,
            'updated_at' => '2030-01-02T03:04:05.654321Z',
        ]);
        $this->assertSame($before, $this->businessRows(), 'No-op không được đổi updated_at hay dữ liệu nào.');
    }

    public function testStaleTokenIsRejectedBeforeNoOpAndBeforeWrite(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        foreach (['same values' => [], 'changed values' => ['title' => 'Ghi đè?']] as $name => $overrides) {
            $payload = $this->payload($movieId, $overrides + ['expected_updated_at' => '2030-01-02T03:04:05.654320Z']);
            $response = $this->dispatch($this->post(self::PATH, $payload, $auth));
            $this->assertSame(409, $response->getStatus(), $name);
            $this->assertSame(['ok' => false, 'error' => 'stale_movie'], $this->jsonBody($response), $name);
        }
        $this->assertSame($before, $this->businessRows());
    }

    public function testReplayingTokenAfterSuccessfulUpdateIsStale(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');

        // Hai admin cùng tải bản gốc (cùng token); admin thứ hai gửi sau.
        $replay = $this->payload($movieId, ['duration_minutes' => '150']);
        $first = $this->dispatch($this->post(self::PATH, $this->payload($movieId, ['duration_minutes' => '140']), $auth));
        $this->assertSame(200, $first->getStatus());
        $afterFirst = $this->movieRow($movieId);

        $second = $this->dispatch($this->post(self::PATH, $replay, $auth));

        $this->assertJsonResponse($second, 409, ['ok' => false, 'error' => 'stale_movie']);
        $this->assertSame($afterFirst, $this->movieRow($movieId), 'Thay đổi của admin khác không bị ghi đè.');
    }

    public function testLegacyNullUpdatedAtUsesEmptyTokenAndGetsDbTimestamp(): void
    {
        $movieId = $this->insertMovie(['updated_at' => null]);
        $auth = $this->authenticatedFixture('admin');

        $wrong = $this->dispatch($this->post(
            self::PATH,
            $this->payload($movieId, ['expected_updated_at' => '2030-01-02T03:04:05.654321Z', 'duration_minutes' => '99']),
            $auth
        ));
        $this->assertJsonResponse($wrong, 409, ['ok' => false, 'error' => 'stale_movie']);

        $before = $this->dbNow();
        $ok = $this->dispatch($this->post(
            self::PATH,
            $this->payload($movieId, ['expected_updated_at' => '', 'duration_minutes' => '99']),
            $auth
        ));
        $this->assertSame(200, $ok->getStatus(), $ok->getBody());
        $row = $this->movieRow($movieId);
        $this->assertNotNull($row['updated_at']);
        $this->assertGreaterThanOrEqual($this->at($before), $row['updated_at']);
        $this->assertSame($this->apiToken($row['updated_at']), $this->jsonBody($ok)['updated_at']);

        $stale = $this->dispatch($this->post(
            self::PATH,
            $this->payload($movieId, ['expected_updated_at' => '', 'duration_minutes' => '98']),
            $auth
        ));
        $this->assertJsonResponse($stale, 409, ['ok' => false, 'error' => 'stale_movie']);
    }

    public function testLegacyNullNoOpReturnsUnchangedWithNullTokenAndNoWrite(): void
    {
        $movieId = $this->insertMovie(['updated_at' => null]);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $noOp = $this->dispatch($this->post(self::PATH, $this->payload($movieId, ['expected_updated_at' => '']), $auth));

        $this->assertJsonResponse($noOp, 200, [
            'ok' => true,
            'outcome' => 'unchanged',
            'movie_id' => $movieId,
            'updated_at' => null,
        ]);
        $this->assertSame($before, $this->businessRows(), 'No-op legacy không DML, updated_at vẫn NULL.');
        $this->assertNull($this->movieRow($movieId)['updated_at']);

        // Token không khớp dòng NULL vẫn là stale, kể cả khi giá trị gửi lên không đổi gì.
        $stale = $this->dispatch($this->post(
            self::PATH,
            $this->payload($movieId, ['expected_updated_at' => '2030-01-02T03:04:05.654321Z']),
            $auth
        ));
        $this->assertJsonResponse($stale, 409, ['ok' => false, 'error' => 'stale_movie']);
        $this->assertSame($before, $this->businessRows());
    }

    public function testLegacyTitleLongerThan200IsKeptButNewLongTitleIsRejected(): void
    {
        $legacyTitle = str_repeat('Phim dài ', 25) . bin2hex(random_bytes(3));
        $this->assertGreaterThan(200, mb_strlen($legacyTitle));
        $movieId = $this->insertMovie(['title' => $legacyTitle]);
        $auth = $this->authenticatedFixture('admin');

        $kept = $this->dispatch($this->post(self::PATH, $this->payload($movieId, ['duration_minutes' => '101']), $auth));
        $this->assertSame(200, $kept->getStatus(), $kept->getBody());
        $row = $this->movieRow($movieId);
        $this->assertSame($legacyTitle, $row['title'], 'Không tự cắt title cũ.');

        $changed = $this->dispatch($this->post(self::PATH, $this->payload($movieId, ['title' => $legacyTitle . 'x']), $auth));
        $this->assertJsonResponse($changed, 422, ['ok' => false, 'error' => 'invalid_movie', 'field' => 'title']);
        $this->assertSame($row, $this->movieRow($movieId));
    }

    public function testArchivedMovieCannotBeUpdatedOrRestored(): void
    {
        $movieId = $this->insertMovie(['status' => 'archived']);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        foreach (['published', 'draft'] as $status) {
            $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId, ['status' => $status]), $auth));
            $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'movie_archived']);
        }
        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId, ['status' => 'archived']), $auth));
        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_movie', 'field' => 'status']);
        $this->assertSame($before, $this->businessRows());
    }

    public function testUnknownMovieReturns404(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->payload(PHP_INT_MAX), $auth));

        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'movie_not_found']);
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('malformedProvider')]
    public function testMalformedRequestReturns400(array $overrides, ?string $remove): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $payload = $this->payload($movieId, $overrides);
        if ($remove !== null) {
            unset($payload[$remove]);
        }
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $payload, $auth));

        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($before, $this->businessRows());
    }

    /** @return array<string,array{array<string,mixed>,?string}> */
    public static function malformedProvider(): array
    {
        $cases = [
            'missing movie id' => [[], 'movie_id'],
            'movie id zero' => [['movie_id' => '0'], null],
            'movie id letters' => [['movie_id' => 'abc'], null],
            'movie id leading zero' => [['movie_id' => '01'], null],
            'missing token' => [[], 'expected_updated_at'],
            'token without microseconds' => [['expected_updated_at' => '2030-01-02T03:04:05Z'], null],
            'token five digits' => [['expected_updated_at' => '2030-01-02T03:04:05.65432Z'], null],
            'token with offset' => [['expected_updated_at' => '2030-01-02T10:04:05.654321+07:00'], null],
            'token impossible date' => [['expected_updated_at' => '2030-02-30T03:04:05.654321Z'], null],
            'token array' => [['expected_updated_at' => ['x']], null],
            'missing status' => [[], 'status'],
            'array title' => [['title' => ['x']], null],
        ];
        foreach (['slug', 'tmdb_id', 'backdrop_path', 'trailer_key', 'metadata_locale', 'metadata_synced_at', 'id', 'created_at', 'updated_at'] as $field) {
            $cases["forged {$field}"] = [[$field => 'forged'], null];
        }
        return $cases;
    }

    public function testBusinessValidationReturns422WithoutWrites(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        foreach (['duration_minutes' => '0', 'release_date' => '2031-13-01', 'poster_path' => 'javascript:alert(1)'] as $field => $value) {
            $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId, [$field => $value]), $auth));
            $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_movie', 'field' => $field]);
        }
        $this->assertSame($before, $this->businessRows());
    }

    public function testEditingTitleAndDurationDoesNotRewriteShowtimeSnapshotsOrInventory(): void
    {
        $movieId = $this->insertMovie();
        $place = $this->insertCinemaRoom();
        $draftId = $this->insertShowtime($place['roomId'], $movieId, 'draft', 3);
        $openId = $this->insertShowtime($place['roomId'], $movieId, 'open', 5);
        $this->insertInventory($openId, $place['roomId']);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId, [
            'title' => 'Tên sau khi đã có suất',
            'duration_minutes' => '75',
        ]), $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $after = $this->businessRows();
        $this->assertSame($before['showtimes'], $after['showtimes'], 'Snapshot/thời gian của suất không được viết lại.');
        $this->assertSame($before['showtime_seats'], $after['showtime_seats'], 'Inventory không được viết lại.');
        $this->assertNotSame($before['movies'], $after['movies']);
        $this->assertContains($draftId, array_map('intval', array_column($after['showtimes'], 'id')));
    }

    public function testPersistenceFailureRollsBackAndReturnsSafe503(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $fault = new AdminMovieUpdateFailingPdo($this->databaseDsn());

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->payload($movieId, ['title' => 'Lỗi DB']), $auth),
            new Database(null, $fault)
        ));

        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $fault->triggerCount);
        $this->assertStringNotContainsString(AdminMovieUpdateFailingPdo::MESSAGE_MARKER, $response->getBody());
        $this->assertSame($before, $this->businessRows());
    }

    public function testCommitOutcomeUnknownReturns503WithMovieIdWithoutRetrying(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $ackLost = new AdminMovieUpdateCommitLosesAckPdo($this->databaseDsn());

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->payload($movieId, ['title' => 'Đã ghi nhưng mất ACK']), $auth),
            new Database(null, $ackLost)
        ));

        $this->assertJsonResponse($response, 503, [
            'ok' => false,
            'error' => 'commit_outcome_unknown',
            'movie_id' => $movieId,
        ]);
        $this->assertSame(1, $ackLost->commitAttempts);
        $this->assertSame('Đã ghi nhưng mất ACK', $this->movieRow($movieId)['title']);
    }

    // ==============================================================

    /**
     * Payload dựng từ chính dòng DB hiện tại (như form đã tải detail), cộng overrides.
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function payload(int $movieId, array $overrides = []): array
    {
        $statement = $this->authPdo()->prepare('SELECT * FROM movies WHERE id = ?');
        $statement->execute([$movieId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
        $text = static fn (mixed $value): string => $value === null ? '' : (string) $value;

        return array_merge([
            'movie_id' => (string) $movieId,
            'expected_updated_at' => $this->apiToken($row['updated_at'] ?? null),
            'title' => $text($row['title'] ?? 'Phim'),
            'title_en' => $text($row['title_en'] ?? null),
            'original_title' => $text($row['original_title'] ?? null),
            'overview' => $text($row['overview'] ?? null),
            'overview_en' => $text($row['overview_en'] ?? null),
            'duration_minutes' => $text($row['duration_minutes'] ?? '100'),
            'release_date' => $text($row['release_date'] ?? null),
            'age_rating' => $text($row['age_rating'] ?? null),
            'poster_path' => $text($row['poster_path'] ?? null),
            'poster_path_en' => $text($row['poster_path_en'] ?? null),
            'status' => $text($row['status'] ?? 'draft'),
        ], $overrides);
    }
}

/** Commit thật rồi mô phỏng client mất ACK. */
final class AdminMovieUpdateCommitLosesAckPdo extends PDO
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
        throw new PDOException('admin movie update simulated lost commit acknowledgement');
    }
}

/** Ném tại UPDATE phim (sau khi đã khóa dòng); guard vẫn dùng DB thật. */
final class AdminMovieUpdateFailingPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin movie update simulated persistence failure';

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
        if (str_starts_with(strtolower(ltrim($query)), 'update `movies`')) {
            $this->triggerCount++;
            throw new PDOException(self::MESSAGE_MARKER);
        }

        return parent::prepare($query, $options);
    }
}
