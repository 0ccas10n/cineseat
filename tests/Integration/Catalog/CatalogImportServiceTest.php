<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

use App\Services\Admin\AdminWriteException;
use App\Services\Catalog\CatalogImportService;
use App\Services\Tmdb\TmdbClient;
use App\Services\Tmdb\TmdbImageConfig;
use App\Services\Tmdb\TmdbMovieReader;
use App\Tests\Integration\Admin\AdminMovieFixtureTrait;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\TmdbFake;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Factory;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Nhập phim TMDB sau khi xem trước (M6 D3–D6; D04, T02). MySQL thật của stack verify, TMDB giả.
 *
 * @group integration
 */
final class CatalogImportServiceTest extends TestCase
{
    use AdminMovieFixtureTrait;

    private TmdbFake $tmdb;
    private Repository $cache;
    private CatalogImportService $service;
    private int $tmdbId;
    private int $genre;
    private string $title;
    /** @var list<int> thể loại tạo tay trong ca */
    private array $manualGenres = [];
    /** @var list<int> đơn tạo trong ca */
    private array $bookings = [];
    /** @var array<string,list<array<string,mixed>>> */
    private array $genreBaseline = [];
    /** Chỉ dọn theo `tmdb_id` sau khi đã thấy khóa đó trống dưới lock fixture. */
    private bool $ownsTmdbKeys = false;

    protected function setUp(): void
    {
        $this->movieFixtureSetUp();
        $http = new Factory();
        $this->tmdb = TmdbFake::attach($http);
        $this->cache = new Repository(new ArrayStore());
        $client = new TmdbClient('fixture-token', $http);
        $this->service = new CatalogImportService(
            LaravelConnection::on($this->authPdo()),
            new TmdbMovieReader($client, new TmdbImageConfig($client, $this->cache, 500, 1280), $this->cache,
                'vi-VN', 'en-US')
        );
        $this->tmdbId = random_int(1_000_000_000, 1_400_000_000);
        $this->genre = random_int(1_500_000_000, 1_600_000_000);
        $this->title = 'Phim TMDB ' . bin2hex(random_bytes(6));
        $this->genreBaseline = $this->rowsOf(['genres' => 'id', 'movie_genres' => 'movie_id, genre_id']);
        $taken = $this->authPdo()->prepare(
            'SELECT (SELECT COUNT(*) FROM movies WHERE tmdb_id = ?)
                  + (SELECT COUNT(*) FROM genres WHERE tmdb_id BETWEEN ? AND ?)'
        );
        $taken->execute([$this->tmdbId, $this->genre, $this->genre + 2]);
        $this->assertSame(0, (int) $taken->fetchColumn(), 'Khóa TMDB của ca phải trống.');
        $this->ownsTmdbKeys = true;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->lockHeld && $this->ownsTmdbKeys) {
                $this->cleanupImported();
                $this->assertSame($this->genreBaseline,
                    $this->rowsOf(['genres' => 'id', 'movie_genres' => 'movie_id, genre_id']),
                    'Cleanup phải giữ nguyên thể loại có sẵn.');
            }
        } finally {
            $this->movieFixtureTearDown('CatalogImportServiceTest');
        }
    }

    private function cleanupImported(): void
    {
        $pdo = $this->authPdo();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($this->bookings as $id) {
            $pdo->prepare('DELETE FROM booking_items WHERE booking_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM bookings WHERE id = ?')->execute([$id]);
        }
        // Phim do service tạo: tìm theo tmdb_id của ca.
        $created = $pdo->prepare('SELECT id FROM movies WHERE tmdb_id = ?');
        $created->execute([$this->tmdbId]);
        foreach ($created->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (!in_array((int) $id, $this->ids['movies'] ?? [], true)) {
                $this->ids['movies'][] = (int) $id;
            }
        }
        $genres = [$this->genre, $this->genre + 1, $this->genre + 2];
        $marks = '?,?,?';
        $pdo->prepare("DELETE mg FROM movie_genres mg JOIN genres g ON g.id = mg.genre_id WHERE g.tmdb_id IN ($marks)")
            ->execute($genres);
        $pdo->prepare("DELETE FROM genres WHERE tmdb_id IN ($marks)")->execute($genres);
        foreach ($this->manualGenres as $id) {
            $pdo->prepare('DELETE FROM movie_genres WHERE genre_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM genres WHERE id = ?')->execute([$id]);
        }
    }

    public function testCreatesDraftWithGenres(): void
    {
        $this->publish();

        $result = $this->import();

        $this->assertSame('created', $result['outcome']);
        $row = $this->movieRow($result['movie_id']);
        $this->assertSame([
            $this->tmdbId, 'draft', $this->title, 'The Matrix', "Dòng một.\nDòng hai.", 136, '1999-03-31', 'T16',
            TmdbFake::IMAGE_BASE . 'w500/poster' . $this->tmdbId . '.jpg',
            TmdbFake::IMAGE_BASE . 'w1280/backdrop' . $this->tmdbId . '.jpg', 'official_key-1', 'vi-VN',
        ], [
            (int) $row['tmdb_id'], $row['status'], $row['title'], $row['original_title'], $row['overview'],
            (int) $row['duration_minutes'], $row['release_date'], $row['age_rating'], $row['poster_path'],
            $row['backdrop_path'], $row['trailer_key'], $row['metadata_locale'],
        ]);
        $this->assertMatchesRegularExpression('/\Aphim-tmdb-[0-9a-f]{12}\z/D', $row['slug']);
        foreach (['metadata_synced_at', 'created_at', 'updated_at'] as $column) {
            $this->assertNotNull($row[$column], $column);
        }
        $this->assertSame([[$this->genre, 'Hành động'], [$this->genre + 1, 'Kịch']],
            $this->tmdbGenres($result['movie_id']));
    }

    public function testSlugCollisionGetsSuffix(): void
    {
        $slug = str_replace(' ', '-', strtolower($this->title));
        $this->insertMovie(['slug' => $slug, 'tmdb_id' => null]);
        $this->publish();

        $row = $this->movieRow($this->import()['movie_id']);

        $this->assertMatchesRegularExpression('/\A' . preg_quote($slug, '/') . '-[0-9a-f]{6}\z/D', $row['slug']);
    }

    public function testMissingRuntimeNeedsAdminDuration(): void
    {
        $this->publish(['runtime' => 0]);

        $this->assertSame('duration_required', $this->rejects(fn () => $this->import()));
        foreach ([0, 65536] as $bad) {
            $this->assertSame('invalid_duration', $this->rejects(fn () => $this->import($bad)));
        }
        $this->assertNull($this->service->preview($this->tmdbId)['existing']);

        $this->assertSame(95, (int) $this->movieRow($this->import(95)['movie_id'])['duration_minutes']);
        // Đồng bộ lại khi TMDB vẫn thiếu: giữ số đang có; admin nhập số mới thì ghi.
        $this->assertSame('unchanged', $this->import()['outcome']);
        $result = $this->import(101);
        $this->assertSame(['updated', 101],
            [$result['outcome'], (int) $this->movieRow($result['movie_id'])['duration_minutes']]);
    }

    public function testRuntimeFromTmdbWinsOverAdminInput(): void
    {
        $this->publish();

        $this->assertSame(136, (int) $this->movieRow($this->import(95)['movie_id'])['duration_minutes']);
    }

    public function testReimportKeepsStatusSlugAndShowtimeSnapshots(): void
    {
        $movieId = $this->insertMovie(['tmdb_id' => $this->tmdbId, 'status' => 'published']);
        $room = $this->insertCinemaRoom();
        $showtimeId = $this->insertShowtime($room['roomId'], $movieId, 'open');
        $this->insertInventory($showtimeId, $room['roomId']);
        $this->insertBooking($showtimeId);
        $before = $this->movieRow($movieId);
        $others = array_diff_key($this->businessRows(), ['movies' => true]);
        $this->publish();

        $result = $this->import();

        $this->assertSame(['updated', $movieId], [$result['outcome'], $result['movie_id']]);
        $row = $this->movieRow($movieId);
        $this->assertSame([$before['slug'], 'published', $before['created_at']],
            [$row['slug'], $row['status'], $row['created_at']]);
        $this->assertSame([$this->title, 136], [$row['title'], (int) $row['duration_minutes']]);
        $this->assertGreaterThan($before['updated_at'], $row['updated_at']);
        $this->assertSame($others, array_diff_key($this->businessRows(), ['movies' => true]));
    }

    public function testReimportDoesNotBlankExistingValues(): void
    {
        $movieId = $this->insertMovie(['tmdb_id' => $this->tmdbId]);
        $before = $this->movieRow($movieId);
        $this->publish(['overview' => '', 'original_title' => '', 'poster_path' => null, 'backdrop_path' => null,
            'runtime' => 0, 'release_date' => '', 'videos' => ['results' => []],
            'release_dates' => ['results' => []], 'genres' => []]);

        $this->assertSame('updated', $this->import()['outcome']);

        $row = $this->movieRow($movieId);
        foreach (['overview', 'original_title', 'poster_path', 'backdrop_path', 'duration_minutes', 'release_date',
            'age_rating', 'trailer_key'] as $column) {
            $this->assertSame($before[$column], $row[$column], $column);
        }
        $this->assertSame($this->title, $row['title']);
    }

    public function testImportStoresEnglishColumns(): void
    {
        $this->publish([], ['title' => 'English ' . $this->title, 'overview' => 'English overview',
            'poster_path' => '/poster-en.jpg',
            'genres' => [['id' => $this->genre, 'name' => 'Action'], ['id' => $this->genre + 1, 'name' => 'Drama']]]);

        $movieId = $this->import()['movie_id'];

        $row = $this->movieRow($movieId);
        $this->assertSame([$this->title, 'English ' . $this->title, 'English overview'],
            [$row['title'], $row['title_en'], $row['overview_en']]);
        $this->assertSame(
            [TmdbFake::IMAGE_BASE . 'w500/poster' . $this->tmdbId . '.jpg', TmdbFake::IMAGE_BASE . 'w500/poster-en.jpg'],
            [$row['poster_path'], $row['poster_path_en']]
        );
        $this->assertSame(['Action', 'Drama'], $this->tmdbGenreEnglishNames($movieId));
    }

    /** Phim nhập lúc cấu hình còn lấy tiếng Anh làm bản chính: đồng bộ lại đưa bản tiếng Anh sang cột `_en`. */
    public function testRefreshMovesEnglishMetadataIntoEnColumns(): void
    {
        $this->publish(['title' => 'English ' . $this->title, 'overview' => 'English overview']);
        $movieId = $this->import()['movie_id'];
        $this->authPdo()->prepare('UPDATE movies SET title_en = NULL, overview_en = NULL WHERE id = ?')
            ->execute([$movieId]);
        $this->publish([], ['title' => 'English ' . $this->title, 'overview' => 'English overview']);

        $this->assertSame('updated', $this->import()['outcome']);

        $row = $this->movieRow($movieId);
        $this->assertSame([$this->title, "Dòng một.\nDòng hai.", 'English ' . $this->title, 'English overview'],
            [$row['title'], $row['overview'], $row['title_en'], $row['overview_en']]);
    }

    public function testRefreshKeepsEnglishColumnsWhenTmdbEnglishBlank(): void
    {
        $this->publish([], ['title' => 'English ' . $this->title, 'overview' => 'English overview',
            'poster_path' => '/poster-en.jpg',
            'genres' => [['id' => $this->genre, 'name' => 'Action'], ['id' => $this->genre + 1, 'name' => 'Drama']]]);
        $movieId = $this->import()['movie_id'];
        $this->publish([], ['title' => ' ', 'overview' => '', 'poster_path' => null, 'genres' => []]);

        $this->assertSame('unchanged', $this->import()['outcome']);

        $row = $this->movieRow($movieId);
        $this->assertSame(['English ' . $this->title, 'English overview', TmdbFake::IMAGE_BASE . 'w500/poster-en.jpg'],
            [$row['title_en'], $row['overview_en'], $row['poster_path_en']]);
        $this->assertSame(TmdbFake::IMAGE_BASE . 'w500/poster' . $this->tmdbId . '.jpg', $row['poster_path']);
        $this->assertSame(['Action', 'Drama'], $this->tmdbGenreEnglishNames($movieId));
    }

    /** TMDB vi-VN mất bản dịch: đồng bộ lại giữ bản Việt đang có, không lấy bản Anh đè lên (Codex #2). */
    public function testRefreshKeepsVietnameseWhenOnlyEnglishHasValue(): void
    {
        $this->publish([], ['title' => 'English ' . $this->title, 'poster_path' => '/poster-en.jpg']);
        $movieId = $this->import()['movie_id'];
        $before = $this->movieRow($movieId);
        $this->publish(['title' => ' ', 'overview' => '', 'poster_path' => null],
            ['title' => 'English new ' . $this->title, 'overview' => 'English overview', 'poster_path' => '/poster-en.jpg']);

        $this->assertSame('updated', $this->import()['outcome']);

        $row = $this->movieRow($movieId);
        foreach (['title', 'overview', 'poster_path', 'metadata_locale'] as $column) {
            $this->assertSame($before[$column], $row[$column], $column);
        }
        $this->assertSame(['English new ' . $this->title, 'English overview'], [$row['title_en'], $row['overview_en']]);
    }

    /** Cột bản Việt đang trống (hoặc chỉ có khoảng trắng) thì vẫn được bù bằng bản Anh khi đồng bộ lại. */
    public function testRefreshFillsBlankVietnameseColumnsFromEnglish(): void
    {
        $this->publish();
        $movieId = $this->import()['movie_id'];
        $this->authPdo()->prepare('UPDATE movies SET overview = ?, poster_path = NULL WHERE id = ?')
            ->execute(['   ', $movieId]);
        $this->publish(['overview' => '', 'poster_path' => null],
            ['overview' => 'English overview', 'poster_path' => '/poster-en.jpg']);

        $this->assertSame('updated', $this->import()['outcome']);

        $row = $this->movieRow($movieId);
        $this->assertSame(['English overview', TmdbFake::IMAGE_BASE . 'w500/poster-en.jpg', 'en-US'],
            [$row['overview'], $row['poster_path'], $row['metadata_locale']]);
    }

    /** Phim mới chưa có bản Việt thì vẫn bù bằng bản Anh như trước. */
    public function testCreateStillFillsBlankVietnameseFromEnglish(): void
    {
        $this->publish(['title' => ' ', 'overview' => '', 'poster_path' => null],
            ['title' => 'English ' . $this->title, 'overview' => 'English overview', 'poster_path' => '/poster-en.jpg']);

        $row = $this->movieRow($this->import()['movie_id']);

        $this->assertSame(
            ['English ' . $this->title, 'English overview', TmdbFake::IMAGE_BASE . 'w500/poster-en.jpg', 'en-US'],
            [$row['title'], $row['overview'], $row['poster_path'], $row['metadata_locale']]
        );
    }

    public function testEnglishGenreNameAloneCountsAsChange(): void
    {
        $this->publish([], ['genres' => [['id' => $this->genre, 'name' => 'Action'],
            ['id' => $this->genre + 1, 'name' => 'Drama']]]);
        $movieId = $this->import()['movie_id'];
        $before = $this->service->preview($this->tmdbId)['tmdb']['fingerprint'];

        $this->publish([], ['genres' => [['id' => $this->genre, 'name' => 'Action & Adventure'],
            ['id' => $this->genre + 1, 'name' => 'Drama']]]);

        $this->assertNotSame($before, $this->service->preview($this->tmdbId)['tmdb']['fingerprint']);
        $this->assertSame('updated', $this->import()['outcome']);
        $this->assertSame(['Action & Adventure', 'Drama'], $this->tmdbGenreEnglishNames($movieId));
        $this->assertSame([[$this->genre, 'Hành động'], [$this->genre + 1, 'Kịch']], $this->tmdbGenres($movieId));
        $this->assertSame('unchanged', $this->import()['outcome']);
    }

    public function testReimportKeepsManualGenreAndReplacesTmdbGenres(): void
    {
        $this->publish();
        $movieId = $this->import()['movie_id'];
        $pdo = $this->authPdo();
        $pdo->prepare('INSERT INTO genres (tmdb_id, name) VALUES (NULL, ?)')->execute(['Tạo tay']);
        $manual = $this->manualGenres[] = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO movie_genres (movie_id, genre_id) VALUES (?, ?)')->execute([$movieId, $manual]);

        // Thể loại không đổi ⇒ unchanged; đổi danh sách ⇒ updated.
        $this->assertSame('unchanged', $this->import()['outcome']);
        $this->publish(['genres' => [['id' => $this->genre + 2, 'name' => 'Mới'],
            ['id' => $this->genre + 1, 'name' => 'Kịch tính']]]);
        $this->assertSame('updated', $this->import()['outcome']);

        $this->assertSame([[$this->genre + 1, 'Kịch tính'], [$this->genre + 2, 'Mới']], $this->tmdbGenres($movieId));
        $links = $pdo->prepare('SELECT COUNT(*) FROM movie_genres WHERE movie_id = ? AND genre_id = ?');
        $links->execute([$movieId, $manual]);
        $this->assertSame(1, (int) $links->fetchColumn());
    }

    public function testRenamedGenreAloneCountsAsChange(): void
    {
        $this->publish();
        $movieId = $this->import()['movie_id'];
        $this->publish(['genres' => [['id' => $this->genre, 'name' => 'Hành Động'],
            ['id' => $this->genre + 1, 'name' => 'Kịch']]]);

        $this->assertSame('updated', $this->import()['outcome']);
        $this->assertSame([[$this->genre, 'Hành Động'], [$this->genre + 1, 'Kịch']], $this->tmdbGenres($movieId));
        $this->assertSame('unchanged', $this->import()['outcome']);
    }

    public function testUnchangedReimportStillRefreshesSyncTime(): void
    {
        $this->publish();
        $movieId = $this->import()['movie_id'];
        $this->authPdo()->prepare("UPDATE movies SET metadata_synced_at = '2026-01-01 00:00:00' WHERE id = ?")
            ->execute([$movieId]);
        $before = $this->movieRow($movieId);

        $this->assertSame('unchanged', $this->import()['outcome']);

        $row = $this->movieRow($movieId);
        $this->assertGreaterThan('2026-11-01', $row['metadata_synced_at']);
        $this->assertGreaterThan($before['updated_at'], $row['updated_at']);
        unset($row['metadata_synced_at'], $row['updated_at'], $before['metadata_synced_at'], $before['updated_at']);
        $this->assertSame($before, $row);
    }

    public function testStaleTokenWritesNothing(): void
    {
        $this->publish();
        $movieId = $this->import()['movie_id'];
        $this->publish(['overview' => 'Mô tả mới']);
        $preview = $this->service->preview($this->tmdbId);
        $this->authPdo()->prepare("UPDATE movies SET title = 'Admin sửa', updated_at = updated_at + INTERVAL 1 SECOND
            WHERE id = ?")->execute([$movieId]);
        $before = $this->movieRow($movieId);
        $fingerprint = $preview['tmdb']['fingerprint'];

        $this->assertSame('stale', $this->rejects(fn () => $this->service->import(
            $this->tmdbId, $fingerprint, $movieId, $preview['existing']['updated_at'], null
        )));
        $this->assertSame('stale', $this->rejects(fn () => $this->service->import(
            $this->tmdbId, $fingerprint, $movieId + 1, $before['updated_at'], null
        )));
        $this->assertSame($before, $this->movieRow($movieId));
    }

    public function testChangedPreviewIsRejected(): void
    {
        $this->publish();
        $fingerprint = $this->service->preview($this->tmdbId)['tmdb']['fingerprint'];
        $this->publish(['overview' => 'Đổi sau khi xem']);

        $this->assertSame('preview_changed', $this->rejects(
            fn () => $this->service->import($this->tmdbId, $fingerprint, null, null, null)
        ));
        $this->assertNull($this->service->preview($this->tmdbId)['existing']);
    }

    /** @return array<string,array{0:array<string,mixed>,1:string,2:string}> */
    public static function refused(): array
    {
        return [
            'phim lưu trữ' => [[], 'archived', 'movie_archived'],
            'phim người lớn' => [['adult' => true], 'published', 'adult_movie'],
        ];
    }

    /** @param array<string,mixed> $document */
    #[DataProvider('refused')]
    public function testArchivedAndAdultAreRejected(array $document, string $status, string $reason): void
    {
        $movieId = $this->insertMovie(['tmdb_id' => $this->tmdbId, 'status' => $status]);
        $before = $this->movieRow($movieId);
        $this->publish($document);

        $this->assertSame($reason, $this->rejects(fn () => $this->service->import(
            $this->tmdbId, $this->fingerprintOrBlank(), $movieId, $before['updated_at'], null
        )));
        $this->assertSame($before, $this->movieRow($movieId));
    }

    public function testPreviewShowsCurrentValuesAndSameTitleWarning(): void
    {
        $manual = $this->insertMovie(['tmdb_id' => null, 'title' => $this->title]);
        $this->publish();

        $preview = $this->service->preview($this->tmdbId);
        $this->assertSame([null, $manual], [$preview['existing'], $preview['same_title_movie_id']]);

        $movieId = $this->import()['movie_id'];
        $preview = $this->service->preview($this->tmdbId);
        $row = $this->movieRow($movieId);
        $this->assertNull($preview['same_title_movie_id']);
        $this->assertSame(
            [$movieId, 'draft', $row['updated_at'], $row['metadata_synced_at'], $this->title, 136,
                [['tmdb_id' => $this->genre, 'name' => 'Hành động', 'name_en' => 'Hành động'],
                    ['tmdb_id' => $this->genre + 1, 'name' => 'Kịch', 'name_en' => 'Kịch']]],
            array_map(static fn (string $key): mixed => $preview['existing'][$key], [
                'movie_id', 'status', 'updated_at', 'metadata_synced_at', 'title', 'duration_minutes', 'genres',
            ])
        );
    }

    public function testNewImportOfExistingTmdbIdIsRejected(): void
    {
        $movieId = $this->insertMovie(['tmdb_id' => $this->tmdbId]);
        $before = $this->movieRow($movieId);
        $this->publish();

        $this->assertSame('already_imported', $this->rejects(fn () => $this->service->import(
            $this->tmdbId, $this->fingerprintOrBlank(), null, null, null
        )));
        $this->assertSame($before, $this->movieRow($movieId));
    }

    public function testImportedListsOldestSyncFirst(): void
    {
        $never = $this->insertMovie(['metadata_synced_at' => null]);
        $old = $this->insertMovie(['tmdb_id' => $this->tmdbId, 'metadata_synced_at' => '2000-01-01 00:00:00']);
        $manual = $this->insertMovie(['tmdb_id' => null]);

        $page = $this->service->imported(1, 100);

        $ids = array_column($page['items'], 'movie_id');
        $this->assertNotContains($manual, $ids);
        $this->assertLessThan(array_search($old, $ids, true), array_search($never, $ids, true));
        $this->assertSame(['movie_id', 'tmdb_id', 'title', 'status', 'metadata_synced_at'],
            array_keys($page['items'][0]));
        $one = $this->service->imported(1, 1);
        $this->assertSame([1, true], [count($one['items']), $one['has_more']]);
        $this->assertSame([$this->tmdbId => $old], $this->service->importedIds([$this->tmdbId, 1]));
        $this->assertSame([], $this->service->importedIds([]));
    }

    /** T02: một process đang chèn cùng `tmdb_id` ⇒ process kia chờ khóa rồi nhận `already_imported`. */
    public function testConcurrentImportCreatesOneMovie(): void
    {
        $dir = sys_get_temp_dir() . '/tmdbrace-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $barrier = $dir . '/barrier';
        $ready = $dir . '/ready';
        $result = $dir . '/result';
        $pdo = $this->authPdo();
        $proc = null;
        $pipes = [];
        try {
            $proc = proc_open(
                [PHP_BINARY, dirname(__DIR__, 2) . '/Support/tmdb_import_worker.php', $this->databaseDsn(),
                    (string) getenv('CINEMA_DB_USER'), (string) $this->tmdbId, $barrier, $ready, $result],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes,
                null,
                [
                    'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                    'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
                ]
            );
            $this->assertIsResource($proc);
            $workerId = 0;
            $this->waitUntil(function () use ($ready, &$workerId): bool {
                $state = is_file($ready) ? json_decode((string) file_get_contents($ready), true) : null;
                $workerId = (int) ($state['connection_id'] ?? 0);

                return $workerId > 0;
            }, 'Worker không báo sẵn sàng.');
            $pdo->beginTransaction();
            $winner = $this->insertMovie(['tmdb_id' => $this->tmdbId]);
            file_put_contents($barrier, 'go');
            $waiting = $pdo->prepare(
                'SELECT COUNT(*) FROM performance_schema.data_lock_waits w
                 JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                 JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID
                 WHERE l.OBJECT_SCHEMA = DATABASE() AND l.OBJECT_NAME = \'movies\' AND t.PROCESSLIST_ID = ?'
            );
            $this->waitUntil(function () use ($waiting, $workerId): bool {
                $waiting->execute([$workerId]);

                return (int) $waiting->fetchColumn() > 0;
            }, 'Chưa thấy worker chờ khóa phim.');
            $pdo->commit();
            $this->waitUntil(static fn (): bool => !proc_get_status($proc)['running'], 'Worker timeout.');

            $this->assertSame(['outcome' => 'already_imported'],
                json_decode((string) file_get_contents($result), true));
            $this->assertSame([$this->tmdbId => $winner], $this->service->importedIds([$this->tmdbId]));
            $count = $pdo->prepare('SELECT COUNT(*) FROM movies WHERE tmdb_id = ?');
            $count->execute([$this->tmdbId]);
            $this->assertSame(1, (int) $count->fetchColumn());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (is_resource($proc)) {
                if (proc_get_status($proc)['running']) {
                    proc_terminate($proc, 9);
                }
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($proc);
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    /** Đơn chờ trả một ghế của suất, giữ giá lúc đặt. */
    private function insertBooking(int $showtimeId): void
    {
        $pdo = $this->authPdo();
        $pdo->prepare(
            "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email, subtotal_vnd, total_vnd,
                    status, expires_at, created_at, updated_at)
             VALUES (?, ?, 'Khách thử', 'tmdb-fixture@example.com', 75000, 75000, 'pending_payment',
                    UTC_TIMESTAMP(6) + INTERVAL 1 HOUR, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute(['TMDB-' . bin2hex(random_bytes(8)), $showtimeId]);
        $bookingId = $this->bookings[] = (int) $pdo->lastInsertId();
        $items = $pdo->prepare(
            "INSERT INTO booking_items (booking_id, showtime_id, seat_id, seat_code_snapshot, seat_type_snapshot,
                    unit_price_vnd, final_price_vnd, created_at, updated_at)
             SELECT ?, showtime_id, seat_id, seat_code_snapshot, seat_type_snapshot, price_vnd, price_vnd,
                    UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
             FROM showtime_seats WHERE showtime_id = ?"
        );
        $items->execute([$bookingId, $showtimeId]);
        $this->assertSame(1, $items->rowCount());
    }

    /**
     * @param array<string,mixed> $override phim TMDB hiện tại của ca, cả hai ngôn ngữ
     * @param array<string,mixed> $english đè thêm riêng bản en-US
     */
    private function publish(array $override = [], array $english = []): void
    {
        $document = $override + [
            'title' => $this->title,
            'genres' => [['id' => $this->genre, 'name' => 'Hành động'], ['id' => $this->genre + 1, 'name' => 'Kịch']],
        ] + TmdbFake::fullMovie($this->tmdbId);
        $this->tmdb->movie($this->tmdbId, $document, 'vi-VN');
        $this->tmdb->movie($this->tmdbId, $english + $document, 'en-US');
        $this->cache->clear();
    }

    /** Xem trước rồi xác nhận đúng như trang quản trị. @return array{outcome:string,movie_id:int} */
    private function import(?int $duration = null): array
    {
        $preview = $this->service->preview($this->tmdbId);

        return $this->service->import(
            $this->tmdbId,
            $preview['tmdb']['fingerprint'],
            $preview['existing']['movie_id'] ?? null,
            $preview['existing']['updated_at'] ?? null,
            $duration
        );
    }

    /** Preview từ chối phim người lớn: khi đó fingerprint không được dùng tới. */
    private function fingerprintOrBlank(): string
    {
        try {
            return $this->service->preview($this->tmdbId)['tmdb']['fingerprint'];
        } catch (AdminWriteException) {
            return str_repeat('0', 64);
        }
    }

    private function rejects(callable $action): string
    {
        try {
            $action();
        } catch (AdminWriteException $e) {
            return $e->reason();
        }
        $this->fail('Phải bị từ chối.');
    }

    /** @return list<array{0:int,1:string}> */
    private function tmdbGenres(int $movieId): array
    {
        $statement = $this->authPdo()->prepare(
            'SELECT g.tmdb_id, g.name FROM movie_genres mg JOIN genres g ON g.id = mg.genre_id
             WHERE mg.movie_id = ? AND g.tmdb_id IS NOT NULL ORDER BY g.tmdb_id'
        );
        $statement->execute([$movieId]);

        return array_map(static fn (array $row): array => [(int) $row['tmdb_id'], $row['name']],
            $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<?string> `genres.name_en` của thể loại TMDB gắn với phim, theo `tmdb_id` */
    private function tmdbGenreEnglishNames(int $movieId): array
    {
        $statement = $this->authPdo()->prepare(
            'SELECT g.name_en FROM movie_genres mg JOIN genres g ON g.id = mg.genre_id
             WHERE mg.movie_id = ? AND g.tmdb_id IS NOT NULL ORDER BY g.tmdb_id'
        );
        $statement->execute([$movieId]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    private function waitUntil(callable $done, string $message): void
    {
        $deadline = microtime(true) + 30.0;
        while (!$done()) {
            if (microtime(true) > $deadline) {
                $this->fail($message);
            }
            usleep(5000);
        }
    }
}
