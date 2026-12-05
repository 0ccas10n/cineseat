<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Support\TestDatabase as Database;
use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `POST /api/admin/movies` qua route thật trên DB verify. */
final class AdminMovieCreateTest extends TestCase
{
    use AdminMovieFixtureTrait {
        dispatch as dispatchRoute;
    }

    private const PATH = '/api/admin/movies';

    /**
     * Hợp đồng poster dùng chung backend/frontend: `tests/JavaScript/AdminMoviesPageTest.mjs` đọc
     * đúng khối JSON này và kiểm `safePosterUrl()` cho cùng kết quả. Đổi ở đây là đổi cả hai phía.
     * Đây là tập ví dụ đại diện, KHÔNG chứng minh hai phía thống nhất với mọi input (đặc biệt IDN:
     * trình duyệt còn áp UTS-46 khi parse, backend chỉ kiểm lớp ký tự của nhãn).
     */
    private const POSTER_CONTRACT_JSON = <<<'JSON'
{
  "valid": [
    "/assets/img/p.jpg",
    "/p",
    "https://cdn.example.com/p.jpg",
    "http://cdn.example.com:8080/a/b.png?x=1#f",
    "HTTPS://CDN.EXAMPLE.COM/P.JPG",
    "https://cdn.example.com",
    "https://cdn.example.com?w=300",
    "https://127.0.0.1/p.jpg",
    "https://[::1]:8443/p.jpg",
    "https://a-b.example.com:65535/p.jpg",
    "https://bücher.example/p.jpg",
    "https://phim.việtnam.vn/poster.jpg",
    "https://例え.テスト/p.jpg",
    "https://example.com./p.jpg",
    "https://bücher.example.:8443/p.jpg"
  ],
  "invalid": [
    "https://:",
    "https://:443/p.jpg",
    "https:///p.jpg",
    "https://host:/p.jpg",
    "https://host:0/p.jpg",
    "https://host:65536/p.jpg",
    "https://host:80a/p.jpg",
    "https://host:443:80/p.jpg",
    "https://user@host/p.jpg",
    "https://user:pw@host/p.jpg",
    "https://@host/p.jpg",
    "https://ho st/p.jpg",
    "https://host\\evil/p.jpg",
    "https://-bad-.example.com/p.jpg",
    "https://exa_mple.com/p.jpg",
    "https://example..com/p.jpg",
    "https://./p.jpg",
    "https://.example.com/p.jpg",
    "https://example.com../p.jpg",
    "https://bücher-.example/p.jpg",
    "https://user@bücher.example/p.jpg",
    "https://[::1/p.jpg",
    "https://[zz::1]/p.jpg",
    "https:host/p.jpg",
    "//evil.example/p.jpg",
    "javascript:alert(1)",
    "data:image/png;base64,AAAA",
    "ftp://example.com/p.jpg",
    "assets/p.jpg",
    "/a b.jpg",
    "/\\evil.example"
  ]
}
JSON;

    protected function setUp(): void
    {
        $this->movieFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->movieFixtureTearDown('AdminMovieCreateTest');
    }

    public function testGuestCustomerAndBadCsrfCannotCreate(): void
    {
        $before = $this->businessRows();
        $customer = $this->authenticatedFixture('customer');
        $admin = $this->authenticatedFixture('admin');

        $cases = [
            'guest' => [$this->post(self::PATH, $this->payload(), null), 401, 'unauthenticated'],
            'customer' => [$this->post(self::PATH, $this->payload(), $customer), 403, 'forbidden'],
            'missing csrf' => [$this->post(self::PATH, $this->payload(), $admin, ''), 403, 'invalid_csrf'],
            'wrong csrf' => [$this->post(self::PATH, $this->payload(), $admin, 'not-the-token'), 403, 'invalid_csrf'],
            // Token đúng nhưng đặt ở query string thì không được nhận.
            'csrf in query' => [
                Request::forTest(
                    'POST',
                    self::PATH,
                    query: ['_token' => $admin['token']],
                    post: $this->payload(),
                    cookies: ['cinema_session' => $admin['secret']]
                ),
                403,
                'invalid_csrf',
            ],
        ];

        foreach ($cases as $name => [$request, $status, $error]) {
            $response = $this->dispatch($request);
            $this->assertSame($status, $response->getStatus(), $name);
            $this->assertSame(['ok' => false, 'error' => $error], $this->jsonBody($response), $name);
        }
        $this->assertSame($before, $this->businessRows(), 'Request bị chặn không được ghi phim.');
    }

    public function testAdminCreatesMovieWithGeneratedSlugAndDbTimestamps(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $tag = bin2hex(random_bytes(4));
        $before = $this->dbNow();

        $response = $this->dispatch($this->post(self::PATH, $this->payload([
            'title' => "Đất Rừng Phương Nam: Bản đặc biệt! {$tag}",
            'original_title' => 'Song of the South',
            'overview' => "Dòng 1\nDòng 2 <b>đậm</b>",
            'duration_minutes' => '125',
            'release_date' => '2031-02-28',
            'age_rating' => 'T16',
            'poster_path' => 'https://image.example.com/posters/p.jpg',
            'status' => 'published',
        ]), $auth));

        $payload = $this->createdPayload($response);
        $after = $this->dbNow();
        $this->assertSame(['ok', 'outcome', 'movie_id', 'slug', 'updated_at'], array_keys($payload));
        $this->assertSame('created', $payload['outcome']);
        $this->assertSame("dat-rung-phuong-nam-ban-dac-biet-{$tag}", $payload['slug']);

        $row = $this->movieRow($payload['movie_id']);
        $this->assertSame($this->apiToken($row['updated_at']), $payload['updated_at']);
        $this->assertSame($row['created_at'], $row['updated_at']);
        $this->assertGreaterThanOrEqual($this->at($before), $row['created_at']);
        $this->assertLessThanOrEqual($this->at($after), $row['created_at']);
        $this->assertSame([
            'tmdb_id' => null,
            'slug' => $payload['slug'],
            'title' => "Đất Rừng Phương Nam: Bản đặc biệt! {$tag}",
            'title_en' => null,
            'original_title' => 'Song of the South',
            'overview' => "Dòng 1\nDòng 2 <b>đậm</b>",
            'overview_en' => null,
            'duration_minutes' => 125,
            'release_date' => '2031-02-28',
            'age_rating' => 'T16',
            'poster_path' => 'https://image.example.com/posters/p.jpg',
            'poster_path_en' => null,
            'backdrop_path' => null,
            'trailer_key' => null,
            'metadata_locale' => null,
            'metadata_synced_at' => null,
            'status' => 'published',
        ], array_diff_key($row, array_flip(['id', 'created_at', 'updated_at'])));
    }

    public function test_create_stores_english_fields(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->payload([
            'title_en' => 'Song of the South <b>EN</b>',
            'overview_en' => "Line 1\nLine 2",
            'poster_path_en' => 'https://image.example.com/posters/en.jpg',
        ]), $auth));

        $row = $this->movieRow($this->createdPayload($response)['movie_id']);
        $this->assertSame(['Song of the South <b>EN</b>', "Line 1\nLine 2", 'https://image.example.com/posters/en.jpg'],
            [$row['title_en'], $row['overview_en'], $row['poster_path_en']]);
    }

    public function testOptionalFieldsMayBeEmptyAndBecomeNull(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->payload([
            'title_en' => ' ',
            'original_title' => '',
            'overview' => "  \n ",
            'overview_en' => '',
            'release_date' => '',
            'age_rating' => '',
            'poster_path' => '',
            'poster_path_en' => '',
            'status' => 'draft',
        ]), $auth));

        $row = $this->movieRow($this->createdPayload($response)['movie_id']);
        foreach (['title_en', 'original_title', 'overview', 'overview_en', 'release_date', 'age_rating', 'poster_path',
            'poster_path_en'] as $column) {
            $this->assertNull($row[$column], "{$column} rỗng phải lưu NULL.");
        }
        $this->assertSame('draft', $row['status']);
    }

    public function testTitleLimitIs200CharactersCountedAsUnicode(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $title = str_repeat('Đ', 196) . bin2hex(random_bytes(2));

        $ok = $this->dispatch($this->post(self::PATH, $this->payload(['title' => $title]), $auth));
        $this->assertSame($title, $this->movieRow($this->createdPayload($ok)['movie_id'])['title']);

        $before = $this->businessRows();
        $tooLong = $this->dispatch($this->post(self::PATH, $this->payload(['title' => $title . 'x']), $auth));
        $this->assertJsonResponse($tooLong, 422, ['ok' => false, 'error' => 'invalid_movie', 'field' => 'title']);
        $this->assertSame($before, $this->businessRows());
    }

    #[DataProvider('invalidFieldProvider')]
    public function testBusinessValidationReturns422WithField(string $field, string $value): void
    {
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->payload([$field => $value]), $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_movie', 'field' => $field]);
        $this->assertSame($before, $this->businessRows());
    }

    /** @return array<string,array{string,string}> */
    public static function invalidFieldProvider(): array
    {
        return [
            'title empty' => ['title', ''],
            'title whitespace' => ['title', "   \t"],
            'title control char' => ['title', "Phim\x01"],
            'title newline' => ['title', "Phim\nmới"],
            'title invalid utf8' => ['title', "Phim \xC3\x28"],
            'original title too long' => ['original_title', str_repeat('a', 256)],
            'english title over 200' => ['title_en', str_repeat('E', 201)],
            'english title newline' => ['title_en', "Movie\nnew"],
            'overview control char' => ['overview', "Tóm tắt\x07"],
            'english overview control char' => ['overview_en', "Overview\x07"],
            'duration zero' => ['duration_minutes', '0'],
            'duration negative' => ['duration_minutes', '-5'],
            'duration above smallint' => ['duration_minutes', '65536'],
            'duration decimal' => ['duration_minutes', '90.5'],
            'duration leading zero' => ['duration_minutes', '090'],
            'duration letters' => ['duration_minutes', 'abc'],
            'duration empty' => ['duration_minutes', ''],
            'date impossible' => ['release_date', '2031-02-30'],
            'date not padded' => ['release_date', '2031-2-3'],
            'date below mysql range' => ['release_date', '0999-12-31'],
            'date with time' => ['release_date', '2031-02-03T00:00'],
            'age rating too long' => ['age_rating', str_repeat('C', 17)],
            'poster javascript' => ['poster_path', 'javascript:alert(1)'],
            'poster data uri' => ['poster_path', 'data:image/png;base64,AAAA'],
            'poster protocol relative' => ['poster_path', '//evil.example/p.jpg'],
            'poster ftp' => ['poster_path', 'ftp://example.com/p.jpg'],
            'poster userinfo' => ['poster_path', 'https://user@example.com/p.jpg'],
            'poster whitespace' => ['poster_path', '/assets/a b.jpg'],
            'poster backslash' => ['poster_path', '/\\evil.example'],
            'poster relative without slash' => ['poster_path', 'assets/p.jpg'],
            'poster too long' => ['poster_path', '/' . str_repeat('p', 500)],
            'english poster javascript' => ['poster_path_en', 'javascript:alert(1)'],
            'status archived' => ['status', 'archived'],
            'status unknown' => ['status', 'deleted'],
            'status empty' => ['status', ''],
        ];
    }

    #[DataProvider('posterContractProvider')]
    public function testPosterPathContract(string $posterPath, bool $valid): void
    {
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->payload(['poster_path' => $posterPath]), $auth));

        if ($valid) {
            $this->assertSame($posterPath, $this->movieRow($this->createdPayload($response)['movie_id'])['poster_path']);
            return;
        }
        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_movie', 'field' => 'poster_path']);
        $this->assertSame($before, $this->businessRows());
    }

    /** @return array<string,array{string,bool}> */
    public static function posterContractProvider(): array
    {
        $contract = json_decode(self::POSTER_CONTRACT_JSON, true, 4, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach (['valid' => true, 'invalid' => false] as $group => $valid) {
            foreach ($contract[$group] as $value) {
                $cases["{$group} {$value}"] = [$value, $valid];
            }
        }
        return $cases;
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
        $base = self::basePayload();
        $cases = [
            'missing title' => [array_diff_key($base, ['title' => true])],
            'missing overview' => [array_diff_key($base, ['overview' => true])],
            'array title' => [['title' => ['x']] + $base],
            'array status' => [['status' => ['published']] + $base],
        ];
        foreach (['slug', 'tmdb_id', 'backdrop_path', 'trailer_key', 'metadata_locale', 'metadata_synced_at', 'id', 'created_at', 'updated_at'] as $field) {
            $cases["forged {$field}"] = [$base + [$field => 'forged']];
        }
        return $cases;
    }

    public function testSlugCollisionUsesRealUniqueKeyAndRetriesWithSuffix(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $tag = bin2hex(random_bytes(4));
        // Phim có sẵn giữ đúng slug mà title mới sẽ sinh ra; service không SELECT kiểm trước.
        $this->insertMovie(['slug' => "phim-trung-slug-{$tag}", 'tmdb_id' => null]);

        $response = $this->dispatch($this->post(self::PATH, $this->payload(['title' => "Phim trùng slug {$tag}"]), $auth));

        $payload = $this->createdPayload($response);
        $this->assertMatchesRegularExpression("/\\Aphim-trung-slug-{$tag}-[0-9a-f]{6}\\z/", $payload['slug']);
        $this->assertSame($payload['slug'], $this->movieRow($payload['movie_id'])['slug']);
    }

    public function testTitleWithoutLatinCharactersGetsFallbackSlug(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->payload(['title' => '!!! ### 映画']), $auth));

        $this->assertMatchesRegularExpression('/\Aphim(?:-[0-9a-f]{6})?\z/', $this->createdPayload($response)['slug']);
    }

    public function testSlugRetryIsBoundedAndOnlyForSlugCollisions(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $slugDouble = new AdminMovieInsertFailingPdo($this->databaseDsn(), 'uq_movies_slug');
        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->payload(), $auth),
            new Database(null, $slugDouble)
        ));
        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'slug_conflict']);
        $this->assertSame(5, $slugDouble->insertAttempts, 'Chỉ thử tối đa 5 slug.');

        $otherKey = new AdminMovieInsertFailingPdo($this->databaseDsn(), 'uq_movies_tmdb_id');
        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->payload(), $auth),
            new Database(null, $otherKey)
        ));
        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $otherKey->insertAttempts, 'Trùng UQ khác slug không được retry.');
        $this->assertStringNotContainsString('Duplicate', $response->getBody());

        $this->assertSame($before, $this->businessRows(), 'Hai lần thất bại đều đã rollback, không ghi phim.');
    }

    public function testBeginFailureIsDefiniteRollbackNotUnknown(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $double = new AdminMovieBeginFailingPdo($this->databaseDsn());

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->payload(), $auth),
            new Database(null, $double)
        ));

        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $double->beginAttempts, 'Lỗi phải đến từ transaction của service.');
        $this->assertSame($before, $this->businessRows());
    }

    public function testCommitOutcomeUnknownReturns503WithCandidateIdWithoutRetrying(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $tag = bin2hex(random_bytes(4));
        $ackLost = new AdminMovieCommitLosesAckPdo($this->databaseDsn());
        // Mốc để chứng minh StartSession lưu phiên sau khi service bỏ connection (P6 T10, review nhánh P6-02).
        $sessionId = $this->sessionIdFromCookie($auth['secret']);
        $this->assertIsString($sessionId);
        $marker = time() - 60;
        $this->authPdo()->prepare('UPDATE sessions SET last_activity = ? WHERE id = ?')->execute([$marker, $sessionId]);

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->payload(['title' => "Mất ACK {$tag}"]), $auth),
            new Database(null, $ackLost)
        ));

        $this->assertSame(503, $response->getStatus());
        $payload = $this->jsonBody($response);
        $this->assertSame(['ok', 'error', 'movie_id'], array_keys($payload));
        $this->assertSame('commit_outcome_unknown', $payload['error']);
        $this->trackId('movies', $payload['movie_id']);
        $this->assertSame(1, $ackLost->commitAttempts, 'Không retry commit.');
        $this->assertSame("Mất ACK {$tag}", $this->movieRow($payload['movie_id'])['title'], 'Commit thật đã ghi.');
        $this->assertStringNotContainsString(AdminMovieCommitLosesAckPdo::MESSAGE_MARKER, $response->getBody());

        // Response 503 vẫn phát cookie của đúng phiên; phiên được lưu trên kết nối mới (đọc bằng PDO độc lập)
        // và vẫn dùng được: POST kế tiếp bằng cookie vừa nhận, cùng token CSRF.
        $reissued = $this->lastKernelSessionCookie();
        $this->assertNotNull($reissued, 'Response sau lỗi commit phải phát cookie cinema_session.');
        $this->assertSame($sessionId, $this->sessionIdFromCookie($reissued));
        $saved = $this->authPdo()->prepare('SELECT last_activity FROM sessions WHERE id = ?');
        $saved->execute([$sessionId]);
        $this->assertGreaterThan($marker, (int) $saved->fetchColumn(), 'StartSession phải lưu phiên sau lỗi commit.');
        $next = ['secret' => $reissued, 'token' => $auth['token']];
        $this->createdPayload($this->dispatch($this->post(self::PATH, $this->payload(['title' => "Sau mất ACK {$tag}"]), $next)));
    }

    // ==============================================================

    /** @return array<string,string> */
    private static function basePayload(): array
    {
        return [
            'title' => 'Phim tạo ' . bin2hex(random_bytes(4)),
            'title_en' => '',
            'original_title' => 'Created Movie',
            'overview' => 'Tóm tắt',
            'overview_en' => '',
            'duration_minutes' => '110',
            'release_date' => '2031-06-01',
            'age_rating' => 'P',
            'poster_path' => '/assets/img/created.jpg',
            'poster_path_en' => '',
            'status' => 'draft',
        ];
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge(self::basePayload(), $overrides);
    }

    /**
     * Mọi request trong class đi qua đây: phản hồi 201 của chính request vừa gửi được track theo
     * đúng `movie_id` NGAY sau dispatch, trước mọi assertion về status mong đợi — nên ca negative
     * bị tạo nhầm (regression) vẫn đỏ nhưng teardown biết exact id để dọn. 201 mà không đọc được
     * `outcome=created` + `movie_id` dương ⇒ fail-closed, không đoán id.
     */
    private function dispatch(Request $request, ?Database $database = null): Response
    {
        $response = $this->dispatchRoute($request, $database);
        if ($request->getMethod() === 'POST' && $request->getPath() === self::PATH && $response->getStatus() === 201) {
            $payload = json_decode($response->getBody(), true);
            $movieId = is_array($payload) ? ($payload['movie_id'] ?? null) : null;
            if (!is_array($payload) || ($payload['outcome'] ?? null) !== 'created' || !is_int($movieId) || $movieId <= 0) {
                $this->fail('201 nhưng phản hồi không cho biết ownership; không track, cần kiểm tay: ' . $response->getBody());
            }
            $this->trackId('movies', $movieId);
        }
        return $response;
    }

    /** @return array{ok:bool,outcome:string,movie_id:int,slug:string,updated_at:string} */
    private function createdPayload(Response $response): array
    {
        // Id đã được track trong dispatch(); ở đây chỉ kiểm hình dạng phản hồi thành công.
        $this->assertSame(201, $response->getStatus(), $response->getBody());
        $payload = $this->jsonBody($response);
        $this->assertIsInt($payload['movie_id'] ?? null);
        $this->assertContains($payload['movie_id'], $this->ids['movies'] ?? []);
        $this->assertTrue($payload['ok']);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/', $payload['updated_at']);
        return $payload;
    }
}

/** Ném lỗi trùng UQ `$index` (đúng errorInfo của MySQL 1062) ở mọi INSERT phim; còn lại dùng DB thật. */
final class AdminMovieInsertFailingPdo extends PDO
{
    public int $insertAttempts = 0;

    public function __construct(string $dsn, private readonly string $index)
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
        if (str_starts_with(strtolower(ltrim($query)), 'insert into `movies`')) {
            $this->insertAttempts++;
            $e = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'x' for key 'movies.{$this->index}'");
            $e->errorInfo = ['23000', 1062, "Duplicate entry 'x' for key 'movies.{$this->index}'"];
            throw $e;
        }

        return parent::prepare($query, $options);
    }
}

/** beginTransaction() lỗi trước mọi DML: kết quả chắc chắn là chưa ghi. */
final class AdminMovieBeginFailingPdo extends PDO
{
    public int $beginAttempts = 0;

    public function __construct(string $dsn)
    {
        parent::__construct(
            $dsn,
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    public function beginTransaction(): bool
    {
        $this->beginAttempts++;
        throw new PDOException('admin movie simulated begin failure');
    }
}

/** Commit thật rồi mô phỏng client mất ACK. */
final class AdminMovieCommitLosesAckPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin movie simulated lost commit acknowledgement';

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
        throw new PDOException(self::MESSAGE_MARKER);
    }
}
