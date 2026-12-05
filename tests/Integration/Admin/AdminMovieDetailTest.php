<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Support\TestDatabase as Database;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `GET /api/admin/movies/detail?movie_id=N` qua route thật trên DB verify. */
final class AdminMovieDetailTest extends TestCase
{
    use AdminMovieFixtureTrait;

    private const PATH = '/api/admin/movies/detail';
    private const DETAIL_KEYS = [
        'id', 'slug', 'title', 'title_en', 'original_title', 'overview', 'overview_en', 'duration_minutes',
        'release_date', 'age_rating', 'poster_path', 'poster_path_en', 'status', 'created_at', 'updated_at',
    ];

    protected function setUp(): void
    {
        $this->movieFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->movieFixtureTearDown('AdminMovieDetailTest');
    }

    public function testGuestIsRejected(): void
    {
        $movieId = $this->insertMovie();
        $slug = (string) $this->movieRow($movieId)['slug'];

        $response = $this->dispatch($this->get(self::PATH, ['movie_id' => (string) $movieId], null));

        $this->assertJsonResponse($response, 401, ['ok' => false, 'error' => 'unauthenticated']);
        $this->assertStringNotContainsString($slug, $response->getBody());
    }

    public function testCustomerIsRejected(): void
    {
        $movieId = $this->insertMovie();
        $slug = (string) $this->movieRow($movieId)['slug'];
        $auth = $this->authenticatedFixture('customer');

        $response = $this->dispatch($this->get(self::PATH, ['movie_id' => (string) $movieId], $auth));

        $this->assertJsonResponse($response, 403, ['ok' => false, 'error' => 'forbidden']);
        $this->assertStringNotContainsString($slug, $response->getBody());
    }

    public function testAdminReadsWhitelistWithMicrosecondUtcAndWithoutWrites(): void
    {
        $movieId = $this->insertMovie([
            'title' => '<b>Phim</b> & "trích dẫn" <script>x</script>',
            'title_en' => 'English <b>title</b>',
            'overview_en' => "English\noverview",
            'status' => 'archived',
        ]);
        $row = $this->movieRow($movieId);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->get(self::PATH, ['movie_id' => (string) $movieId], $auth));

        $this->assertSame($before, $this->businessRows(), 'GET chi tiết không được ghi dữ liệu nghiệp vụ.');
        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'movie' => [
                'id' => $movieId,
                'slug' => $row['slug'],
                'title' => '<b>Phim</b> & "trích dẫn" <script>x</script>',
                'title_en' => 'English <b>title</b>',
                'original_title' => 'Fixture Original',
                'overview' => "Dòng 1\nDòng 2",
                'overview_en' => "English\noverview",
                'duration_minutes' => 118,
                'release_date' => '2031-04-05',
                'age_rating' => 'T13',
                'poster_path' => $row['poster_path'],
                'poster_path_en' => null,
                'status' => 'archived',
                'created_at' => '2030-01-01T00:00:00.000001Z',
                'updated_at' => '2030-01-02T03:04:05.654321Z',
            ],
        ]);
        $body = $response->getBody();
        foreach (['tmdb_id', 'backdrop', 'trailer', 'metadata', (string) $row['tmdb_id'], (string) $row['trailer_key']] as $hidden) {
            $this->assertStringNotContainsString($hidden, $body, "Detail không được trả {$hidden}.");
        }
    }

    public function testLegacyNullColumnsStayNull(): void
    {
        $movieId = $this->insertMovie([
            'tmdb_id' => null,
            'original_title' => null,
            'overview' => null,
            'release_date' => null,
            'age_rating' => null,
            'poster_path' => null,
            'backdrop_path' => null,
            'trailer_key' => null,
            'metadata_locale' => null,
            'metadata_synced_at' => null,
            'status' => 'draft',
            'created_at' => null,
            'updated_at' => null,
        ]);
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->get(self::PATH, ['movie_id' => (string) $movieId], $auth));

        $this->assertSame(200, $response->getStatus());
        $movie = $this->jsonBody($response)['movie'];
        $this->assertSame(self::DETAIL_KEYS, array_keys($movie));
        foreach (['title_en', 'original_title', 'overview', 'overview_en', 'release_date', 'age_rating', 'poster_path', 'poster_path_en', 'created_at', 'updated_at'] as $key) {
            $this->assertNull($movie[$key], "{$key} phải là null.");
        }
        $this->assertSame('draft', $movie['status']);
        $this->assertIsInt($movie['id']);
        $this->assertIsInt($movie['duration_minutes']);
    }

    public function testUnknownMovieReturns404(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->get(self::PATH, ['movie_id' => (string) PHP_INT_MAX], $auth));

        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'movie_not_found']);
    }

    /** @param array<string,mixed> $query */
    #[DataProvider('invalidQueryProvider')]
    public function testInvalidMovieIdReturns400(array $query): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->get(self::PATH, $query, $auth));

        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'invalid_request']);
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function invalidQueryProvider(): array
    {
        return [
            'missing' => [[]],
            'zero' => [['movie_id' => '0']],
            'negative' => [['movie_id' => '-1']],
            'leading zero' => [['movie_id' => '01']],
            'letters' => [['movie_id' => 'abc']],
            'decimal' => [['movie_id' => '1.5']],
            'empty' => [['movie_id' => '']],
            'array' => [['movie_id' => ['1']]],
            'overflow' => [['movie_id' => '99999999999999999999999']],
        ];
    }

    public function testPersistenceFailureReturnsSafe503(): void
    {
        $movieId = $this->insertMovie();
        $auth = $this->authenticatedFixture('admin');
        $fault = new AdminMovieDetailFailingPdo($this->databaseDsn());

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->get(self::PATH, ['movie_id' => (string) $movieId], $auth),
            new Database(null, $fault)
        ));

        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $fault->triggerCount);
        $this->assertStringNotContainsString(AdminMovieDetailFailingPdo::MESSAGE_MARKER, $response->getBody());
        $this->assertStringNotContainsString('SELECT', $response->getBody());
    }
}

/** PDO test double chỉ ném tại SELECT chi tiết phim; guard vẫn dùng DB thật. */
final class AdminMovieDetailFailingPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin movie detail simulated persistence failure';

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
        if (str_starts_with($sql, 'select `id`, `slug`, `title`, `title_en`, `original_title`, `overview`')) {
            $this->triggerCount++;
            throw new PDOException(self::MESSAGE_MARKER . ': SELECT movies');
        }

        return parent::prepare($query, $options);
    }
}
