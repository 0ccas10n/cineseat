<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Support\TestResponse as Response;
use App\Tests\Support\TmdbFake;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * API nhập phim TMDB của quản trị (M6) qua kernel thật; TMDB giả.
 *
 * @group integration
 */
final class AdminTmdbApiTest extends TestCase
{
    use AdminMovieFixtureTrait;

    private const SEARCH = '/api/admin/tmdb/search';
    private const PREVIEW = '/api/admin/tmdb/preview';
    private const IMPORTED = '/api/admin/tmdb/imported';
    private const IMPORT = '/api/admin/tmdb/import';
    private const TOKEN = 'fixture-tmdb-token';

    private Factory $http;
    private TmdbFake $tmdb;
    private int $tmdbId;
    /** Chỉ dọn theo `tmdb_id` sau khi đã thấy khóa đó trống dưới lock fixture. */
    private bool $ownsTmdbKey = false;

    protected function setUp(): void
    {
        $this->movieFixtureSetUp();
        $this->http = new Factory();
        $this->tmdb = TmdbFake::attach($this->http);
        $this->tmdbId = random_int(1_000_000_000, 1_400_000_000);
        $taken = $this->authPdo()->prepare('SELECT COUNT(*) FROM movies WHERE tmdb_id = ?');
        $taken->execute([$this->tmdbId]);
        $this->assertSame(0, (int) $taken->fetchColumn(), 'Khóa TMDB của ca phải trống.');
        $this->ownsTmdbKey = true;
        $document = ['title' => 'API TMDB ' . $this->tmdbId, 'genres' => []] + TmdbFake::fullMovie($this->tmdbId);
        $this->tmdb->movie($this->tmdbId, $document);
        $this->tmdb->movie($this->tmdbId, $document, 'en-US'); // poster lấy theo `cinema.tmdb.poster_language`
        $this->tmdb->search(['total_pages' => 3, 'results' => [
            ['id' => $this->tmdbId, 'title' => 'API TMDB', 'poster_path' => '/p.jpg', 'adult' => false],
        ]]);
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        if ($this->lockHeld && $this->ownsTmdbKey) {
            $statement = $this->authPdo()->prepare('SELECT id FROM movies WHERE tmdb_id = ?');
            $statement->execute([$this->tmdbId]);
            $id = $statement->fetchColumn();
            if ($id !== false && !in_array((int) $id, $this->ids['movies'] ?? [], true)) {
                $this->ids['movies'][] = (int) $id;
            }
        }
        $this->movieFixtureTearDown('AdminTmdbApiTest');
    }

    public function testSearchPreviewImportFlow(): void
    {
        $admin = $this->authenticatedFixture('admin');

        $search = $this->ok($this->read(self::SEARCH, ['q' => ' API ', 'page' => '2'], $admin));
        $this->assertSame(['page' => 2, 'total_pages' => 3], $search['pagination']);
        $this->assertSame([$this->tmdbId, null, TmdbFake::IMAGE_BASE . 'w500/p.jpg'], [
            $search['items'][0]['tmdb_id'], $search['items'][0]['movie_id'], $search['items'][0]['poster_url'],
        ]);

        $preview = $this->ok($this->read(self::PREVIEW, ['tmdb_id' => (string) $this->tmdbId], $admin));
        $this->assertNull($preview['existing']);
        $this->assertNull($preview['same_title_movie_id']);
        $this->assertSame(136, $preview['tmdb']['duration_minutes']);
        $this->assertArrayNotHasKey('adult', $preview['tmdb']);

        $created = $this->ok($this->confirm($preview, $admin), 201);
        $this->assertSame('created', $created['outcome']);
        $movieId = $created['movie_id'];
        $this->assertSame('draft', $this->movieRow($movieId)['status']);

        $search = $this->ok($this->read(self::SEARCH, ['q' => 'API'], $admin));
        $this->assertSame($movieId, $search['items'][0]['movie_id']);

        $preview = $this->ok($this->read(self::PREVIEW, ['tmdb_id' => (string) $this->tmdbId], $admin));
        $row = $this->movieRow($movieId);
        $this->assertSame($this->apiToken($row['updated_at']), $preview['existing']['updated_at']);
        $this->assertSame($this->apiToken($row['metadata_synced_at']), $preview['existing']['metadata_synced_at']);
        $again = $this->ok($this->confirm($preview, $admin));
        $this->assertSame(['unchanged', $movieId], [$again['outcome'], $again['movie_id']]);

        $imported = $this->ok($this->read(self::IMPORTED, ['per_page' => '100'], $admin));
        $item = $this->itemFor($imported, $movieId);
        $this->assertSame([$this->tmdbId, 'draft', false], [$item['tmdb_id'], $item['status'], $item['stale']]);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/D', $item['metadata_synced_at']);
    }

    public function testImportedMarksStale(): void
    {
        $admin = $this->authenticatedFixture('admin');
        $at = fn (string $age): string => $this->at($this->dbNow()->modify($age));
        $never = $this->insertMovie(['metadata_synced_at' => null]);
        $old = $this->insertMovie(['metadata_synced_at' => $at('-151 days')]);
        $fresh = $this->insertMovie(['metadata_synced_at' => $at('-149 days')]);

        $imported = $this->ok($this->read(self::IMPORTED, ['per_page' => '100'], $admin));

        $this->assertSame([true, true, false], array_map(
            fn (int $id): bool => $this->itemFor($imported, $id)['stale'], [$never, $old, $fresh]
        ));
    }

    /** @return array<string,array{0:string,1:?int,2:int,3:string}> */
    public static function tmdbFailures(): array
    {
        return [
            'chưa cấu hình' => ['', null, 503, 'tmdb_not_configured'],
            'token sai' => [self::TOKEN, 401, 502, 'tmdb_unauthorized'],
            'không tìm thấy' => [self::TOKEN, 404, 404, 'tmdb_not_found'],
            'quá tần suất' => [self::TOKEN, 429, 429, 'tmdb_rate_limited'],
            'TMDB lỗi' => [self::TOKEN, 500, 502, 'tmdb_unavailable'],
        ];
    }

    #[DataProvider('tmdbFailures')]
    public function testTmdbFailuresAreFixedCodesWithoutToken(string $token, ?int $tmdbStatus, int $status, string $code): void
    {
        Sleep::fake();
        $admin = $this->authenticatedFixture('admin');
        $this->tmdb->failStatus = $tmdbStatus;
        $before = $this->businessRows();

        foreach ([
            $this->read(self::PREVIEW, ['tmdb_id' => (string) $this->tmdbId], $admin, $token),
            $this->confirm(['tmdb' => ['tmdb_id' => $this->tmdbId, 'fingerprint' => str_repeat('a', 64)],
                'existing' => null], $admin, token: $token),
        ] as $response) {
            $this->assertJsonResponse($response, $status, ['ok' => false, 'error' => $code]);
            $this->assertSame('no-store', $this->cacheControl($response));
        }
        $this->assertSame($before, $this->businessRows());
        if ($token === '') {
            $this->assertSame(0, $this->tmdb->requests);
        }
    }

    public function testServiceRejectionsAreFixedCodes(): void
    {
        $admin = $this->authenticatedFixture('admin');
        $preview = $this->ok($this->read(self::PREVIEW, ['tmdb_id' => (string) $this->tmdbId], $admin));

        $changed = $preview;
        $changed['tmdb']['fingerprint'] = str_repeat('0', 64);
        $this->assertJsonResponse($this->confirm($changed, $admin), 409, ['ok' => false, 'error' => 'preview_changed']);
        $this->assertJsonResponse($this->confirm($preview, $admin, duration: '0'), 400,
            ['ok' => false, 'error' => 'invalid_duration']);
    }

    /** @return array<string,array{0:string,1:array<string,mixed>}> */
    public static function badReads(): array
    {
        return [
            'q thiếu' => [self::SEARCH, []],
            'q trắng' => [self::SEARCH, ['q' => '   ']],
            'q quá dài' => [self::SEARCH, ['q' => str_repeat('a', 101)]],
            'q có ký tự điều khiển' => [self::SEARCH, ['q' => "a\nb"]],
            'q là mảng' => [self::SEARCH, ['q' => ['a']]],
            'page quá lớn' => [self::SEARCH, ['q' => 'a', 'page' => '501']],
            'page 0' => [self::SEARCH, ['q' => 'a', 'page' => '0']],
            'tmdb_id thiếu' => [self::PREVIEW, []],
            'tmdb_id 0' => [self::PREVIEW, ['tmdb_id' => '0']],
            'tmdb_id vượt INT' => [self::PREVIEW, ['tmdb_id' => '2147483648']],
            'per_page quá lớn' => [self::IMPORTED, ['per_page' => '101']],
        ];
    }

    /** @param array<string,mixed> $query */
    #[DataProvider('badReads')]
    public function testInvalidQueryIsRejected(string $path, array $query): void
    {
        $admin = $this->authenticatedFixture('admin');

        $this->assertJsonResponse($this->read($path, $query, $admin), 400, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame(0, $this->tmdb->requests);
    }

    /** @return array<string,array{0:string,1:mixed}> */
    public static function badForms(): array
    {
        return [
            'tmdb_id chữ' => ['tmdb_id', 'x'],
            'tmdb_id vượt INT' => ['tmdb_id', '2147483648'],
            'fingerprint ngắn' => ['fingerprint', 'abc'],
            'fingerprint hoa' => ['fingerprint', str_repeat('A', 64)],
            'movie_id chữ' => ['movie_id', 'x'],
            'token sai dạng' => ['expected_updated_at', '2030-01-01 00:00:00'],
            'thời lượng lẻ' => ['duration_minutes', '1.5'],
            'thiếu trường' => ['duration_minutes', null],
            'trường là mảng' => ['movie_id', ['1']],
        ];
    }

    #[DataProvider('badForms')]
    public function testInvalidImportFormIsRejected(string $field, mixed $value): void
    {
        $admin = $this->authenticatedFixture('admin');
        $form = $this->form();
        if ($value === null) {
            unset($form[$field]);
        } else {
            $form[$field] = $value;
        }

        $response = $this->dispatch($this->post(self::IMPORT, $form, $admin));

        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame(0, $this->tmdb->requests);
    }

    public function testImportNeedsCsrfAndCatalogPermission(): void
    {
        $before = $this->businessRows();
        $staff = $this->authenticatedFixture('staff');
        $admin = $this->authenticatedFixture('admin');

        foreach ([[null, null, 401], [$staff, null, 403], [$admin, '', 403]] as [$who, $csrf, $status]) {
            $response = $this->send($this->post(self::IMPORT, $this->form(), $who, $csrf));
            $this->assertSame($status, $response->getStatus(), $response->getBody());
            $this->assertSame('no-store', $this->cacheControl($response));
        }
        $this->assertSame($before, $this->businessRows());
        $this->assertSame(0, $this->tmdb->requests);
    }

    public function testImportPageIsAnAdminShellLinkingToCredits(): void
    {
        $admin = $this->authenticatedFixture('admin');

        $response = $this->read('/admin/movies/import', [], $admin);

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $this->cacheControl($response));
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getBody());
        libxml_clear_errors();
        $page = new \DOMXPath($document);
        $root = $page->query('//*[@id="admin-tmdb"]')->item(0);
        $this->assertNotNull($root);
        $this->assertSame(
            [self::SEARCH, self::PREVIEW, self::IMPORTED, self::IMPORT, $admin['token']],
            array_map(static fn (string $name): string => $root->getAttribute($name), [
                'data-search-api', 'data-preview-api', 'data-imported-api', 'data-import-api', 'data-csrf-token',
            ])
        );
        $this->assertSame(1, $page->query('//main//a[@href="/about"]')->length);
        $this->assertSame(1, $page->query('//nav//a[@href="/admin/movies"][@aria-current="page"]')->length);
        $this->assertSame(1, $page->query('//script[@src="/assets/js/admin-tmdb-import.js"]')->length);
        $this->assertSame(0, $this->tmdb->requests);

        $list = $this->read('/admin/movies', [], $admin);
        $this->assertStringContainsString('href="/admin/movies/import"', $list->getBody());
    }

    /** @return array<string,string> */
    private function form(): array
    {
        return [
            'tmdb_id' => (string) $this->tmdbId, 'fingerprint' => str_repeat('a', 64), 'movie_id' => '',
            'expected_updated_at' => '', 'duration_minutes' => '',
        ];
    }

    /** @param array{secret:string,token:string} $auth */
    private function confirm(array $preview, array $auth, string $duration = '', string $token = self::TOKEN): Response
    {
        return $this->send($this->post(self::IMPORT, [
            'tmdb_id' => (string) $preview['tmdb']['tmdb_id'],
            'fingerprint' => $preview['tmdb']['fingerprint'],
            'movie_id' => (string) ($preview['existing']['movie_id'] ?? ''),
            'expected_updated_at' => (string) ($preview['existing']['updated_at'] ?? ''),
            'duration_minutes' => $duration,
        ], $auth), $token);
    }

    /**
     * @param array<string,mixed> $query
     * @param array{secret:string,token:string} $auth
     */
    private function read(string $path, array $query, array $auth, string $token = self::TOKEN): Response
    {
        return $this->send($this->get($path, $query, $auth), $token);
    }

    private function send(\App\Tests\Support\TestRequest $request, string $token = self::TOKEN): Response
    {
        return $this->withLegacyEnv(['CINEMA_TMDB_READ_TOKEN' => $token], fn (): Response => $this->dispatchLegacy(
            $request,
            $this->authPdo(),
            fn (Application $app) => $app->instance(Factory::class, $this->http)
        ));
    }

    /** @return array<string,mixed> */
    private function ok(Response $response, int $status = 200): array
    {
        $this->assertSame($status, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $this->cacheControl($response));
        $this->assertStringNotContainsString(self::TOKEN, $response->getBody());

        return $this->jsonBody($response);
    }

    private function cacheControl(Response $response): string
    {
        $value = (string) ($response->getHeaders()['Cache-Control'] ?? '');

        return str_contains($value, 'no-store') ? 'no-store' : $value;
    }

    /**
     * @param array<string,mixed> $page
     * @return array<string,mixed>
     */
    private function itemFor(array $page, int $movieId): array
    {
        foreach ($page['items'] as $item) {
            if ($item['movie_id'] === $movieId) {
                return $item;
            }
        }
        $this->fail("Không thấy phim {$movieId} trong danh sách đã nhập.");
    }
}
