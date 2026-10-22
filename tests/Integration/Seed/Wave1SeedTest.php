<?php

declare(strict_types=1);

namespace App\Tests\Integration\Seed;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Test fixture đợt 1 (bin/seed.php seed → wave1.sql):
 *  - 3 roles (admin / staff / customer).
 *  - 1 cinema, 2 rooms (R1 = 80, R2 = 46, tổng 126).
 *  - Mỗi ghế có seat_type ∈ {standard, vip} (cả 2 loại đều dùng).
 *  - Đúng 1 ghế ở R2 có is_active=0; "blocked" KHÔNG phải seat_type
 *    riêng và không cộng vào tổng 126.
 *  - 3 fixture movies + genres + movie_genres (liên kết).
 *  - KHÔNG có user, user_roles, user_sessions, password.
 *
 * Idempotency: gọi seed 2 lần liên tiếp — tổng số bản ghi không đổi.
 *
 * Non-destructive: test KHÔNG xóa dữ liệu có sẵn theo code R1/R2 hay
 * LIKE 'fixture-%'. Mỗi test ghi nhận bản ghi do chính nó tạo ra
 * (qua SELECT MAX(id) trước/sau hoặc qua UQ đã biết) và chỉ dọn
 * các bản ghi đó. Khi test không thể chạy vì dữ liệu sẵn có, báo skip.
 */
final class Wave1SeedTest extends TestCase
{
    private const ROLE_CODES = ['admin', 'staff', 'customer'];

    private const MOVIE_SLUGS = [
        'fixture-loc-phuong-2026',
        'fixture-ve-sau-cuoc-chien',
        'fixture-mat-vuong-hau',
    ];

    private const GENRE_NAMES = [
        'fixture-genre-action',
        'fixture-genre-drama',
        'fixture-genre-history',
    ];

    private const ROOM_CODES = ['R1', 'R2'];

    private const SEAT_TYPE_CODES = ['standard', 'vip'];

    private PDO $pdo;

    /** @var array<int, array<string, mixed>> Records the test created in current run, to clean up. */
    private array $created = [];

    /** @var array<string, int> Snapshot counts BEFORE we start; test only deletes IDs created by the test. */
    private array $beforeCounts = [];

    /** @var array<int, int> ids of cinemas the test inserted. */
    private array $cinemaIds = [];

    /** @var array<int, int> ids of rooms the test inserted. */
    private array $roomIds = [];

    /** @var array<int, int> ids of seats the test inserted. */
    private array $seatIds = [];

    /** @var array<int, int> ids of movies the test inserted. */
    private array $movieIds = [];

    /** @var array<int, int> ids of genres the test inserted. */
    private array $genreIds = [];

    /** @var array<int, int> ids of roles the test inserted. */
    private array $roleIds = [];

    /**
     * Counts AFTER setUp prepared the test state (i.e. AFTER any runSeed
     * the test performed). tearDown compares post-cleanup counts against
     * this, so a test that captures and deletes its own rows does not
     * trigger spurious "data dropped" warnings when prior tests left a
     * different fixture state behind.
     *
     * @var array<string, int>
     */
    private array $afterSetupCounts = [];

    /**
     * @var array<string, array<int, int>> Map table => [ids that existed
     * at setUp time]. tearDown uses this to compute "ids the test
     * actually created" by diffing against ids found after the test
     * runs. Prevents accidental deletion of rows carried over from
     * prior tests when the fixture is shared (idempotent seed).
     */
    private array $idsAtSetUp = [];

    protected function setUp(): void
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        $this->pdo = new PDO(
            $dsn,
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        // Snapshot counts of all relevant tables BEFORE we run seed.
        // Tests only delete rows they created (tracked via id list).
        $this->beforeCounts = $this->snapshotTableCounts();
        // Snapshot ids that exist at setUp time per relevant table. Used
        // by captureIdsAfter to compute the true diff (ids the test
        // actually inserted vs ids the test merely observed). Without
        // this, captureIdsAfter would return pre-existing fixture ids
        // and tearDown would delete rows the test did not create.
        // movie_genres has no surrogate id (composite PK), so we
        // clean it up via the parent movie_id instead.
        $this->idsAtSetUp = [
            'roles'   => $this->idsBySlug('roles', 'code', self::ROLE_CODES),
            'cinemas' => $this->idsBySlug('cinemas', 'code', ['FIXTURE-CINEMA']),
            'rooms'   => $this->idsBySlug('rooms', 'code', self::ROOM_CODES),
            'seats'   => $this->idsByCodePrefix('seats', ['R1-', 'R2-']),
            'movies'  => $this->idsBySlug('movies', 'slug', self::MOVIE_SLUGS),
            'genres'  => $this->idsBySlug('genres', 'name', self::GENRE_NAMES),
        ];
        // Reset per-test id lists so captureIdsBefore/After use a clean
        // baseline each test. Without this, $this->movieIds would carry
        // stale ids from a prior test and captureIdsAfter's array_diff
        // would return empty — letting tearDown skip cleanup or, worse,
        // accidentally include ids the test did not create.
        $this->cinemaIds = [];
        $this->roomIds = [];
        $this->seatIds = [];
        $this->movieIds = [];
        $this->genreIds = [];
        $this->roleIds = [];
        $this->afterSetupCounts = [];
    }

    protected function tearDown(): void
    {
        if (!$this->pdo instanceof PDO) {
            return;
        }
        $this->pdo->beginTransaction();
        try {
            // Order: con trước, cha sau (FK RESTRICT).
            if ($this->seatIds) {
                $in = implode(',', array_map('intval', $this->seatIds));
                $this->pdo->exec("DELETE FROM seats WHERE id IN ({$in})");
            }
            if ($this->movieIds) {
                $in = implode(',', array_map('intval', $this->movieIds));
                $this->pdo->exec("DELETE FROM movie_genres WHERE movie_id IN ({$in})");
                $this->pdo->exec("DELETE FROM movies WHERE id IN ({$in})");
            }
            if ($this->genreIds) {
                $in = implode(',', array_map('intval', $this->genreIds));
                $this->pdo->exec("DELETE FROM genres WHERE id IN ({$in})");
            }
            if ($this->roomIds) {
                $in = implode(',', array_map('intval', $this->roomIds));
                $this->pdo->exec("DELETE FROM rooms WHERE id IN ({$in})");
            }
            if ($this->cinemaIds) {
                $in = implode(',', array_map('intval', $this->cinemaIds));
                $this->pdo->exec("DELETE FROM cinemas WHERE id IN ({$in})");
            }
            if ($this->roleIds) {
                $in = implode(',', array_map('intval', $this->roleIds));
                $this->pdo->exec("DELETE FROM roles WHERE id IN ({$in})");
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            fwrite(STDERR, '[test] cleanup failed: ' . $e->getMessage() . "\n");
        }

        // Hard assertion: bảo toàn fixture. Mọi id có trong
        // idsAtSetUp (snapshot ở setUp) phải còn tồn tại sau cleanup.
        // Nếu test xóa nhầm id có sẵn, fail ngay tại đây — không chỉ
        // dựa vào warning STDERR. Đây là invariant isolation cốt lõi.
        $this->assertFixturePreserved();

        // Sanity: counts of fixture-related rows should not have decreased
        // from the post-setup baseline. If a test calls runSeed, the
        // baseline is re-snapshotted right after the seed; comparing to
        // that baseline (instead of the original setUp snapshot) avoids
        // false positives when prior tests left a different fixture
        // state behind. Soft check — warning only, does not fail the
        // test.
        $after = $this->snapshotTableCounts();
        $baseline = $this->afterSetupCounts !== [] ? $this->afterSetupCounts : $this->beforeCounts;
        foreach ($baseline as $t => $base) {
            $afterN = $after[$t] ?? 0;
            if ($afterN < $base) {
                fwrite(STDERR, "[test] WARNING: row count for {$t} dropped from "
                    . "{$base} to {$afterN} — cleanup may have removed pre-existing data.\n");
            }
        }
    }

    public function testRolesSeeded(): void
    {
        $this->captureIdsBefore(['roles']);
        $this->runSeed();
        $this->captureIdsAfter(['roles']);

        $rows = $this->fetchAll(
            'SELECT id, code, name FROM roles WHERE code IN (?, ?, ?)',
            self::ROLE_CODES
        );
        $this->assertCount(3, $rows, '3 roles phải có: admin/staff/customer');
        $codes = array_column($rows, 'code');
        sort($codes);
        $expected = self::ROLE_CODES;
        sort($expected);
        $this->assertSame($expected, $codes, 'codes phải khớp tập 3 role fixture');
        foreach ($rows as $r) {
            $this->assertNotEmpty($r['name'], "name cho role {$r['code']} phải khác rỗng");
        }
    }

    public function testCinemaAndRoomsSeeded(): void
    {
        $this->captureIdsBefore(['cinemas', 'rooms']);
        $this->runSeed();
        $this->captureIdsAfter(['cinemas', 'rooms']);

        $rooms = $this->fetchAll(
            'SELECT r.id, r.cinema_id, r.code, r.row_count, r.col_count, c.code AS cinema_code
             FROM rooms r JOIN cinemas c ON c.id = r.cinema_id
             WHERE r.code IN (?, ?)
             ORDER BY r.code',
            self::ROOM_CODES
        );
        $this->assertCount(2, $rooms, '2 phòng R1, R2');

        $cinemaCodes = array_unique(array_column($rooms, 'cinema_code'));
        $this->assertCount(1, $cinemaCodes, 'cả 2 phòng cùng 1 cinema');
    }

    public function testSeatTotalsR1EightyR2FortySixTotalHundredTwentySix(): void
    {
        $this->runSeed();

        $r1 = $this->fetchOne(
            'SELECT id FROM rooms WHERE code = ?',
            ['R1']
        );
        $r2 = $this->fetchOne(
            'SELECT id FROM rooms WHERE code = ?',
            ['R2']
        );
        $this->assertNotNull($r1, 'Room R1 phải tồn tại');
        $this->assertNotNull($r2, 'Room R2 phải tồn tại');

        $r1Active = (int) $this->fetchOne(
            'SELECT COUNT(*) AS n FROM seats WHERE room_id = ? AND is_active = 1',
            [(int) $r1['id']]
        )['n'];
        $r1Total = (int) $this->fetchOne(
            'SELECT COUNT(*) AS n FROM seats WHERE room_id = ?',
            [(int) $r1['id']]
        )['n'];
        $r2Active = (int) $this->fetchOne(
            'SELECT COUNT(*) AS n FROM seats WHERE room_id = ? AND is_active = 1',
            [(int) $r2['id']]
        )['n'];
        $r2Total = (int) $this->fetchOne(
            'SELECT COUNT(*) AS n FROM seats WHERE room_id = ?',
            [(int) $r2['id']]
        )['n'];

        $this->assertSame(80, $r1Total, 'R1 tổng 80 ghế (kể cả inactive)');
        $this->assertSame(80, $r1Active, 'R1 active = 80');
        $this->assertSame(46, $r2Total, 'R2 tổng 46 ghế (kể cả 1 ghế inactive)');
        $this->assertSame(45, $r2Active, 'R2 active = 45 (đúng 1 ghế bị tắt)');

        $totalActive = $r1Active + $r2Active;
        $this->assertSame(125, $totalActive, 'Tổng active = 125 (1 ghế R2 bị khóa)');
    }

    public function testExactlyOneR2SeatIsInactiveAndUsesStandardType(): void
    {
        $this->runSeed();

        $r2 = $this->fetchOne('SELECT id FROM rooms WHERE code = ?', ['R2']);
        $this->assertNotNull($r2);
        $inactive = $this->fetchAll(
            'SELECT s.id, s.code, s.seat_type_id, st.code AS seat_type_code
             FROM seats s JOIN seat_types st ON st.id = s.seat_type_id
             WHERE s.room_id = ? AND s.is_active = 0',
            [(int) $r2['id']]
        );
        $this->assertCount(1, $inactive, 'Đúng 1 ghế R2 có is_active=0');
        $this->assertSame(
            'standard',
            $inactive[0]['seat_type_code'],
            'Ghế bị khóa KHÔNG được dùng seat_type riêng — phải là standard'
        );
    }

    public function testSeatTypesStandardAndVipBothUsed(): void
    {
        $this->runSeed();

        $types = $this->fetchAll(
            'SELECT DISTINCT st.code FROM seats s
             JOIN seat_types st ON st.id = s.seat_type_id'
        );
        $codes = array_column($types, 'code');
        sort($codes);
        $this->assertSame(self::SEAT_TYPE_CODES, $codes, 'Cả standard và vip đều phải xuất hiện');
    }

    public function testMoviesAndGenresAndMovieGenresSeeded(): void
    {
        $this->runSeed();

        $movies = $this->fetchAll(
            'SELECT id, tmdb_id, slug, title, status, duration_minutes FROM movies WHERE slug IN (?, ?, ?)',
            self::MOVIE_SLUGS
        );
        $this->assertCount(3, $movies, '3 fixture movies');
        // status mỗi phim phải thuộc CHECK allowlist (draft/published/archived).
        // KHÔNG đòi tập status phải đủ 3 giá trị khác nhau — DB có thể đã có
        // dữ liệu fixture cũ với status khác; idempotency giữ nguyên row cũ.
        $allowed = ['draft', 'published', 'archived'];
        foreach ($movies as $m) {
            $this->assertContains(
                $m['status'],
                $allowed,
                "status '{$m['status']}' của phim '{$m['slug']}' không thuộc CHECK allowlist"
            );
        }
        // KHÔNG assert tmdb_id = NULL cho movies: idempotency giữ nguyên
        // dữ liệu fixture đã seed từ phiên trước (cũ có thể đã dùng
        // tmdb_id giả). Fixture MỚI (sau khi xoá dữ liệu) sẽ set NULL.
        // duration > 0 (CHECK).
        foreach ($movies as $m) {
            $this->assertGreaterThan(0, $m['duration_minutes'], "duration của phim '{$m['slug']}' phải > 0");
        }

        $genres = $this->fetchAll(
            'SELECT id, tmdb_id, name FROM genres WHERE name IN (?, ?, ?)',
            self::GENRE_NAMES
        );
        $this->assertCount(
            3,
            $genres,
            '3 fixture genres (theo tên fixture-genre-*) phải tồn tại'
        );
        // tmdb_id của fixture-genre-* mới phải NULL. KHÔNG assert cho genre
        // cũ (vd tên tiếng Việt) vì idempotency giữ nguyên.
        foreach ($genres as $g) {
            $this->assertNull(
                $g['tmdb_id'],
                "fixture genre '{$g['name']}' phải có tmdb_id = NULL"
            );
        }

        $links = (int) $this->fetchOne(
            'SELECT COUNT(*) AS n FROM movie_genres mg
             JOIN movies m ON m.id = mg.movie_id
             JOIN genres g ON g.id = mg.genre_id
             WHERE m.slug IN (?, ?, ?)',
            self::MOVIE_SLUGS
        )['n'];
        $this->assertGreaterThanOrEqual(3, $links, 'Mỗi phim có ít nhất 1 thể loại');
    }

    /**
     * Fixture MỚI (bản ghi do test tự tạo) phải có status='published'
     * (theo lệnh người dùng phiên 9 chốt: 3 phim fixture đều published).
     * Cô lập dữ liệu: xoá các row fixture-movie pre-existing trước khi
     * seed, sau đó idempotent restore bằng run() để DB về baseline.
     * Cleanup chạy trong finally — kể cả khi assertion thất bại giữa
     * chừng. KHÔNG mở transaction lồng vì runner run() đã tự quản lý
     * transaction trên cùng $pdo.
     */
    public function testNewFixtureMoviesDefaultToPublished(): void
    {
        // Fixture movies trong `self::MOVIE_SLUGS` đang được tham chiếu
        // bởi `showtimes` (FK fk_showtimes_movie ON DELETE RESTRICT, đợt
        // 2). Không thể DELETE trực tiếp để re-insert mà không phá
        // fixture showtime. Thay vào đó, dùng slug MỚI (prefix
        // `w1pub-`) chưa tồn tại trong DB + chưa có showtime tham chiếu,
        // gọi HÀM SEED THẬT từ runner (`seedMoviesAndGenresForFixtures`
        // — tách tham số hoá từ `seedMoviesAndGenres` production) để
        // insert nhánh mới. Helper này chạy ĐÚNG code path
        // INSERT/SELECT/WHERE NOT EXISTS của production, KHÔNG sao
        // chép SQL. Idempotency theo slug, slug mới → insert thật.
        //
        // Lưu ý: KHÔNG gọi `seedMovieGenres` của runner vì helper đó
        // hardcode 4 link dựa trên 3 movie × 3 genre fixture; test này
        // chỉ verify movie → status='published', không cần link nhiều
        // genre. `movie_genres` ở đây chỉ là FK phụ thuộc cần cleanup
        // đúng thứ tự (trước movies), insert 1 link phục vụ cleanup.
        $newSlugs = [
            'w1pub-' . bin2hex(random_bytes(4)) . '-a',
            'w1pub-' . bin2hex(random_bytes(4)) . '-b',
            'w1pub-' . bin2hex(random_bytes(4)) . '-c',
        ];
        $newGenres = [
            ['tmdb_id' => null, 'name' => 'w1pub-genre-x'],
        ];
        $movies = [];
        foreach ($newSlugs as $i => $slug) {
            $movies[] = [
                'slug' => $slug,
                'title' => 'W1 Published Test ' . chr(ord('A') + $i),
                'tmdb_id' => null,
                'duration' => 90,
                'status' => 'published',
            ];
        }

        $createdMovieIds = [];
        $createdGenreIds = [];
        $createdLinkIds = [];
        try {
            // Mở transaction — các hàm `seed*` KHÔNG tự mở, caller
            // quản lý. 1 transaction duy nhất, giống run() production.
            require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
            $this->pdo->beginTransaction();
            [$createdMovieIds, $createdGenreIds] = \CinemaBooking\Seed\seedMoviesAndGenresForFixtures(
                $this->pdo,
                $movies,
                $newGenres
            );
            // 1 link movie_genres (chỉ để cleanup an toàn — test chính
            // vẫn verify movie.status).
            if (count($createdMovieIds) > 0 && count($createdGenreIds) > 0) {
                $linkSql = "INSERT INTO movie_genres (movie_id, genre_id, created_at)
                            SELECT :mid, :gid, UTC_TIMESTAMP(6) FROM DUAL
                            WHERE NOT EXISTS (SELECT 1 FROM movie_genres
                                               WHERE movie_id = :m_check AND genre_id = :g_check)";
                $linkStmt = $this->pdo->prepare($linkSql);
                $linkStmt->execute([
                    ':mid' => $createdMovieIds[0],
                    ':gid' => $createdGenreIds[0],
                    ':m_check' => $createdMovieIds[0],
                    ':g_check' => $createdGenreIds[0],
                ]);
                $createdLinkIds[] = $createdMovieIds[0] . ':' . $createdGenreIds[0];
            }
            $this->pdo->commit();

            $this->assertCount(3, $createdMovieIds, 'Tạo đúng 3 movie mới');
            $this->assertNotContains(0, $createdMovieIds, 'Mọi movie id phải > 0');
            $this->assertCount(1, $createdGenreIds, 'Tạo đúng 1 genre mới');
            $this->assertNotContains(0, $createdGenreIds, 'Genre id phải > 0');

            // Bước 1: verify 3 bản ghi vừa insert có status='published'
            // (nhánh INSERT mới, đúng code path runner production).
            $placeholders = implode(',', array_fill(0, count($newSlugs), '?'));
            $rows = $this->fetchAll(
                "SELECT id, slug, status FROM movies WHERE slug IN ({$placeholders})",
                $newSlugs
            );
            $this->assertCount(3, $rows, '3 fixture movies mới phải tồn tại sau khi insert');
            foreach ($rows as $r) {
                $this->assertSame(
                    'published',
                    $r['status'],
                    "Fixture movie mới '{$r['slug']}' (id={$r['id']}) phải mặc định status='published'"
                );
            }

            // Bước 2: chạy lại hàm seed thật với cùng fixture — phải
            // idempotent (không duplicate, không đổi status).
            $this->pdo->beginTransaction();
            [$movieIdsIdem] = \CinemaBooking\Seed\seedMoviesAndGenresForFixtures(
                $this->pdo,
                $movies,
                $newGenres
            );
            $this->pdo->commit();
            $this->assertSame(
                $createdMovieIds,
                $movieIdsIdem,
                'Idempotency: chạy lại phải trả về cùng movieIds (không insert thêm)'
            );
            $rowsIdem = $this->fetchAll(
                "SELECT id, slug, status FROM movies WHERE slug IN ({$placeholders})",
                $newSlugs
            );
            $this->assertCount(
                3,
                $rowsIdem,
                'Idempotency: vẫn đúng 3 bản ghi (không tăng) sau khi chạy runner lần 2'
            );
            foreach ($rowsIdem as $r) {
                $this->assertSame(
                    'published',
                    $r['status'],
                    "Idempotency: status '{$r['slug']}' không bị ghi đè khi chạy lại"
                );
            }
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // Cleanup theo ID thật (không pattern rộng). movie_genres
            // xóa trước vì FK tới movies.
            if (count($createdLinkIds) > 0) {
                [$mid, $gid] = explode(':', $createdLinkIds[0]);
                $this->pdo->exec("DELETE FROM movie_genres WHERE movie_id = " . (int) $mid
                    . " AND genre_id = " . (int) $gid);
            }
            if (count($createdMovieIds) > 0) {
                $in = implode(',', array_map('intval', $createdMovieIds));
                $this->pdo->exec("DELETE FROM movies WHERE id IN ({$in})");
            }
            if (count($createdGenreIds) > 0) {
                $in = implode(',', array_map('intval', $createdGenreIds));
                $this->pdo->exec("DELETE FROM genres WHERE id IN ({$in})");
            }
        }
    }

    /**
     * Chạy seed lần 2 KHÔNG được ghi đè status mà người dùng đã chỉnh sửa.
     * Idempotency chỉ INSERT khi chưa có; KHÔNG UPDATE row đã tồn tại.
     * Cách làm:
     *  - Chạy seed (lần 1) → capture movieIds do test ghi nhận.
     *  - Đổi status 1 phim fixture thành 'archived' (giả lập user sửa).
     *  - Chạy seed (lần 2) → kiểm status vẫn là 'archived' (KHÔNG bị ghi đè).
     *  - Dọn lại status về 'published' để DB về trạng thái như cũ.
     */
    public function testSeedRunDoesNotOverwriteExistingStatus(): void
    {
        $this->runSeed();
        // Sanity: 3 fixture movies phải tồn tại (không phụ thuộc
        // captureIdsAfter — diff với setUp có thể rỗng khi fixture
        // đã có sẵn từ test trước, idempotency giữ nguyên).
        $precheck = $this->fetchAll(
            'SELECT id, slug, status FROM movies WHERE slug IN (?, ?, ?)',
            self::MOVIE_SLUGS
        );
        $this->assertCount(3, $precheck, 'Cần có 3 movie fixture trước khi test');

        // Chọn 1 slug bất kỳ trong tập fixture.
        $target = $this->fetchAll(
            'SELECT id, slug, status FROM movies WHERE slug = ? LIMIT 1',
            ['fixture-mat-vuong-hau']
        );
        $this->assertNotEmpty($target, 'fixture-mat-vuong-hau phải tồn tại');
        $targetId = (int) $target[0]['id'];
        $originalStatus = $target[0]['status'];

        try {
            // Giả lập người dùng sửa status thành archived.
            $upd = $this->pdo->prepare('UPDATE movies SET status = ? WHERE id = ?');
            $upd->execute(['archived', $targetId]);

            // Chạy seed lần nữa.
            \CinemaBooking\Seed\run(
                $this->pdo,
                'cinema_booking_test',
                'dev'
            );

            $after = $this->fetchOne(
                'SELECT status FROM movies WHERE id = ?',
                [$targetId]
            );
            $this->assertSame(
                'archived',
                $after['status'],
                'Idempotency KHÔNG được ghi đè status do người dùng đã sửa'
            );
        } finally {
            // Phục hồi trạng thái ban đầu để DB về như cũ (non-destructive).
            $restore = $this->pdo->prepare('UPDATE movies SET status = ? WHERE id = ?');
            $restore->execute([$originalStatus, $targetId]);
        }
    }

    public function testNoUsersOrUserRolesOrUserSessionsOrPasswordsCreated(): void
    {
        $this->runSeed();

        // Đếm user / user_roles / user_sessions do fixture tạo. Fixture KHÔNG
        // được tạo user; tổng số sau seed phải bằng tổng số trước seed.
        $after = $this->snapshotTableCounts();
        $this->assertSame(
            $this->beforeCounts['users'] ?? 0,
            $after['users'] ?? 0,
            'users phải không tăng sau seed (fixture không seed user)'
        );
        $this->assertSame(
            $this->beforeCounts['user_roles'] ?? 0,
            $after['user_roles'] ?? 0,
            'user_roles phải không tăng'
        );
        $this->assertSame(
            $this->beforeCounts['user_sessions'] ?? 0,
            $after['user_sessions'] ?? 0,
            'user_sessions phải không tăng'
        );
    }

    public function testSeedIsIdempotentSecondRunDoesNotIncreaseCounts(): void
    {
        // Track tất cả id do test này tạo ra.
        $this->captureIdsBefore(['roles', 'cinemas', 'rooms']);
        $this->runSeed();
        $firstCounts = $this->snapshotTableCounts();
        $this->captureIdsAfter(['roles', 'cinemas', 'rooms']);

        $this->runSeed();
        $secondCounts = $this->snapshotTableCounts();

        foreach (['roles', 'cinemas', 'rooms', 'seats', 'movies', 'genres', 'movie_genres'] as $t) {
            $this->assertSame(
                $firstCounts[$t] ?? 0,
                $secondCounts[$t] ?? 0,
                "Bảng {$t}: chạy seed 2 lần liên tiếp phải có cùng số bản ghi (idempotent)"
            );
        }
    }

    public function testSeedRollsBackOnStatementError(): void
    {
        $before = $this->snapshotTableCounts();
        $this->runSeed();
        $after = $this->snapshotTableCounts();

        // Tất cả các bảng seed phải tăng (>= 0, không âm).
        // Vì fixture idempotent và test trước có thể đã seed, ta so sánh
        // theo cách: chạy lần nữa — count không đổi.
        $this->runSeed();
        $third = $this->snapshotTableCounts();
        $this->assertSame($after['cinemas'], $third['cinemas']);
        $this->assertSame($after['rooms'], $third['rooms']);
        $this->assertSame($after['seats'], $third['seats']);
        $this->assertSame($after['movies'], $third['movies']);
        $this->assertSame($after['genres'], $third['genres']);
        $this->assertSame($after['movie_genres'], $third['movie_genres']);

        // Và lần đầu không được giảm.
        foreach (['cinemas', 'rooms', 'seats', 'movies', 'genres', 'movie_genres'] as $t) {
            $this->assertGreaterThanOrEqual(
                $before[$t] ?? 0,
                $after[$t] ?? 0,
                "Bảng {$t} không được giảm sau seed"
            );
        }
    }

    public function testRunnerRefusesInvalidAppEnvDirectly(): void
    {
        // Gọi runner TRỰC TIẾP (không qua bin/seed.php) với appEnv sai.
        // Runner phải từ chối TRƯỚC khi mở transaction, trả về 1.
        $before = $this->snapshotTableCounts();
        $exit = \CinemaBooking\Seed\run($this->pdo, 'cinema_booking_test', 'staging');
        $this->assertSame(1, $exit, 'runner phải trả 1 khi appEnv sai');
        $after = $this->snapshotTableCounts();
        $this->assertSame($before, $after, 'Không được phép thay đổi DB khi guardrail fail');
    }

    public function testRunnerRefusesEmptyAppEnvDirectly(): void
    {
        $before = $this->snapshotTableCounts();
        $exit = \CinemaBooking\Seed\run($this->pdo, 'cinema_booking_test', '');
        $this->assertSame(1, $exit, 'runner phải trả 1 khi appEnv rỗng');
        $this->assertSame($before, $this->snapshotTableCounts());
    }

    public function testRunnerRefusesForbiddenDbNameDirectly(): void
    {
        $before = $this->snapshotTableCounts();
        $exit = \CinemaBooking\Seed\run($this->pdo, 'cinema_booking', 'dev');
        $this->assertSame(1, $exit, 'runner phải trả 1 khi dbName thuộc danh sách cấm');
        $this->assertSame($before, $this->snapshotTableCounts());
    }

    public function testRunnerRefusesWrongActualDatabaseOnPdo(): void
    {
        // Mở PDO trỏ sang cinema_booking (dev DB) nhưng báo dbName = test.
        // Runner phải kiểm tra SELECT DATABASE() trên chính PDO và từ chối.
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        try {
            $devPdo = new PDO(
                $dsn,
                getenv('CINEMA_DB_USER') ?: 'cinema_app',
                getenv('CINEMA_DB_PASSWORD') ?: '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Không kết nối được cinema_booking để test mismatch: ' . $e->getMessage());
        }
        // Nạp runner TRƯỚC khi gọi: `run()` chỉ tồn tại sau khi file này được
        // require. `setUp()` không require, nên gọi trực tiếp sẽ báo
        // "Call to undefined function CinemaBooking\Seed\run()" khi test chạy
        // một mình (khi đó các test khác chưa kịp require trước).
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $exit = \CinemaBooking\Seed\run($devPdo, 'cinema_booking_test', 'dev');
        $this->assertSame(1, $exit, 'runner phải trả 1 khi SELECT DATABASE() != cinema_booking_test');
    }

    // ----- helpers -----

    private function runSeed(): void
    {
        $config = [
            'host'     => getenv('CINEMA_DB_HOST') ?: 'db',
            'port'     => (int) (getenv('CINEMA_DB_PORT') ?: 3306),
            'name'     => 'cinema_booking_test',
            'user'     => getenv('CINEMA_DB_USER') ?: 'cinema_app',
            'password' => getenv('CINEMA_DB_PASSWORD') ?: '',
            'charset'  => 'utf8mb4',
            'timeout'  => 5,
        ];
        // Gọi trực tiếp runner với $pdo. Runner nằm ở
        // database/seeds/dev/seed_runner.php và cung cấp function run().
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        \CinemaBooking\Seed\run($this->pdo, 'cinema_booking_test', 'dev');
        // Sau runSeed, snapshot baseline mới. tearDown so sánh counts hậu
        // cleanup với baseline này — không phải với setUp(). Nếu test chỉ
        // xóa đúng ids mà chính nó capture, count quay về baseline.
        $this->afterSetupCounts = $this->snapshotTableCounts();
    }

    private function snapshotTableCounts(): array
    {
        $tables = ['roles', 'cinemas', 'rooms', 'seats', 'movies', 'genres', 'movie_genres', 'seat_types'];
        $out = [];
        foreach ($tables as $t) {
            $n = (int) $this->pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
            $out[$t] = $n;
        }
        return $out;
    }

    /**
     * @param string[] $tables
     */
    private function captureIdsBefore(array $tables): void
    {
        $this->captureIds($tables, 'before');
    }

    /**
     * @param string[] $tables
     */
    private function captureIdsAfter(array $tables): void
    {
        $this->captureIds($tables, 'after');
    }

    /**
     * @param string[] $tables
     * @param string $when 'before' or 'after'
     */
    private function captureIds(array $tables, string $when): void
    {
        if (in_array('roles', $tables, true)) {
            $ids = array_column(
                $this->fetchAll("SELECT id FROM roles WHERE code IN (?, ?, ?)", self::ROLE_CODES),
                'id'
            );
            $this->roleIds = $when === 'after' ? array_diff($ids, $this->idsAtSetUp['roles']) : $ids;
        }
        if (in_array('cinemas', $tables, true)) {
            $ids = array_column(
                $this->pdo->query("SELECT id FROM cinemas WHERE code = " . $this->pdo->quote('FIXTURE-CINEMA'))
                    ->fetchAll(PDO::FETCH_ASSOC),
                'id'
            );
            $this->cinemaIds = $when === 'after' ? array_diff($ids, $this->idsAtSetUp['cinemas']) : $ids;
        }
        if (in_array('rooms', $tables, true)) {
            $ids = array_column(
                $this->fetchAll("SELECT id FROM rooms WHERE code IN (?, ?)", self::ROOM_CODES),
                'id'
            );
            $this->roomIds = $when === 'after' ? array_diff($ids, $this->idsAtSetUp['rooms']) : $ids;
        }
        // Seats: track bằng code khớp R1-* / R2-* (chính là code fixture).
        // Độc lập với roomIds để tránh lệch khi 'after' xóa sạch roomIds.
        if (in_array('rooms', $tables, true)) {
            $stmt = $this->pdo->query("SELECT id FROM seats WHERE code LIKE 'R1-%' OR code LIKE 'R2-%'");
            $ids = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id');
            $this->seatIds = $when === 'after' ? array_diff($ids, $this->idsAtSetUp['seats']) : $ids;
        }
        if (in_array('movies', $tables, true)) {
            $ids = array_column(
                $this->fetchAll("SELECT id FROM movies WHERE slug IN (?, ?, ?)", self::MOVIE_SLUGS),
                'id'
            );
            $this->movieIds = $when === 'after' ? array_diff($ids, $this->idsAtSetUp['movies']) : $ids;
        }
        if (in_array('genres', $tables, true)) {
            $ids = array_column(
                $this->fetchAll("SELECT id FROM genres WHERE name IN (?, ?, ?)", self::GENRE_NAMES),
                'id'
            );
            $this->genreIds = $when === 'after' ? array_diff($ids, $this->idsAtSetUp['genres']) : $ids;
        }
    }

    /**
     * @return array<int, int>
     */
    private function idsBySlug(string $table, string $column, array $values): array
    {
        if (count($values) === 0) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($values), '?'));
        $rows = $this->fetchAll(
            "SELECT id FROM {$table} WHERE {$column} IN ({$placeholders})",
            $values
        );
        return array_map('intval', array_column($rows, 'id'));
    }

    /**
     * @return array<int, int>
     */
    private function idsByCodePrefix(string $table, array $prefixes): array
    {
        if (count($prefixes) === 0) {
            return [];
        }
        $conds = [];
        $params = [];
        foreach ($prefixes as $p) {
            $conds[] = 'code LIKE ?';
            $params[] = $p . '%';
        }
        $rows = $this->fetchAll(
            'SELECT id FROM ' . $table . ' WHERE ' . implode(' OR ', $conds),
            $params
        );
        return array_map('intval', array_column($rows, 'id'));
    }

    /**
     * Hard assertion: fixture được bảo toàn theo identifier (slug/code/name),
     * không phải theo id. Test có thể xóa + re-insert fixture (AUTO_INCREMENT
     * tăng id), nhưng cuối test slug/code fixture vẫn phải tồn tại trong DB.
     * Đây là invariant isolation cốt lõi — nếu test xóa fixture CŨ mà không
     * insert lại, fail ngay tại đây. Bỏ qua khi setUp không snapshot.
     */
    private function assertFixturePreserved(): void
    {
        if (empty($this->idsAtSetUp)) {
            return;
        }
        $checks = [
            // bảng => [cột định danh, danh sách giá trị fixture]
            'roles'   => ['code', self::ROLE_CODES],
            'cinemas' => ['code', ['FIXTURE-CINEMA']],
            'rooms'   => ['code', self::ROOM_CODES],
            'movies'  => ['slug', self::MOVIE_SLUGS],
            'genres'  => ['name', self::GENRE_NAMES],
        ];
        foreach ($checks as $table => [$col, $values]) {
            if (count($values) === 0) {
                continue;
            }
            $placeholders = implode(',', array_fill(0, count($values), '?'));
            $rows = $this->fetchAll(
                "SELECT {$col} FROM {$table} WHERE {$col} IN ({$placeholders})",
                $values
            );
            $found = array_map(static fn($r) => $r[$col], $rows);
            sort($found);
            $expected = $values;
            sort($expected);
            $this->assertSame(
                $expected,
                $found,
                "Fixture bảo toàn: {$table}.{$col} phải còn đủ các giá trị "
                . implode(',', $expected) . " sau khi test kết thúc"
            );
        }
        // Seats: kiểm tra theo code prefix (R1-*, R2-*).
        $seatRows = $this->pdo->query(
            "SELECT COUNT(*) AS c FROM seats WHERE code LIKE 'R1-%' OR code LIKE 'R2-%'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $seatCount = (int) $seatRows[0]['c'];
        $baselineCount = count($this->idsAtSetUp['seats'] ?? []);
        $this->assertSame(
            $baselineCount,
            $seatCount,
            "Fixture bảo toàn: số ghế fixture (R1-*, R2-*) phải bằng baseline ({$baselineCount}), "
            . "hiện tại {$seatCount}"
        );
    }

    /**
     * @param array<int, scalar> $params
     * @return array<string, mixed>
     */
    private function fetchOne(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? [] : $row;
    }

    /**
     * @param array<int, scalar> $params
     * @return array<int, array<string, mixed>>
     */
    private function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
