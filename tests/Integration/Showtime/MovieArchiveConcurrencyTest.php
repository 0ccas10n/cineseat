<?php

declare(strict_types=1);

namespace App\Tests\Integration\Showtime;

use App\Services\AdminMovieService;
use App\Services\CreateShowtimeException;
use App\Services\MovieException;
use App\Services\ShowtimePublisher;
use App\Tests\Integration\Admin\AdminMovieFixtureTrait;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Race có kiểm soát giữa lưu trữ phim và các writer của suất chiếu (protocol khóa thật).
 *
 * Coordinator (connection fixture, giữ advisory lock) khóa một record; từng worker CLI được mở
 * barrier lần lượt và chỉ đi tiếp khi `performance_schema.data_lock_waits` cho thấy worker đó
 * đang chờ đúng record coordinator giữ. Nhờ vậy thứ tự xếp hàng (archive trước/sau) được dựng
 * chủ đích thay vì phó mặc lịch hệ điều hành. Sau khi coordinator commit, kiểm kết quả từng
 * worker và bất biến trên DB: phim `archived` không bao giờ còn suất `draft`/`open`.
 *
 * Bảo đảm chỉ áp dụng cho writer đi qua service (AdminMovieService, ShowtimeCreator,
 * ShowtimePublisher); test không tuyên bố chặn SQL ghi thẳng.
 *
 * Ownership cleanup: chỉ track đúng id mà worker báo đã tạo (sau khi worker đã thoát) hoặc
 * coordinator đã commit. Không suy ownership từ slug/title/prefix/FK hay id mới hơn baseline;
 * outcome không rõ ⇒ ghi vào `$unresolved` và test fail báo tài nguyên có thể chưa dọn.
 */
final class MovieArchiveConcurrencyTest extends TestCase
{
    use AdminMovieFixtureTrait;

    private const TOKEN = '2030-01-02 03:04:05.654321';

    /** Role worker có thể tạo row ⇒ loại row và key id trong kết quả worker. */
    private const CREATING_ROLES = [
        'create_showtime' => ['showtimes', 'showtimeId'],
        'create_movie' => ['movies', 'movieId'],
    ];

    /** @var list<string> Tài nguyên có thể đã được tạo nhưng không chứng minh được ownership. */
    private array $unresolved = [];

    protected function setUp(): void
    {
        $this->movieFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->movieFixtureTearDown('MovieArchiveConcurrencyTest');
    }

    public function testArchiveQueuedBeforeCreateShowtimeWinsAndCreatorSeesArchived(): void
    {
        $fixture = $this->createRaceFixture();

        $outcomes = $this->runRace(
            fn () => $this->lockMovieRow($fixture['movieId']),
            [
                ['archive', ['movie_id' => $fixture['movieId'], 'expected_updated_at' => self::TOKEN]],
                ['create_showtime', $this->showtimeParams($fixture)],
            ],
            'movies',
            'PRIMARY',
            (string) $fixture['movieId']
        );

        $this->assertSame(AdminMovieService::ARCHIVED, $outcomes['archive']['outcome'] ?? null, json_encode($outcomes));
        $this->assertSame('exception', $outcomes['create_showtime']['outcome'] ?? null, json_encode($outcomes));
        $this->assertSame(CreateShowtimeException::MOVIE_NOT_PUBLISHED, $outcomes['create_showtime']['reason'] ?? null);
        $this->assertArchiveInvariant($fixture['movieId']);
        $this->assertSame(0, $this->showtimeCount($fixture['movieId']));
    }

    public function testCreateShowtimeQueuedBeforeArchiveWinsAndArchiveIsBlocked(): void
    {
        $fixture = $this->createRaceFixture();

        $outcomes = $this->runRace(
            fn () => $this->lockMovieRow($fixture['movieId']),
            [
                ['create_showtime', $this->showtimeParams($fixture)],
                ['archive', ['movie_id' => $fixture['movieId'], 'expected_updated_at' => self::TOKEN]],
            ],
            'movies',
            'PRIMARY',
            (string) $fixture['movieId']
        );

        $this->assertSame('created', $outcomes['create_showtime']['outcome'] ?? null, json_encode($outcomes));
        $this->assertSame([$outcomes['create_showtime']['showtimeId']], $this->ids['showtimes'] ?? [], 'Chỉ track đúng id worker báo.');
        $this->assertSame('exception', $outcomes['archive']['outcome'] ?? null, json_encode($outcomes));
        $this->assertSame(MovieException::HAS_ACTIVE_SHOWTIMES, $outcomes['archive']['reason'] ?? null);
        $this->assertArchiveInvariant($fixture['movieId']);
        $this->assertSame('published', $this->movieRow($fixture['movieId'])['status']);
        $this->assertSame(1, $this->showtimeCount($fixture['movieId']));
    }

    public function testArchiveRacingPublishNeverArchivesMovieWithShowtime(): void
    {
        foreach (['publish first' => ['publish', 'archive'], 'archive first' => ['archive', 'publish']] as $name => $order) {
            // Fixture riêng cho mỗi thứ tự: replay publish `already_open` không còn khóa phim.
            $fixture = $this->createRaceFixture();
            $showtimeId = $this->insertShowtime($fixture['roomId'], $fixture['movieId'], 'draft', 4);
            $this->ids['showtime_seats'][] = $showtimeId;
            $this->insertSeatWithPrice($fixture['cinemaId'], $fixture['roomId']);

            $workers = [];
            foreach ($order as $role) {
                $workers[] = $role === 'publish'
                    ? ['publish', ['showtime_id' => $showtimeId]]
                    : ['archive', ['movie_id' => $fixture['movieId'], 'expected_updated_at' => self::TOKEN]];
            }

            $outcomes = $this->runRace(
                fn () => $this->lockMovieRow($fixture['movieId']),
                $workers,
                'movies',
                'PRIMARY',
                (string) $fixture['movieId']
            );

            $this->assertSame('exception', $outcomes['archive']['outcome'] ?? null, $name . ': ' . json_encode($outcomes));
            $this->assertSame(MovieException::HAS_ACTIVE_SHOWTIMES, $outcomes['archive']['reason'] ?? null, $name);
            $this->assertSame(ShowtimePublisher::CREATED, $outcomes['publish']['outcome'] ?? null, $name . ': ' . json_encode($outcomes));
            $this->assertArchiveInvariant($fixture['movieId']);
            $this->assertSame('open', $this->showtimeStatus($showtimeId), $name);
            $this->assertSame('published', $this->movieRow($fixture['movieId'])['status'], $name);
        }
    }

    public function testConcurrentCreatesWithSameTitleGetDistinctSlugsFromUniqueKey(): void
    {
        $tag = bin2hex(random_bytes(4));
        $title = "Phim tranh slug {$tag}";
        $slug = "phim-tranh-slug-{$tag}";
        $fields = [
            'title' => $title, 'title_en' => '', 'original_title' => '', 'overview' => '', 'overview_en' => '',
            'duration_minutes' => '100', 'release_date' => '', 'age_rating' => '', 'poster_path' => '',
            'poster_path_en' => '', 'status' => 'draft',
        ];

        // Sentinel cùng prefix slug, KHÔNG thuộc tập cleanup chung: chứng minh cleanup không quét theo prefix.
        // Test sở hữu sentinel và tự xoá nó theo đúng id ở finally bên dưới.
        $this->authPdo()->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 90, "draft")'
        )->execute([$slug . '-sentinel', $title . ' (sentinel)']);
        $sentinelId = (int) $this->authPdo()->lastInsertId();
        $sentinelBefore = $this->movieRow($sentinelId);
        $coordinatorMovieId = null;

        try {
            $outcomes = $this->runRace(
                // Coordinator giữ một INSERT chưa commit với đúng slug ⇒ cả hai worker chờ trên UQ slug.
                function () use ($slug, $title, &$coordinatorMovieId): void {
                    $this->authPdo()->prepare(
                        'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 90, "draft")'
                    )->execute([$slug, $title . ' (coordinator)']);
                    $coordinatorMovieId = (int) $this->authPdo()->lastInsertId();
                },
                [['create_movie', ['fields' => $fields]], ['create_movie_2', ['fields' => $fields]]],
                'movies',
                'uq_movies_slug',
                null,
                // Row coordinator chỉ thuộc test khi commit đã xác nhận.
                function () use (&$coordinatorMovieId): void {
                    $this->trackId('movies', $coordinatorMovieId);
                }
            );

            $slugs = [];
            $workerIds = [];
            foreach (['create_movie', 'create_movie_2'] as $role) {
                $this->assertSame(AdminMovieService::CREATED, $outcomes[$role]['outcome'] ?? null, json_encode($outcomes));
                $this->assertMatchesRegularExpression("/\\A{$slug}-[0-9a-f]{6}\\z/", $outcomes[$role]['slug']);
                $slugs[] = $outcomes[$role]['slug'];
                $workerIds[] = $outcomes[$role]['movieId'];
            }
            $this->assertNotSame($slugs[0], $slugs[1]);
            $owned = $this->ids['movies'] ?? [];
            sort($owned);
            $expected = array_merge([$coordinatorMovieId], $workerIds);
            sort($expected);
            $this->assertSame($expected, $owned, 'Tập cleanup đúng bằng id coordinator + hai worker báo.');
            $this->assertNotContains($sentinelId, $owned, 'Sentinel cùng prefix không được vào tập cleanup.');

            // Chạy đúng primitive teardown dùng trên tập owned; owned mất, sentinel giữ nguyên toàn row.
            $this->deleteOwned('movies', $expected);
            $placeholders = implode(',', array_fill(0, count($expected), '?'));
            $remaining = $this->authPdo()->prepare("SELECT COUNT(*) FROM movies WHERE id IN ({$placeholders})");
            $remaining->execute($expected);
            $this->assertSame(0, (int) $remaining->fetchColumn(), 'Row owned phải đã bị xoá.');
            $this->assertSame([], $this->ids['movies'] ?? [], 'Id đã xoá được gỡ khỏi tracking.');
            $this->assertSame($sentinelBefore, $this->movieRow($sentinelId), 'Sentinel cùng prefix phải giữ nguyên sau cleanup.');
        } finally {
            if ($this->cleanupBlocked === null) {
                // Sentinel do chính test tạo: xoá theo đúng id qua cùng primitive.
                $this->trackId('movies', $sentinelId);
                $this->deleteOwned('movies', [$sentinelId]);
            } else {
                $this->unresolved[] = "sentinel movie {$sentinelId} chưa xoá vì cleanup bị chặn";
            }
        }
    }

    // ==============================================================
    // Fixture
    // ==============================================================

    /** @return array{cinemaId:int,roomId:int,movieId:int} */
    private function createRaceFixture(): array
    {
        $movieId = $this->insertMovie(['status' => 'published', 'updated_at' => self::TOKEN]);
        return $this->insertCinemaRoom() + ['movieId' => $movieId];
    }

    /** @param array{roomId:int,movieId:int} $fixture @return array<string,mixed> */
    private function showtimeParams(array $fixture): array
    {
        $startsAt = $this->dbNow()->modify('+6 days');
        return [
            'movie_id' => $fixture['movieId'],
            'room_id' => $fixture['roomId'],
            'starts_at' => $startsAt->format('Y-m-d\TH:i:s.uP'),
            'sales_open_at' => $startsAt->modify('-2 days')->format('Y-m-d\TH:i:s.uP'),
            'sales_close_at' => $startsAt->modify('-1 hour')->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    /** Ghế + loại ghế + giá để Publisher sinh được inventory. */
    private function insertSeatWithPrice(int $cinemaId, int $roomId): void
    {
        $tag = bin2hex(random_bytes(5));
        $this->authPdo()->prepare('INSERT INTO seat_types (code, name, is_active) VALUES (?, ?, 1)')
            ->execute(['mv-race-st-' . $tag, 'Ghế race']);
        $seatTypeId = $this->trackId('seat_types');
        $this->authPdo()->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active)
             VALUES (?, ?, ?, ?, 1, 1, 1)'
        )->execute([$roomId, $seatTypeId, 'A1', 'A']);
        $this->trackId('seats');
        $this->authPdo()->prepare(
            'INSERT INTO price_rules (cinema_id, seat_type_id, format, price_vnd, priority, is_active)
             VALUES (?, ?, ?, 80000, 0, 1)'
        )->execute([$cinemaId, $seatTypeId, '2D']);
        $this->trackId('price_rules');
    }

    /**
     * Ghi ownership từ kết quả worker ĐÃ THOÁT: chỉ id worker báo là đã tạo (commit thành công).
     * Từ chối nghiệp vụ trước commit ⇒ không có row. Commit không xác nhận, worker lỗi hoặc thiếu
     * kết quả ⇒ không biết ⇒ `$unresolved`, không đoán và không quét để xoá.
     *
     * @param array<string,mixed>|null $result
     */
    private function registerOwnership(string $role, ?array $result): void
    {
        $workerRole = $role === 'create_movie_2' ? 'create_movie' : $role;
        if (!isset(self::CREATING_ROLES[$workerRole])) {
            return;
        }
        [$table, $key] = self::CREATING_ROLES[$workerRole];

        $outcome = $result['outcome'] ?? null;
        if ($outcome === 'created' && is_int($result[$key] ?? null)) {
            $this->trackId($table, $result[$key]);
            return;
        }
        if ($outcome === 'exception' && ($result['reason'] ?? '') !== 'COMMIT_OUTCOME_UNKNOWN') {
            return;
        }
        $this->unresolved[] = "{$role}: outcome không xác định (" . json_encode($result) . ')';
    }

    private function lockMovieRow(int $movieId): void
    {
        $statement = $this->authPdo()->prepare('SELECT id FROM movies WHERE id = ? FOR UPDATE');
        $statement->execute([$movieId]);
        $this->assertSame((string) $movieId, (string) $statement->fetchColumn());
    }

    private function assertArchiveInvariant(int $movieId): void
    {
        $statement = $this->authPdo()->prepare(
            "SELECT m.status, COUNT(s.id) AS active
             FROM movies m LEFT JOIN showtimes s ON s.movie_id = m.id AND s.status IN ('draft', 'open')
             WHERE m.id = ? GROUP BY m.status"
        );
        $statement->execute([$movieId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertFalse(
            $row['status'] === 'archived' && (int) $row['active'] > 0,
            "Bất biến bị phá: phim {$movieId} archived nhưng còn {$row['active']} suất draft/open."
        );
    }

    private function showtimeCount(int $movieId): int
    {
        $statement = $this->authPdo()->prepare('SELECT COUNT(*) FROM showtimes WHERE movie_id = ?');
        $statement->execute([$movieId]);
        return (int) $statement->fetchColumn();
    }

    private function showtimeStatus(int $showtimeId): string
    {
        $statement = $this->authPdo()->prepare('SELECT status FROM showtimes WHERE id = ?');
        $statement->execute([$showtimeId]);
        return (string) $statement->fetchColumn();
    }

    // ==============================================================
    // Race harness
    // ==============================================================

    /**
     * Coordinator mở transaction, chạy `$lock`, rồi lần lượt thả từng worker và chờ thấy nó đang
     * chờ đúng record (`$object`/`$index`/`$lockData`) do coordinator giữ; sau cùng commit.
     *
     * Ownership chỉ được ghi SAU khi mọi worker đã xác nhận thoát (đọc từ file kết quả của chúng)
     * và, với row của coordinator, chỉ khi commit đã trả true (`$onCommitted`).
     *
     * @param callable(): mixed $lock
     * @param list<array{string,array<string,mixed>}> $workers [role, params]
     * @param (callable(): void)|null $onCommitted
     * @return array<string,array<string,mixed>> Kết quả theo role.
     */
    private function runRace(
        callable $lock,
        array $workers,
        string $object,
        string $index,
        ?string $lockData,
        ?callable $onCommitted = null
    ): array {
        $pdo = $this->authPdo();
        $script = dirname(__DIR__, 2) . '/Support/movie_archive_worker.php';
        $tmpDir = sys_get_temp_dir() . '/mvrace-' . bin2hex(random_bytes(6));
        if (!mkdir($tmpDir, 0700, true)) {
            throw new RuntimeException('Không tạo được thư mục tạm cho race.');
        }

        $procs = [];
        $primary = null;
        $outcomes = [];
        $commitAttempted = false;
        $committed = false;
        try {
            $pdo->beginTransaction();
            $lock();
            $coordinatorId = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

            foreach ($workers as $index_ => [$role, $params]) {
                $entry = $this->spawnWorker($script, $tmpDir, $index_, $role, $params);
                $procs[] = $entry;
                $connectionId = $this->waitForReady($entry);
                file_put_contents($entry['barrier'], 'go');
                $this->assertTrue(
                    $this->waitForRecordWait($connectionId, $coordinatorId, $object, $index, $lockData),
                    "Worker {$role} chưa được thấy chờ đúng record {$object}.{$index}; không nhả khóa rồi suy diễn race. "
                    . 'Khóa đang chờ của worker: ' . $this->waitingLocks($connectionId)
                    . '; kết quả: ' . (string) @file_get_contents($entry['result'])
                );
            }

            $commitAttempted = true;
            $this->assertTrue($pdo->commit());
            $committed = true;
            if ($onCommitted !== null) {
                $onCommitted();
            }

            foreach ($procs as $entry) {
                $this->collectWorker($entry);
            }
        } catch (Throwable $e) {
            $primary = $e;
        }

        $allExited = $this->stopWorkers($procs);
        if (!$allExited) {
            // Worker còn sống có thể còn ghi: không rollback/DELETE, không ghi ownership.
            $this->cleanupBlocked = 'worker chưa xác nhận thoát; tmp=' . $tmpDir;
        } else {
            if ($commitAttempted && !$committed) {
                $this->unresolved[] = 'commit coordinator không xác nhận được; row coordinator (nếu có) không được track';
            }
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Worker đã thoát: kết quả trên file là cuối cùng, ghi ownership theo đúng id báo về.
            foreach ($procs as $entry) {
                $decoded = is_file($entry['result']) ? json_decode((string) file_get_contents($entry['result']), true) : null;
                $result = is_array($decoded) ? $decoded : null;
                $this->registerOwnership($entry['role'], $result);
                if ($result !== null) {
                    $outcomes[$entry['role']] = $result;
                }
            }
            foreach (glob($tmpDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($tmpDir);
        }

        if ($primary !== null) {
            throw $primary;
        }
        if (!$allExited) {
            $this->fail('BLOCKED: ' . $this->cleanupBlocked);
        }
        if ($this->unresolved !== []) {
            $this->fail('Tài nguyên có thể chưa dọn (ownership không xác định): ' . implode(' | ', $this->unresolved));
        }
        return $outcomes;
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function spawnWorker(string $script, string $tmpDir, int $index, string $role, array $params): array
    {
        $entry = [
            'role' => $role,
            'barrier' => "{$tmpDir}/barrier_{$index}",
            'ready' => "{$tmpDir}/ready_{$index}.json",
            'result' => "{$tmpDir}/result_{$index}.json",
        ];
        // `create_movie_2` chỉ là nhãn để phân biệt hai worker cùng việc.
        $workerRole = $role === 'create_movie_2' ? 'create_movie' : $role;
        $pipes = [];
        $proc = proc_open(
            [
                PHP_BINARY, $script, $this->databaseDsn(), (string) getenv('CINEMA_DB_USER'), $workerRole,
                json_encode($params, JSON_THROW_ON_ERROR), $entry['barrier'], $entry['ready'], $entry['result'],
            ],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            null,
            [
                'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                'HOME' => getenv('HOME') ?: '/tmp',
                'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
            ]
        );
        $this->assertIsResource($proc, "Không fork được worker {$role}.");

        return $entry + ['proc' => $proc, 'pipes' => $pipes];
    }

    /** @param array<string,mixed> $entry */
    private function waitForReady(array $entry): int
    {
        $deadline = microtime(true) + 30.0;
        while (microtime(true) < $deadline) {
            $decoded = is_file($entry['ready']) ? json_decode((string) file_get_contents($entry['ready']), true) : null;
            if (is_array($decoded) && isset($decoded['connection_id'])) {
                return (int) $decoded['connection_id'];
            }
            if (!proc_get_status($entry['proc'])['running']) {
                $this->fail("Worker {$entry['role']} thoát trước khi sẵn sàng: " . @file_get_contents($entry['result']));
            }
            usleep(2000);
        }
        $this->fail("Worker {$entry['role']} không báo connection id.");
    }

    /**
     * Blocker so theo transaction id của coordinator, không theo thread: khóa ngầm của INSERT
     * chưa commit được convert khi có người chờ và performance_schema có thể gán THREAD_ID khác.
     */
    private function waitForRecordWait(int $workerId, int $coordinatorId, string $object, string $index, ?string $lockData): bool
    {
        $trx = $this->authPdo()->prepare(
            "SELECT l.ENGINE_TRANSACTION_ID
             FROM performance_schema.data_locks l
             JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID
             WHERE t.PROCESSLIST_ID = ? AND l.LOCK_TYPE = 'TABLE' AND l.OBJECT_NAME = ?
             LIMIT 1"
        );
        $trx->execute([$coordinatorId, $object]);
        $coordinatorTrx = $trx->fetchColumn();
        if ($coordinatorTrx === false) {
            return false;
        }

        $sql = "SELECT COUNT(*)
                FROM performance_schema.data_lock_waits waits
                JOIN performance_schema.data_locks requested
                  ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                JOIN performance_schema.threads requester
                  ON requester.THREAD_ID = requested.THREAD_ID
                WHERE requested.OBJECT_SCHEMA = DATABASE()
                  AND requested.OBJECT_NAME = ?
                  AND requested.INDEX_NAME = ?
                  AND requested.LOCK_TYPE = 'RECORD'
                  AND (? IS NULL OR requested.LOCK_DATA = ?)
                  AND requester.PROCESSLIST_ID = ?
                  AND waits.BLOCKING_ENGINE_TRANSACTION_ID = ?";
        $statement = $this->authPdo()->prepare($sql);
        $deadline = microtime(true) + 15.0;
        while (microtime(true) < $deadline) {
            $statement->execute([$object, $index, $lockData, $lockData, $workerId, $coordinatorTrx]);
            if ((int) $statement->fetchColumn() > 0) {
                return true;
            }
            usleep(2000);
        }
        return false;
    }

    /** Chẩn đoán khi không thấy chờ đúng record: khóa WAITING hiện có của connection worker. */
    private function waitingLocks(int $connectionId): string
    {
        $statement = $this->authPdo()->prepare(
            "SELECT l.OBJECT_NAME, l.INDEX_NAME, l.LOCK_TYPE, l.LOCK_MODE, l.LOCK_DATA,
                    w.BLOCKING_THREAD_ID, bt.PROCESSLIST_ID AS blocking_processlist_id,
                    w.BLOCKING_ENGINE_TRANSACTION_ID
             FROM performance_schema.data_locks l
             JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID
             LEFT JOIN performance_schema.data_lock_waits w ON w.REQUESTING_ENGINE_LOCK_ID = l.ENGINE_LOCK_ID
             LEFT JOIN performance_schema.threads bt ON bt.THREAD_ID = w.BLOCKING_THREAD_ID
             WHERE t.PROCESSLIST_ID = ? AND l.LOCK_STATUS = 'WAITING'"
        );
        $statement->execute([$connectionId]);
        return json_encode($statement->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE) ?: '[]';
    }

    /** @param array<string,mixed> $entry @return array<string,mixed> */
    private function collectWorker(array $entry): array
    {
        $deadline = microtime(true) + 60.0;
        while (proc_get_status($entry['proc'])['running']) {
            if (microtime(true) > $deadline) {
                $this->fail("Worker {$entry['role']} timeout.");
            }
            usleep(2000);
        }
        $decoded = json_decode((string) @file_get_contents($entry['result']), true);
        $this->assertIsArray($decoded, "Worker {$entry['role']} phải ghi JSON kết quả.");
        return $decoded;
    }

    /** @param list<array<string,mixed>> $procs */
    private function stopWorkers(array $procs): bool
    {
        foreach ($procs as $entry) {
            if (proc_get_status($entry['proc'])['running']) {
                proc_terminate($entry['proc']);
            }
        }
        $deadline = microtime(true) + 10.0;
        do {
            $running = array_filter($procs, static fn (array $entry): bool => proc_get_status($entry['proc'])['running']);
            if ($running === []) {
                break;
            }
            usleep(2000);
        } while (microtime(true) < $deadline);

        foreach ($running as $entry) {
            proc_terminate($entry['proc'], 9);
        }
        usleep(200000);

        $allExited = true;
        foreach ($procs as $entry) {
            if (proc_get_status($entry['proc'])['running']) {
                $allExited = false;
                continue;
            }
            foreach ($entry['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($entry['proc']);
        }
        return $allExited;
    }
}
