<?php

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Test integration migration đợt 1 (database/migrations/2026_10_17_001_init_identity_catalog.*.sql).
 *
 * Tiêu chí nghiệm thu theo TASKS.md 3.1.4:
 *  - `up` thành công; FK chặn insert vi phạm (user thiếu role, seat ngoài
 *    room, movie_genres trùng); UNIQUE chặn trùng email/slug/tọa độ;
 *    `down` xoá sạch; chạy `up` lại idempotent; `SHOW TABLES` đếm đúng
 *    12 bảng; `schema_migrations` ghi đúng version/Applied_at.
 *
 * Phạm vi test DML (FK/UQ/CHECK) chạy trong transaction, ROLLBACK sau
 * mỗi case — KHÔNG để lại dữ liệu. Dùng prefix 'w1test-' (wave 1 test)
 * cho mọi giá trị do test tạo để tránh xung đột với dữ liệu sẵn có.
 *
 * Test DDL (down + up cycle) yêu cầu database rỗng để xác minh
 * idempotent. Trên `cinema_booking_test` hiện có dữ liệu seed từ phiên 9
 * (3 roles, 1 cinema, 2 rooms, 126 seats, 3 fixture movies, ...), nên
 * KHÔNG thể chạy down + up cycle mà không phá dữ liệu có sẵn. Test
 * down + up được đánh dấu skipped với ghi chú rõ lý do.
 *
 * Schema `cinema_booking_test` đã được apply ở phiên 8 và được seed ở
 * phiên 9. Test này CHỈ verify schema + constraints hiện có, không viết
 * lại DDL. Mọi test DML chạy trong transaction, ROLLBACK khi xong để
 * đảm bảo DB về nguyên trạng (non-destructive).
 */
final class Wave1Test extends TestCase
{
    /** Phiên 9 đã chạy migration này; version khớp với file trên đĩa. */
    private const WAVE1_VERSION = '2026_10_17_001_init_identity_catalog';

    /** 11 bảng nghiệp vụ đợt 1 theo docs/database-design.md mục 3. */
    private const WAVE1_TABLES = [
        'roles', 'users', 'user_roles', 'user_sessions',
        'cinemas', 'rooms', 'seat_types', 'seats',
        'movies', 'genres', 'movie_genres',
    ];

    private PDO $pdo;

    protected function setUp(): void
    {
        // Verify đang ở đúng DB trước mọi thao tác ghi (giống guardrail
        // bin/migrate.php — không hardcode tên DB trong code).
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
        $actualDb = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame(
            'cinema_booking_test',
            $actualDb,
            'BẮT BUỘC chạy trên cinema_booking_test. Đang ở: ' . $actualDb
        );

        // Bắt buộc schema đã sẵn sàng. Nếu chưa, test sẽ fail vì không thể
        // chứng minh constraint. Không tự ý chạy migrate.
        $this->requireSchemaReady();
    }

    /**
     * Yêu cầu schema_migrations có wave 1. Nếu không, mark test fail với
     * thông báo rõ — KHÔNG tự ý chạy bin/migrate.php up để tránh tác động
     * lên DB đang có dữ liệu (theo lệnh người dùng).
     */
    private function requireSchemaReady(): void
    {
        $row = $this->fetchOne(
            "SELECT version, applied_at FROM schema_migrations WHERE version = ?",
            [self::WAVE1_VERSION]
        );
        if ($row === null) {
            $this->fail(
                'Schema chưa migrate đợt 1. Cần chạy `php bin/migrate.php up` '
                . "trên CINEMA_DB_NAME=cinema_booking_test trước khi chạy test này. "
                . "(Test KHÔNG tự chạy migrate để tránh tác động DB đang có dữ liệu.)"
            );
        }
    }

    // ================== 1. Show tables = tập con của đợt 1 ==================
    // Sau khi áp đợt 2, SHOW TABLES trên cinema_booking_test = 15 bảng
    // (14 nghiệp vụ + 1 schema_migrations). Wave1Test KHÔNG assert đếm đúng
    // 12 nữa — chỉ verify 11 bảng nghiệp vụ đợt 1 vẫn tồn tại trong schema
    // và schema_migrations metadata vẫn còn. Đợt 2 có test riêng đếm 15.
    public function testWave1TablesAreSubsetOfCurrentSchema(): void
    {
        $rows = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $actual = array_map(static fn($r) => $r[0], $rows);
        sort($actual);

        // 11 bảng nghiệp vụ đợt 1 phải có mặt (là tập con).
        foreach (self::WAVE1_TABLES as $t) {
            $this->assertContains(
                $t,
                $actual,
                "Bảng đợt 1 '{$t}' phải còn trong schema (migrator không được xóa)"
            );
        }
        // schema_migrations metadata phải còn.
        $this->assertContains(
            'schema_migrations',
            $actual,
            'Bảng metadata schema_migrations phải còn (migrator giữ metadata theo pattern đợt 1)'
        );
        // Sau đợt 2, tổng = 15. Test đếm 15 thuộc Wave2Test.
        $this->assertGreaterThanOrEqual(
            12,
            count($actual),
            'Sau đợt 1+2 phải có ≥ 12 bảng vật lý. Actual: ' . count($actual)
        );
    }

    // ================== 2. schema_migrations metadata ==================

    public function testSchemaMigrationsHasWave1VersionWithAppliedAtAndChecksum(): void
    {
        $row = $this->fetchOne(
            "SELECT version, applied_at, LENGTH(checksum) AS cs_len
             FROM schema_migrations WHERE version = ?",
            [self::WAVE1_VERSION]
        );
        $this->assertNotNull($row, 'schema_migrations phải có version đợt 1');
        $this->assertSame(self::WAVE1_VERSION, $row['version']);
        $this->assertNotNull($row['applied_at'], 'applied_at không được NULL');
        $this->assertSame(64, (int) $row['cs_len'], 'checksum phải là SHA-256 hex (64 ký tự)');
    }

    // ================== 3. Idempotent up ==================

    public function testBinMigrateUpIsIdempotentOnAlreadyAppliedVersion(): void
    {
        // Gọi bin/migrate.php up qua subprocess — phải là no-op vì version
        // đã áp dụng (không in "[up] applied ..."). Đây là phần "chạy up
        // lại idempotent" của tiêu chí 3.1.4 — phần KHÔNG phá dữ liệu.
        $env = $this->buildMigrateEnv();
        $proc = $this->runMigrate(['up'], $env);
        $this->assertSame(0, $proc['exit'], 'bin/migrate.php up phải thoát 0');
        // Không được in ra "[up] applied <version>" cho version đã apply.
        $this->assertStringNotContainsString(
            '[up]   applied ' . self::WAVE1_VERSION,
            $proc['stdout'],
            'Phiên bản đã apply không được apply lại'
        );
        // Phải in thông báo "done" và "Total: 1 file(s); 1 applied." ở status.
        // (Idempotent up chỉ skip; status hiện không in ở chế độ up. Đó là OK.)
    }

    // ================== 4. FK constraints (6 cases) ==================

    /**
     * @return iterable<string, array{string, array<int, scalar>}>
     */
    public static function fkViolationProvider(): iterable
    {
        // (description, sql, params). Mỗi case vi phạm FK cụ thể.
        yield 'user_roles.user_id không tồn tại' => [
            'INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)',
            [999999999, 1],
        ];
        yield 'user_roles.role_id không tồn tại' => [
            'INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)',
            [1, 999999999],
        ];
        yield 'seats.room_id không tồn tại' => [
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index) '
            . 'VALUES (?, 1, ?, ?, ?, ?)',
            // room_id=999999999 → FK check fires first.
            [999999999, 'w1fkr1', 'Z', 1, 1],
        ];
        yield 'seats.seat_type_id không tồn tại' => [
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index) '
            . 'VALUES (?, ?, ?, ?, ?, ?)',
            // room_id=1 hợp lệ, seat_type_id=999999999 → FK check trên
            // seat_type_id fires; dùng row/col lớn để không đụng dữ liệu
            // fixture (R1 max 8×10, R2 max 6×8).
            [1, 999999999, 'w1fks1', 'Z', 200, 200],
        ];
        yield 'movie_genres.movie_id không tồn tại' => [
            'INSERT INTO movie_genres (movie_id, genre_id) VALUES (?, ?)',
            [999999999, 1],
        ];
        yield 'movie_genres.genre_id không tồn tại' => [
            'INSERT INTO movie_genres (movie_id, genre_id) VALUES (?, ?)',
            [1, 999999999],
        ];
    }

    /**
     * @dataProvider fkViolationProvider
     * @param array<int, scalar> $params
     */
    public function testForeignKeyConstraintBlocksInvalidInsert(
        string $sql,
        array $params
    ): void {
        $this->pdo->beginTransaction();
        try {
            $thrown = null;
            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($params);
            } catch (PDOException $e) {
                $thrown = $e;
            }
            $this->assertNotNull(
                $thrown,
                'FK vi phạm phải ném PDOException (không được insert ngầm)'
            );
            // MySQL FK violation: SQLSTATE 23000, driver code 1452
            // (Cannot add or update a child row: a foreign key constraint fails).
            $this->assertSame(
                '23000',
                $thrown->getCode(),
                'SQLSTATE phải là 23000 (integrity constraint violation); actual='
                . $thrown->getCode()
            );
            $this->assertStringContainsString(
                '1452',
                $thrown->getMessage(),
                'Driver code 1452 (FK fails) phải có trong message; actual='
                . $thrown->getMessage()
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ================== 5. UNIQUE constraints (11 cases) ==================

    /**
     * Mỗi case: (table, firstSql, dupSql). Insert row hợp lệ trước, rồi
     * insert trùng → expect duplicate-key error.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function uniqueViolationProvider(): iterable
    {
        // roles: UQ(code)
        yield 'roles.code trùng' => [
            'roles',
            "INSERT INTO roles (code, name) VALUES ('w1test-role-uq-1', 'Test role UQ1')",
            "INSERT INTO roles (code, name) VALUES ('w1test-role-uq-1', 'Test role UQ1 dup')",
        ];
        // cinemas: UQ(code)
        yield 'cinemas.code trùng' => [
            'cinemas',
            "INSERT INTO cinemas (code, name, address) VALUES ('w1test-cin-uq-1', 'UQ Cinema', 'Addr 1')",
            "INSERT INTO cinemas (code, name, address) VALUES ('w1test-cin-uq-1', 'Dup', 'Addr 2')",
        ];
        // seat_types: UQ(code)
        yield 'seat_types.code trùng' => [
            'seat_types',
            "INSERT INTO seat_types (code, name) VALUES ('w1test-st-uq-1', 'UQ ST')",
            "INSERT INTO seat_types (code, name) VALUES ('w1test-st-uq-1', 'Dup')",
        ];
        // users: UQ(email) — cần password_hash/full_name vì NOT NULL
        yield 'users.email trùng' => [
            'users',
            "INSERT INTO users (email, password_hash, full_name) "
            . "VALUES ('w1test-uq-1@example.com', 'x', 'UQ User')",
            "INSERT INTO users (email, password_hash, full_name) "
            . "VALUES ('w1test-uq-1@example.com', 'y', 'Dup')",
        ];
        // rooms: UQ(cinema_id, code) — cần cinema_id có sẵn
        yield 'rooms(cinema_id, code) trùng' => [
            'rooms',
            "INSERT INTO rooms (cinema_id, code, name, row_count, col_count) "
            . "VALUES (1, 'w1test-room-uq-1', 'UQ Room', 1, 1)",
            "INSERT INTO rooms (cinema_id, code, name, row_count, col_count) "
            . "VALUES (1, 'w1test-room-uq-1', 'Dup', 1, 1)",
        ];
        // seats UQ(room_id, code) — cần room có sẵn + seat_type có sẵn
        yield 'seats(room_id, code) trùng' => [
            'seats',
            "INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index) "
            . "VALUES (1, 1, 'w1scA99_1', 'A', 99, 1)",
            "INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index) "
            . "VALUES (1, 1, 'w1scA99_1', 'B', 99, 2)",
        ];
        // seats UQ(room_id, row_index, col_index)
        yield 'seats(room_id, row_index, col_index) trùng' => [
            'seats',
            "INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index) "
            . "VALUES (1, 1, 'w1scA98a', 'A', 98, 1)",
            "INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index) "
            . "VALUES (1, 1, 'w1scA98b', 'A', 98, 1)",
        ];
        // movies UQ(slug) — dùng slug cố định, tmdb_id NULL cả 2 → 2 row
        // khác slug khác nhau sẽ không vi phạm; trùng slug → UQ slug.
        yield 'movies.slug trùng' => [
            'movies',
            "INSERT INTO movies (tmdb_id, slug, title, duration_minutes, status) "
            . "VALUES (NULL, 'w1test-movie-uq-1', 'UQ Movie 1', 90, 'published')",
            "INSERT INTO movies (tmdb_id, slug, title, duration_minutes, status) "
            . "VALUES (NULL, 'w1test-movie-uq-1', 'Dup', 90, 'published')",
        ];
        // movies UQ(tmdb_id) — dùng tmdb_id khác NULL để UQ phát huy.
        yield 'movies.tmdb_id (non-null) trùng' => [
            'movies',
            "INSERT INTO movies (tmdb_id, slug, title, duration_minutes, status) "
            . "VALUES (990001, 'w1test-movie-uq-2a', 'UQ Movie 2a', 90, 'published')",
            "INSERT INTO movies (tmdb_id, slug, title, duration_minutes, status) "
            . "VALUES (990001, 'w1test-movie-uq-2b', 'UQ Movie 2b', 90, 'published')",
        ];
        // genres UQ(tmdb_id) — dùng tmdb_id khác NULL.
        yield 'genres.tmdb_id (non-null) trùng' => [
            'genres',
            "INSERT INTO genres (tmdb_id, name) VALUES (990002, 'w1test-genre-uq-1')",
            "INSERT INTO genres (tmdb_id, name) VALUES (990002, 'w1test-genre-uq-1-dup')",
        ];
        // user_sessions UQ(sid_hash) — sid_hash BINARY(32) cần 32 bytes.
        // MySQL BINARY(32) lưu 32 byte; dùng UNHEX(64 hex chars).
        yield 'user_sessions.sid_hash trùng' => [
            'user_sessions',
            "INSERT INTO user_sessions (sid_hash, expires_at) "
            . "VALUES (UNHEX('0000000000000000000000000000000000000000000000000000000000000099'), "
            . "UTC_TIMESTAMP(6) + INTERVAL 1 HOUR)",
            "INSERT INTO user_sessions (sid_hash, expires_at) "
            . "VALUES (UNHEX('0000000000000000000000000000000000000000000000000000000000000099'), "
            . "UTC_TIMESTAMP(6) + INTERVAL 2 HOUR)",
        ];
    }

    /**
     * @dataProvider uniqueViolationProvider
     */
    public function testUniqueConstraintBlocksDuplicateInsert(
        string $table,
        string $firstSql,
        string $dupSql
    ): void {
        $this->pdo->beginTransaction();
        try {
            // Insert lần 1 phải OK.
            $this->pdo->exec($firstSql);

            // Insert lần 2 trùng phải ném PDOException.
            $thrown = null;
            try {
                $this->pdo->exec($dupSql);
            } catch (PDOException $e) {
                $thrown = $e;
            }
            $this->assertNotNull(
                $thrown,
                "UQ vi phạm trên bảng {$table} phải ném PDOException"
            );
            // MySQL UQ violation: SQLSTATE 23000, driver code 1062
            // (Duplicate entry '...' for key ...).
            $this->assertSame(
                '23000',
                $thrown->getCode(),
                "SQLSTATE phải là 23000 trên bảng {$table}; actual=" . $thrown->getCode()
            );
            $this->assertStringContainsString(
                '1062',
                $thrown->getMessage(),
                "Driver code 1062 (Duplicate entry) phải có trên bảng {$table}; actual="
                . $thrown->getMessage()
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ================== 6. CHECK constraints (5 cases) ==================

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function checkViolationProvider(): iterable
    {
        yield 'ck_users_status allowlist' => [
            "INSERT INTO users (email, password_hash, full_name, status) "
            . "VALUES ('w1test-ck-1@example.com', 'x', 'CK User', 'banned')",
            "status 'banned' không thuộc ('active','locked')",
        ];
        yield 'ck_rooms_dims > 0' => [
            "INSERT INTO rooms (cinema_id, code, name, row_count, col_count) "
            . "VALUES (1, 'w1test-room-ck-1', 'CK Room', 0, 5)",
            "row_count > 0 AND col_count > 0",
        ];
        yield 'ck_movies_duration > 0' => [
            "INSERT INTO movies (tmdb_id, slug, title, duration_minutes, status) "
            . "VALUES (NULL, 'w1test-movie-ck-1', 'CK Movie', 0, 'published')",
            "duration_minutes > 0",
        ];
        yield 'ck_movies_status allowlist' => [
            "INSERT INTO movies (tmdb_id, slug, title, duration_minutes, status) "
            . "VALUES (NULL, 'w1test-movie-ck-2', 'CK Movie 2', 90, 'unknown_status')",
            "status IN ('draft','published','archived')",
        ];
        yield 'ck_seats_coords > 0' => [
            "INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index) "
            . "VALUES (1, 1, 'w1test-seat-ck-1', 'A', 0, 1)",
            "row_index > 0 AND col_index > 0",
        ];
    }

    /**
     * @dataProvider checkViolationProvider
     */
    public function testCheckConstraintBlocksInvalidValue(string $sql, string $reason): void
    {
        $this->pdo->beginTransaction();
        try {
            $thrown = null;
            try {
                $this->pdo->exec($sql);
            } catch (PDOException $e) {
                $thrown = $e;
            }
            $this->assertNotNull(
                $thrown,
                "CHECK vi phạm phải ném PDOException ({$reason})"
            );
            // MySQL CHECK violation: SQLSTATE HY000, error 3819
            // (Check constraint is violated).
            $this->assertSame(
                'HY000',
                $thrown->getCode(),
                "SQLSTATE phải là HY000 (CHECK violation) — {$reason}; actual="
                . $thrown->getCode()
            );
            $this->assertStringContainsString(
                '3819',
                $thrown->getMessage(),
                "Error 3819 (Check constraint violated) phải có — {$reason}; actual="
                . $thrown->getMessage()
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ================== 7. Positive tests (3 cases) ==================

    public function testPositiveInsertRole(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO roles (code, name) VALUES ('w1test-pos-role', 'Pos Role')"
            );
            $row = $this->fetchOne(
                "SELECT code, name FROM roles WHERE code = 'w1test-pos-role'"
            );
            $this->assertNotNull($row, 'Insert role thành công phải truy vấn lại được');
            $this->assertSame('Pos Role', $row['name']);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testPositiveInsertCinemaRoomSeat(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO cinemas (code, name, address) VALUES "
                . "('w1test-pos-cin', 'Pos Cinema', 'Addr')"
            );
            $cinemaId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO rooms (cinema_id, code, name, row_count, col_count) "
                . "VALUES ({$cinemaId}, 'w1test-pos-room', 'Pos Room', 2, 3)"
            );
            $roomId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index) "
                . "VALUES ({$roomId}, 1, 'w1ps11', 'A', 1, 1)"
            );
            $seatId = (int) $this->pdo->lastInsertId();
            $this->assertGreaterThan(0, $seatId, 'Seat insert thành công trả id > 0');
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testPositiveInsertUserAndUserRoles(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                "INSERT INTO users (email, password_hash, full_name) VALUES "
                . "('w1test-pos-user@example.com', 'x', 'Pos User')"
            );
            $userId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec(
                "INSERT INTO user_roles (user_id, role_id) VALUES "
                . "({$userId}, (SELECT id FROM roles WHERE code='customer'))"
            );
            $row = $this->fetchOne(
                "SELECT u.email, r.code AS role_code FROM users u "
                . "JOIN user_roles ur ON ur.user_id = u.id "
                . "JOIN roles r ON r.id = ur.role_id "
                . "WHERE u.id = ?",
                [$userId]
            );
            $this->assertNotNull($row, 'user + user_roles insert thành công');
            $this->assertSame('customer', $row['role_code']);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ================== 8. Down + up cycle ==================

    /**
     * Yêu cầu tiêu chí 3.1.4: "down xoá sạch; chạy up lại idempotent".
     * Trên `cinema_booking_test` hiện có dữ liệu seed (3 roles, 1 cinema,
     * 2 rooms, 126 seats, 3 fixture movies, 3 fixture genres, 4 fixture
     * movie_genres, 6 genres + 8 movie_genres tính cả pre-existing).
     * Chạy down sẽ xoá hết bảng nghiệp vụ, mất dữ liệu đó. Không thể
     * tự phá DB đang có dữ liệu để chạy test này (lệnh người dùng).
     *
     * Cách cô lập khi cần: tạo database rỗng `cinema_booking_w1test` qua
     * root, grant quyền cho cinema_app trên DB đó, chạy migrate + seed
     * cycle trong đó. Hiện tại chưa có test DB phụ này.
     */
    public function testDownAndUpCycleRequiresEmptyDatabase(): void
    {
        $this->markTestSkipped(
            'Cần database rỗng để xác minh down + up cycle mà không phá dữ '
            . 'liệu. cinema_booking_test hiện có seed data. Cách cô lập: '
            . 'tạo cinema_booking_w1test rỗng qua root, grant cinema_app, '
            . 'chạy bin/migrate.php up + bin/seed.php seed + bin/migrate.php '
            . 'down + bin/migrate.php up lại. CHƯA kiểm chứng tự động; cần '
            . 'người dùng chốt phương án trước khi tạo DB phụ.'
        );
    }

    // ================== helpers ==================

    /**
     * @param array<int, scalar>|array<string, scalar> $params
     * @return array<string, mixed>|null
     */
    private function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * @return array<string, string>
     */
    private function buildMigrateEnv(): array
    {
        $env = [
            'CINEMA_APP_ENV'  => 'test',
            'CINEMA_DB_NAME'  => 'cinema_booking_test',
            'CINEMA_DB_USER'  => getenv('CINEMA_DB_USER') ?: 'cinema_app',
            'CINEMA_DB_PASSWORD' => getenv('CINEMA_DB_PASSWORD') ?: '',
            'CINEMA_DB_HOST'  => getenv('CINEMA_DB_HOST') ?: 'db',
            'CINEMA_DB_PORT'  => getenv('CINEMA_DB_PORT') ?: '3306',
            'PATH'            => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        ];
        return $env;
    }

    /**
     * @param array<int, string> $argv
     * @param array<string, string> $env
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runMigrate(array $argv, array $env): array
    {
        $script = '/var/www/html/bin/migrate.php';
        $cmd = 'php ' . escapeshellarg($script) . ' ' . implode(' ', array_map('escapeshellarg', $argv));
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, '/var/www/html', $env);
        $this->assertNotFalse($proc, 'proc_open phải khởi tạo được');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
