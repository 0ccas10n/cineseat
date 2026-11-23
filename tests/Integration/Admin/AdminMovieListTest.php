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
 * Kiểm tra API admin đọc danh sách phim qua production route và MySQL verify.
 *
 * DB verify có thể đã có phim khác: kết quả kỳ vọng tính từ chính bảng `movies`
 * ngay trước request, và bảng phải không đổi sau request (nếu đổi, có writer khác
 * đang chạy và test báo lỗi thay vì so nhầm).
 */
final class AdminMovieListTest extends TestCase
{
    use AuthFixtureTrait;

    private const PATH = '/api/admin/movies';
    private const ITEM_KEYS = [
        'id', 'slug', 'title', 'original_title', 'duration_minutes',
        'release_date', 'age_rating', 'status', 'updated_at',
    ];

    private Database $database;
    /** @var array<string,mixed> */
    private array $appConfig;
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

        try {
            // Phim fixture không có suất/genre nên xoá thẳng theo đúng id đã tạo.
            if ($this->movieIds !== []) {
                $placeholders = implode(',', array_fill(0, count($this->movieIds), '?'));
                $this->authPdo()->prepare("DELETE FROM movies WHERE id IN ({$placeholders})")
                    ->execute($this->movieIds);
            }
        } finally {
            $this->cleanupTracked();
        }
        $this->assertSame($this->baseline, $this->rowCounts(), 'Cleanup phải giữ nguyên dữ liệu có sẵn.');
    }

    public function testGuestCannotListMovies(): void
    {
        $fixture = $this->makeMovieFixture();

        $response = $this->dispatch(Request::forTest('GET', self::PATH));

        $this->assertJsonResponse($response, 401, ['ok' => false, 'error' => 'unauthenticated']);
        $this->assertStringNotContainsString($fixture['tag'], $response->getBody());
    }

    public function testCustomerCannotListMovies(): void
    {
        $fixture = $this->makeMovieFixture();
        $auth = $this->authenticatedFixture('customer');

        $response = $this->dispatch($this->request([], $auth['secret']));

        $this->assertJsonResponse($response, 403, ['ok' => false, 'error' => 'forbidden']);
        $this->assertStringNotContainsString($fixture['tag'], $response->getBody());
    }

    public function testAdminListsEveryStatusWithWhitelistWithoutCsrfOrWrites(): void
    {
        $fixture = $this->makeMovieFixture();
        $auth = $this->authenticatedFixture('admin');
        // Chụp sau mọi fixture/session, ngay trước request; GET không gửi CSRF token.
        $before = $this->movieRows();
        $expectedIds = $this->latestMovieIds(21);

        $response = $this->dispatch($this->request([], $auth['secret']));

        $this->assertSame($before, $this->movieRows(), 'GET danh sách không được đổi bảng movies.');
        $this->assertSame(200, $response->getStatus());
        $payload = $this->jsonBody($response);
        $this->assertSame(['ok', 'items', 'pagination'], array_keys($payload));
        $this->assertTrue($payload['ok']);
        $this->assertSame(
            ['page' => 1, 'per_page' => 20, 'has_more' => count($expectedIds) > 20],
            $payload['pagination']
        );
        $this->assertSame(array_slice($expectedIds, 0, 20), array_column($payload['items'], 'id'));
        foreach ($payload['items'] as $item) {
            $this->assertSame(self::ITEM_KEYS, array_keys($item));
            $this->assertIsInt($item['id']);
            $this->assertIsInt($item['duration_minutes']);
        }

        $items = array_values(array_filter(
            $payload['items'],
            static fn(array $item): bool => in_array($item['id'], $fixture['ids'], true)
        ));
        // Ba trạng thái, mới tạo trước: archived, published, draft.
        $this->assertSame([
            [
                'id' => $fixture['ids'][2],
                'slug' => 'admin-movie-archived-' . $fixture['tag'],
                'title' => '<b>Phim</b> & "lưu trữ" <script>x</script>',
                'original_title' => 'Archived Original',
                'duration_minutes' => 140,
                'release_date' => '1999-12-31',
                'age_rating' => 'C18',
                'status' => 'archived',
                'updated_at' => '2098-12-03T04:05:06.000001Z',
            ],
            [
                'id' => $fixture['ids'][1],
                'slug' => 'admin-movie-published-' . $fixture['tag'],
                'title' => 'Admin movie published',
                'original_title' => 'Published Original',
                'duration_minutes' => 120,
                'release_date' => '2030-05-17',
                'age_rating' => 'T13',
                'status' => 'published',
                'updated_at' => '2098-12-02T03:04:05.654321Z',
            ],
            [
                'id' => $fixture['ids'][0],
                'slug' => 'admin-movie-draft-' . $fixture['tag'],
                'title' => 'Admin movie draft',
                'original_title' => null,
                'duration_minutes' => 95,
                'release_date' => null,
                'age_rating' => null,
                'status' => 'draft',
                'updated_at' => null,
            ],
        ], $items);
        // Markup nằm nguyên văn trong chuỗi JSON (escape là việc của nơi hiển thị).
        $this->assertStringContainsString('<b>Phim</b>', $response->getBody());
    }

    public function testPaginationUsesIdDescAndDropsProbeRow(): void
    {
        $this->makeMovieFixture();
        $auth = $this->authenticatedFixture('admin');
        $expectedIds = $this->latestMovieIds(5);
        $this->assertGreaterThanOrEqual(3, count($expectedIds));

        $first = $this->jsonBody($this->dispatch($this->request(['page' => '1', 'per_page' => '2'], $auth['secret'])));
        $second = $this->jsonBody($this->dispatch($this->request(['page' => '2', 'per_page' => '2'], $auth['secret'])));

        $this->assertSame($expectedIds, $this->latestMovieIds(5), 'Bảng movies đổi trong lúc test.');
        $this->assertSame(array_slice($expectedIds, 0, 2), array_column($first['items'], 'id'));
        $this->assertSame(['page' => 1, 'per_page' => 2, 'has_more' => true], $first['pagination']);
        $this->assertSame(array_slice($expectedIds, 2, 2), array_column($second['items'], 'id'));
        $this->assertSame(
            ['page' => 2, 'per_page' => 2, 'has_more' => count($expectedIds) > 4],
            $second['pagination']
        );
    }

    public function testPerPageBoundsAreAccepted(): void
    {
        $this->makeMovieFixture();
        $auth = $this->authenticatedFixture('admin');
        $expectedIds = $this->latestMovieIds(101);

        $one = $this->jsonBody($this->dispatch($this->request(['per_page' => '1'], $auth['secret'])));
        $max = $this->jsonBody($this->dispatch($this->request(['per_page' => '100'], $auth['secret'])));

        $this->assertSame($expectedIds, $this->latestMovieIds(101), 'Bảng movies đổi trong lúc test.');
        $this->assertSame([$expectedIds[0]], array_column($one['items'], 'id'));
        $this->assertSame(['page' => 1, 'per_page' => 1, 'has_more' => true], $one['pagination']);
        $this->assertSame(array_slice($expectedIds, 0, 100), array_column($max['items'], 'id'));
        $this->assertSame(
            ['page' => 1, 'per_page' => 100, 'has_more' => count($expectedIds) > 100],
            $max['pagination']
        );
    }

    public function testPageBeyondDataReturnsEmptyItems(): void
    {
        $auth = $this->authenticatedFixture('admin');
        // Trang đầu tiên nằm hẳn sau dữ liệu hiện có; không xoá dữ liệu để tạo ca rỗng.
        $page = intdiv($this->movieCount(), 100) + 2;

        $payload = $this->jsonBody($this->dispatch($this->request([
            'page' => (string) $page,
            'per_page' => '100',
        ], $auth['secret'])));

        $this->assertSame([], $payload['items']);
        $this->assertSame(['page' => $page, 'per_page' => 100, 'has_more' => false], $payload['pagination']);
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
            'page letters' => [['page' => 'abc']],
            'page empty' => [['page' => '']],
            'page overflow' => [['page' => '999999999999999999999999999999']],
            'per page array' => [['per_page' => ['20']]],
            'per page zero' => [['per_page' => '0']],
            'per page negative' => [['per_page' => '-5']],
            'per page decimal' => [['per_page' => '2.5']],
            'per page leading zero' => [['per_page' => '020']],
            'per page letters' => [['per_page' => 'ten']],
            'per page above max' => [['per_page' => '101']],
            'per page overflow' => [['per_page' => '999999999999999999999999999999']],
            'offset overflow' => [['page' => (string) PHP_INT_MAX, 'per_page' => '100']],
        ];
    }

    public function testListPersistenceFailureReturnsSafe503(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $fault = new AdminMovieListFailingPdo($this->databaseDsn());

        $response = $this->dispatch(
            $this->request([], $auth['secret']),
            new Database(null, $fault)
        );

        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $fault->triggerCount);
        $this->assertStringNotContainsString(AdminMovieListFailingPdo::MESSAGE_MARKER, $response->getBody());
        $this->assertStringNotContainsString('SELECT', $response->getBody());
        $this->assertStringNotContainsString('movies', $response->getBody());
    }

    /**
     * Ba phim draft → published → archived (id tăng dần), timestamp có microsecond khác 0.
     *
     * @return array{ids:list<int>,tag:string}
     */
    private function makeMovieFixture(): array
    {
        $tag = bin2hex(random_bytes(6));
        $stmt = $this->authPdo()->prepare(
            'INSERT INTO movies (slug, title, original_title, duration_minutes, release_date, age_rating,
                                 status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $rows = [
            ['admin-movie-draft-' . $tag, 'Admin movie draft', null, 95, null, null, 'draft', null, null],
            [
                'admin-movie-published-' . $tag, 'Admin movie published', 'Published Original', 120,
                '2030-05-17', 'T13', 'published', '2098-12-01 00:00:00.111111', '2098-12-02 03:04:05.654321',
            ],
            [
                'admin-movie-archived-' . $tag, '<b>Phim</b> & "lưu trữ" <script>x</script>', 'Archived Original',
                140, '1999-12-31', 'C18', 'archived', '2098-12-01 00:00:00.222222', '2098-12-03 04:05:06.000001',
            ],
        ];
        $ids = [];
        foreach ($rows as $row) {
            $stmt->execute($row);
            $id = (int) $this->authPdo()->lastInsertId();
            $this->movieIds[] = $id;
            $ids[] = $id;
        }

        return ['ids' => $ids, 'tag' => $tag];
    }

    /** @return list<int> Id phim mới nhất theo đúng thứ tự API dùng. */
    private function latestMovieIds(int $limit): array
    {
        $stmt = $this->authPdo()->prepare('SELECT id FROM movies ORDER BY id DESC LIMIT :limit');
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function movieCount(): int
    {
        return (int) $this->authPdo()->query('SELECT COUNT(*) FROM movies')->fetchColumn();
    }

    /** @return list<array<string,mixed>> Toàn bộ nội dung bảng movies, kể cả cột không trả qua API. */
    private function movieRows(): array
    {
        return $this->authPdo()->query('SELECT * FROM movies ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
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
            'admin-movie-list-' . bin2hex(random_bytes(12)) . '@example.com',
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
        $registerRoutes = require dirname(__DIR__, 3) . '/routes/legacy.php';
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

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['users', 'user_roles', 'user_sessions', 'movies'] as $table) {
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

/** PDO test double chỉ ném tại SELECT danh sách phim; guard vẫn dùng DB thật. */
final class AdminMovieListFailingPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin movie list simulated persistence failure';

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
        if (str_starts_with($sql, 'select id, slug, title, original_title, duration_minutes')) {
            $this->triggerCount++;
            throw new PDOException(self::MESSAGE_MARKER . ': SELECT movies');
        }

        return parent::prepare($query, $options);
    }
}
