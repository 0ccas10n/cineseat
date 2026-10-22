<?php

declare(strict_types=1);

/**
 * database/seeds/dev/seed_runner.php — chạy fixture đợt 1 trong transaction.
 *
 * Phạm vi đợt 1 (theo kế hoạch 2026-10-18-wave1-seed.md, mục phạm vi):
 *   3 roles (admin / staff / customer).
 *   1 cinema (code = FIXTURE-CINEMA), 2 rooms (R1 = 80 ghế, R2 = 46 ghế, tổng 126).
 *   2 seat_types (standard, vip). Cả hai loại đều xuất hiện trong seats.
 *   1 ghế ở R2 có is_active=0 (dùng seat_type standard — KHÔNG tạo seat_type
 *   riêng cho "blocked"; UQ seats cho phép cùng code `R2-...` chỉ khác
 *   is_active).
 *   3 fixture movies (slug fixture-*) + 3 genres (tmdb_id 99001-99003) +
 *   liên kết movie_genres.
 *   KHÔNG seed users / user_roles / user_sessions / password.
 *
 * Thiết kế:
 * - 1 transaction duy nhất bao bọc tất cả INSERT; lỗi bất kỳ → ROLLBACK.
 * - Idempotency: mỗi INSERT dùng `INSERT ... SELECT ... WHERE NOT EXISTS`
 *   trên khóa UQ thực tế của bảng (vd roles.code, rooms(cinema_id,code),
 *   seats(room_id,row_index,col_index), movies.slug, genres.tmdb_id).
 *   Không dùng INSERT IGNORE (khó debug). Không swallow exception.
 * - Chỉ chèn các dòng CHƯA có. Số bản ghi tăng đúng 1 lần khi chạy lần
 *   đầu, không tăng khi chạy lại.
 *
 * Hàm exposed:
 *   CinemaBooking\Seed\run(PDO $pdo, string $dbName, string $appEnv): int
 *   Trả về 0 khi thành công, 1 khi có lỗi (sau khi đã rollback).
 */

namespace CinemaBooking\Seed;

use PDO;
use PDOException;

const FIXTURE_CINEMA_CODE = 'FIXTURE-CINEMA';

// DB cấm (copy cùng guardrail trong bin/seed.php để runner đứng độc lập
// cũng có thể bảo vệ khi gọi trực tiếp từ test/CLI khác).
const SEED_FORBIDDEN_DATABASES_RUNNER = [
    'cinema_booking',
    'mysql',
    'information_schema',
    'performance_schema',
    'sys',
];

const FIXTURE_ROOM_CODES = [
    ['code' => 'R1', 'name' => 'Phòng 1', 'row_count' => 8, 'col_count' => 10],   // 80
    ['code' => 'R2', 'name' => 'Phòng 2', 'row_count' => 6, 'col_count' => 8],    // 48 max
];

/**
 * Áp dụng guardrail giống bin/seed.php NHƯNG dùng exception thay vì exit(),
 * để có thể gọi từ test bắt được. Trả về [pdo, dbName] nếu pass.
 *
 * @throws \RuntimeException khi vi phạm
 */
function assertSeedEnv(string $appEnv, string $dbName, PDO $pdo): void
{
    if (!in_array($appEnv, ['dev', 'test'], true)) {
        throw new \RuntimeException(
            "CINEMA_APP_ENV must be 'dev' or 'test'; got '" . $appEnv . "'."
        );
    }
    if ($dbName === '') {
        throw new \RuntimeException('CINEMA_DB_NAME is empty.');
    }
    if (in_array($dbName, SEED_FORBIDDEN_DATABASES_RUNNER, true)) {
        throw new \RuntimeException(
            "Refusing to seed against forbidden database: {$dbName}."
        );
    }
    $actualDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($actualDb !== 'cinema_booking_test') {
        throw new \RuntimeException(
            "Actual database on connection is '{$actualDb}', "
            . "expected 'cinema_booking_test'."
        );
    }
}

/**
 * Chạy fixture đợt 1 trong transaction. Trả về 0 nếu thành công, 1 nếu lỗi.
 * Hàm này ĐƯỢC gọi trực tiếp từ test (xem Wave1SeedTest::runSeed).
 *
 * Guardrail (theo lệnh người dùng phiên 9 rà soát):
 *   - ENV check CINEMA_APP_ENV ∈ {dev, test} trước khi mở transaction.
 *   - SELECT DATABASE() trên CHÍNH $pdo sẽ ghi == 'cinema_booking_test'
 *     trước khi mở transaction.
 *   - DB trong FORBIDDEN_DATABASES → từ chối.
 *   - Vi phạm → ném RuntimeException; caller (CLI hay test) tự quyết định
 *     exit code hay assert.
 */
function run(PDO $pdo, string $dbName, string $appEnv): int
{
    // Guardrail chạy TRƯỚC transaction, trên chính $pdo sẽ ghi.
    try {
        assertSeedEnv($appEnv, $dbName, $pdo);
    } catch (\RuntimeException $e) {
        fwrite(STDERR, "[seed] " . $e->getMessage() . "\n");
        return 1;
    }

    try {
        $pdo->beginTransaction();

        seedRoles($pdo);
        $cinemaId = seedCinema($pdo);
        seedSeatTypes($pdo);
        $room1Id = seedRoom($pdo, $cinemaId, 'R1', 'Phòng 1', 8, 10);
        $room2Id = seedRoom($pdo, $cinemaId, 'R2', 'Phòng 2', 6, 8);
        seedSeatsR1($pdo, $room1Id);   // 80 ghế standard
        seedSeatsR2($pdo, $room2Id);   // 46 ghế, 1 bị is_active=0
        [$movieIds, $genreIds] = seedMoviesAndGenres($pdo);
        seedMovieGenres($pdo, $movieIds, $genreIds);

        $pdo->commit();
        fwrite(STDOUT, "[seed] done. db={$dbName} env={$appEnv}\n");
        return 0;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "[seed] failed: " . $e->getMessage() . "\n");
        return 1;
    }
}

function seedRoles(PDO $pdo): void
{
    $roles = [
        ['code' => 'admin',    'name' => 'Quản trị viên'],
        ['code' => 'staff',    'name' => 'Nhân viên rạp'],
        ['code' => 'customer', 'name' => 'Khách hàng'],
    ];
    $sql = "INSERT INTO roles (code, name, created_at, updated_at)
            SELECT :code, :name, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM roles WHERE code = :code_check)";
    $stmt = $pdo->prepare($sql);
    foreach ($roles as $r) {
        $stmt->execute([
            ':code' => $r['code'],
            ':name' => $r['name'],
            ':code_check' => $r['code'],
        ]);
    }
}

function seedCinema(PDO $pdo): int
{
    $sql = "INSERT INTO cinemas (code, name, address, timezone, is_active, created_at, updated_at)
            SELECT :code, :name, :address, :timezone, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM cinemas WHERE code = :code_check)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':code' => FIXTURE_CINEMA_CODE,
        ':name' => 'Rạp chiếu phim Mẫu',
        ':address' => 'Số 1 Đường Mẫu, Phường Mẫu, TP. Hồ Chí Minh',
        ':timezone' => 'Asia/Ho_Chi_Minh',
        ':code_check' => FIXTURE_CINEMA_CODE,
    ]);
    // Lấy id vừa insert (hoặc id có sẵn nếu đã tồn tại).
    $id = (int) $pdo->query("SELECT id FROM cinemas WHERE code = " . $pdo->quote(FIXTURE_CINEMA_CODE))
        ->fetchColumn();
    return $id;
}

function seedSeatTypes(PDO $pdo): void
{
    $types = [
        ['code' => 'standard', 'name' => 'Ghế thường'],
        ['code' => 'vip',      'name' => 'Ghế VIP'],
    ];
    $sql = "INSERT INTO seat_types (code, name, is_active, created_at, updated_at)
            SELECT :code, :name, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM seat_types WHERE code = :code_check)";
    $stmt = $pdo->prepare($sql);
    foreach ($types as $t) {
        $stmt->execute([':code' => $t['code'], ':name' => $t['name'], ':code_check' => $t['code']]);
    }
}

/**
 * Chèn 1 room. Trả về id.
 */
function seedRoom(PDO $pdo, int $cinemaId, string $code, string $name, int $rowCount, int $colCount): int
{
    $sql = "INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active, created_at, updated_at)
            SELECT :cinema_id, :code, :name, :row_count, :col_count, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM rooms WHERE cinema_id = :cinema_id_check AND code = :code_check)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':cinema_id' => $cinemaId,
        ':code' => $code,
        ':name' => $name,
        ':row_count' => $rowCount,
        ':col_count' => $colCount,
        ':cinema_id_check' => $cinemaId,
        ':code_check' => $code,
    ]);
    $id = (int) $pdo->query("SELECT id FROM rooms WHERE cinema_id = " . (int) $cinemaId
        . " AND code = " . $pdo->quote($code))->fetchColumn();
    return $id;
}

function seedSeatsR1(PDO $pdo, int $roomId): void
{
    // R1: 8 rows × 10 cols = 80 ghế, tất cả standard, tất cả active.
    $standardId = (int) $pdo->query("SELECT id FROM seat_types WHERE code = 'standard'")->fetchColumn();
    $sql = "INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active, created_at, updated_at)
            SELECT :room_id, :seat_type_id, :code, :row_label, :row_index, :col_index, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (
                SELECT 1 FROM seats
                WHERE room_id = :room_id_check AND row_index = :row_index_check AND col_index = :col_index_check
            )";
    $stmt = $pdo->prepare($sql);

    for ($r = 1; $r <= 8; $r++) {
        $rowLabel = chr(ord('A') + $r - 1);  // A..H
        for ($c = 1; $c <= 10; $c++) {
            $code = sprintf('R1-%d-%d', $r, $c);
            $stmt->execute([
                ':room_id' => $roomId,
                ':seat_type_id' => $standardId,
                ':code' => $code,
                ':row_label' => $rowLabel,
                ':row_index' => $r,
                ':col_index' => $c,
                ':room_id_check' => $roomId,
                ':row_index_check' => $r,
                ':col_index_check' => $c,
            ]);
        }
    }
}

function seedSeatsR2(PDO $pdo, int $roomId): void
{
    // R2: rows 1-5 = 8 cols (40), row 6 = 6 cols (6) → 46 ghế TỔNG.
    // Trong 46, đúng 1 ghế có is_active=0 ("blocked" — vẫn dùng seat_type
    // standard, KHÔNG có seat_type riêng). 1 ghế hàng 5 cột 8 là VIP.
    // Active: 45, Inactive: 1, Tổng: 46.
    $standardId = (int) $pdo->query("SELECT id FROM seat_types WHERE code = 'standard'")->fetchColumn();
    $vipId      = (int) $pdo->query("SELECT id FROM seat_types WHERE code = 'vip'")->fetchColumn();

    $sql = "INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active, created_at, updated_at)
            SELECT :room_id, :seat_type_id, :code, :row_label, :row_index, :col_index, :is_active, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (
                SELECT 1 FROM seats
                WHERE room_id = :room_id_check AND row_index = :row_index_check AND col_index = :col_index_check
            )";
    $stmt = $pdo->prepare($sql);

    for ($r = 1; $r <= 6; $r++) {
        $rowLabel = chr(ord('A') + $r - 1);
        // Row 6 chỉ có 6 cột.
        $maxCol = ($r === 6) ? 6 : 8;
        for ($c = 1; $c <= $maxCol; $c++) {
            $code = sprintf('R2-%d-%d', $r, $c);
            $isActive = 1;
            $seatType = $standardId;
            if ($r === 6 && $c === 3) {
                $isActive = 0; // 1 ghế "blocked" trong R2 (hàng F, cột 3)
            } elseif ($r === 5 && $c === 8) {
                $seatType = $vipId; // 1 ghế VIP trong R2 (hàng E, cột 8)
            }
            $stmt->execute([
                ':room_id' => $roomId,
                ':seat_type_id' => $seatType,
                ':code' => $code,
                ':row_label' => $rowLabel,
                ':row_index' => $r,
                ':col_index' => $c,
                ':is_active' => $isActive,
                ':room_id_check' => $roomId,
                ':row_index_check' => $r,
                ':col_index_check' => $c,
            ]);
        }
    }
}

/**
 * @return array{0: array<int, int>, 1: array<int, int>} [movieIds, genreIds]
 */
function seedMoviesAndGenres(PDO $pdo): array
{
    return seedMoviesAndGenresForFixtures(
        $pdo,
        [
            // Cả 3 fixture đều published (theo lệnh người dùng phiên 9 chốt).
            // tmdb_id = NULL: TMDB import thuộc giai đoạn 6. Idempotency ổn
            // định nhờ UQ movies.slug (đã có sẵn trong schema), KHÔNG phụ
            // thuộc tmdb_id nullable.
            ['slug' => 'fixture-loc-phuong-2026',   'title' => 'Lốc Phương 2026',
             'tmdb_id' => null, 'duration' => 120, 'status' => 'published'],
            ['slug' => 'fixture-ve-sau-cuoc-chien', 'title' => 'Về Sau Cuộc Chiến',
             'tmdb_id' => null, 'duration' => 110, 'status' => 'published'],
            ['slug' => 'fixture-mat-vuong-hau',     'title' => 'Mật Vương Hầu',
             'tmdb_id' => null, 'duration' => 95,  'status' => 'published'],
        ],
        [
            // tmdb_id = NULL: schema không có UQ name, dùng name làm khoá ổn
            // định cho idempotency (kiểm tra app-level, KHÔNG qua UNIQUE index).
            // Tên đặt theo namespace 'fixture-genre-*' để dễ nhận diện fixture.
            ['tmdb_id' => null, 'name' => 'fixture-genre-action'],
            ['tmdb_id' => null, 'name' => 'fixture-genre-drama'],
            ['tmdb_id' => null, 'name' => 'fixture-genre-history'],
        ]
    );
}

/**
 * Phiên bản tham số hoá của seedMoviesAndGenres — nhận fixture từ caller
 * thay vì dùng mảng cứng. Dùng cho test truyền fixture riêng (vd slug
 * `w1pub-*`) mà vẫn chạy ĐÚNG code path INSERT/SELECT/WHERE NOT EXISTS
 * của production. KHÔNG sao chép SQL vào helper ngoài.
 *
 * @param array<int, array{slug:string,title:string,tmdb_id:?int,duration:int,status:string}> $movies
 * @param array<int, array{tmdb_id:?int,name:string}> $genres
 * @return array{0: array<int, int>, 1: array<int, int>}
 */
function seedMoviesAndGenresForFixtures(PDO $pdo, array $movies, array $genres): array
{
    $sqlMovie = "INSERT INTO movies (tmdb_id, slug, title, duration_minutes, status, created_at, updated_at)
                 SELECT :tmdb_id, :slug, :title, :duration, :status, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
                 FROM DUAL
                 WHERE NOT EXISTS (SELECT 1 FROM movies WHERE slug = :slug_check)";
    $stmtMovie = $pdo->prepare($sqlMovie);
    foreach ($movies as $m) {
        $stmtMovie->execute([
            ':tmdb_id' => $m['tmdb_id'],
            ':slug' => $m['slug'],
            ':title' => $m['title'],
            ':duration' => $m['duration'],
            ':status' => $m['status'],
            ':slug_check' => $m['slug'],
        ]);
    }

    $sqlGenre = "INSERT INTO genres (tmdb_id, name, created_at, updated_at)
                 SELECT :tmdb_id, :name, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
                 FROM DUAL
                 WHERE NOT EXISTS (SELECT 1 FROM genres WHERE name = :name_check)";
    $stmtGenre = $pdo->prepare($sqlGenre);
    foreach ($genres as $g) {
        $stmtGenre->execute([
            ':tmdb_id' => $g['tmdb_id'],
            ':name' => $g['name'],
            ':name_check' => $g['name'],
        ]);
    }

    $movieIds = [];
    foreach ($movies as $m) {
        $movieIds[] = (int) $pdo->query("SELECT id FROM movies WHERE slug = " . $pdo->quote($m['slug']))
            ->fetchColumn();
    }
    $genreIds = [];
    foreach ($genres as $g) {
        $genreIds[] = (int) $pdo->query("SELECT id FROM genres WHERE name = " . $pdo->quote($g['name']))
            ->fetchColumn();
    }

    return [$movieIds, $genreIds];
}

/**
 * Liên kết mỗi phim với ≥1 thể loại. Dùng UQ movie_genres PK (movie_id, genre_id).
 */
function seedMovieGenres(PDO $pdo, array $movieIds, array $genreIds): void
{
    $links = [
        [$movieIds[0], $genreIds[0]], // Lốc Phương - Hành động
        [$movieIds[1], $genreIds[1]], // Về Sau Cuộc Chiến - Tâm lý
        [$movieIds[1], $genreIds[2]], // Về Sau Cuộc Chiến - Lịch sử
        [$movieIds[2], $genreIds[1]], // Mật Vương Hầu - Tâm lý
    ];
    $sql = "INSERT INTO movie_genres (movie_id, genre_id, created_at)
            SELECT :movie_id, :genre_id, UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM movie_genres WHERE movie_id = :m_check AND genre_id = :g_check)";
    $stmt = $pdo->prepare($sql);
    foreach ($links as [$mid, $gid]) {
        $stmt->execute([
            ':movie_id' => $mid,
            ':genre_id' => $gid,
            ':m_check' => $mid,
            ':g_check' => $gid,
        ]);
    }
}

// ================================================================
// Đợt 2 — Scheduling + Inventory fixture (TASKS.md 3.2.2)
// ================================================================
//
// Phạm vi (theo docs/plans/2026-10-18-wave2-scheduling-inventory.md):
//   - 4 showtime mẫu: 1 sắp chiếu, 1 qua 00:00, 1 cancelled, 1 closed
//     (đúng yêu cầu seed đợt 2 trong TASKS.md 3.2.2).
//   - 1 price_rule fixture (mỗi seat_type × cinema × format '2D' với
//     price_vnd rõ ràng từ schema).
//   - showtime_seats: chỉ chèn cho 2 showtime 'open' (mỗi showtime 1-2
//     ghế đầu tiên trong room tương ứng). KHÔNG seed cho suất
//     cancelled/closed vì không bán vé.
//
// Nguyên tắc (phiên 11 chốt):
//   - Idempotency: dùng INSERT ... SELECT ... FROM DUAL WHERE NOT EXISTS
//     trên khoá UQ ổn định (showtimes(movie_id, room_id, starts_at),
//     price_rules(cinema_id, seat_type_id, format, valid_from),
//     showtime_seats PK (showtime_id, seat_id)).
//   - KHÔNG tự phát minh quy tắc chọn giá production — chỉ gán giá
//     fixture rõ ràng theo schema cho từng seat_type:
//       + standard = 75 000 VND
//       + vip      = 120 000 VND
//   - KHÔNG seed booking/hold (thuộc đợt 3, bảng seat_holds/bookings
//     chưa tồn tại).
//   - KHÔNG triển khai ShowtimePublisher / PriceRuleService / CLI mới.
//     runWave2() chỉ là hàm trong seed_runner.php, KHÔNG gắn vào
//     bin/seed.php (theo lệnh người dùng phiên 11 chốt).

/**
 * Fixture giá đợt 2 (VND). Đặt ở scope file để Wave2SeedTest đọc được.
 * KHÔNG dùng làm production pricing — chỉ là giá trị mẫu để test.
 */
const WAVE2_FIXTURE_PRICE_VND = [
    'standard' => 75000,
    'vip'      => 120000,
];

/**
 * Chạy fixture đợt 2 trong transaction. Trả về 0 nếu thành công, 1 nếu lỗi.
 * Hàm này ĐƯỢC gọi trực tiếp từ test (xem Wave2SeedTest::runSeedWave2).
 * KHÔNG gắn vào bin/seed.php CLI.
 *
 * @throws \RuntimeException khi guardrail vi phạm (do assertSeedEnv).
 */
function runWave2(PDO $pdo, string $dbName, string $appEnv): int
{
    // Guardrail giống run() đợt 1.
    try {
        assertSeedEnv($appEnv, $dbName, $pdo);
    } catch (\RuntimeException $e) {
        fwrite(STDERR, "[seed-wave2] " . $e->getMessage() . "\n");
        return 1;
    }

    try {
        $pdo->beginTransaction();

        // Lấy id thực tế của fixture đợt 1 (lookup, KHÔNG hard-code =1).
        $cinemaId = (int) $pdo->query(
            "SELECT id FROM cinemas WHERE code = " . $pdo->quote(FIXTURE_CINEMA_CODE)
        )->fetchColumn();
        if ($cinemaId === 0) {
            throw new \RuntimeException(
                'Seed đợt 1 chưa chạy. Chạy `php bin/seed.php seed` trước.'
            );
        }
        $room1Id = (int) $pdo->query(
            "SELECT id FROM rooms WHERE cinema_id = {$cinemaId} AND code = 'R1'"
        )->fetchColumn();
        $room2Id = (int) $pdo->query(
            "SELECT id FROM rooms WHERE cinema_id = {$cinemaId} AND code = 'R2'"
        )->fetchColumn();
        $movieIds = [];
        foreach (
            ['fixture-loc-phuong-2026', 'fixture-ve-sau-cuoc-chien', 'fixture-mat-vuong-hau']
            as $slug
        ) {
            $movieIds[] = (int) $pdo->query(
                "SELECT id FROM movies WHERE slug = " . $pdo->quote($slug)
            )->fetchColumn();
        }
        $seatTypeIds = [];
        foreach (['standard', 'vip'] as $code) {
            $seatTypeIds[$code] = (int) $pdo->query(
                "SELECT id FROM seat_types WHERE code = " . $pdo->quote($code)
            )->fetchColumn();
        }
        if ($cinemaId === 0 || $room1Id === 0 || $room2Id === 0
            || in_array(0, $movieIds, true) || in_array(0, $seatTypeIds, true)
        ) {
            throw new \RuntimeException(
                'Thiếu fixture đợt 1 (cinema/room/movie/seat_type). '
                . 'Chạy `php bin/seed.php seed` trước.'
            );
        }

        // 1) Price rule (1 rule per (cinema, seat_type, format) — chỉ
        // 2D; không overlap priority vì valid_from NULL).
        seedPriceRules($pdo, $cinemaId, $seatTypeIds);

        // 2) 4 showtime mẫu (TASKS.md 3.2.2).
        $showtimeIds = seedShowtimes($pdo, $movieIds, $room1Id, $room2Id);

        // 3) showtime_seats cho 2 showtime 'open' — mỗi showtime 1-2 ghế.
        seedShowtimeSeats($pdo, $showtimeIds, $room1Id, $room2Id, $seatTypeIds);

        $pdo->commit();
        fwrite(STDOUT, "[seed-wave2] done. db={$dbName} env={$appEnv}\n");
        return 0;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "[seed-wave2] failed: " . $e->getMessage() . "\n");
        return 1;
    }
}

/**
 * @param array<string, int> $seatTypeIds ['standard' => id, 'vip' => id]
 */
function seedPriceRules(PDO $pdo, int $cinemaId, array $seatTypeIds): void
{
    $sql = "INSERT INTO price_rules (cinema_id, seat_type_id, format, "
        . "valid_from, valid_until, price_vnd, priority, is_active, "
        . "created_at, updated_at) "
        . "SELECT :cinema_id, :seat_type_id, :format, "
        . ":valid_from, :valid_until, :price_vnd, 0, 1, "
        . "UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) "
        . "FROM DUAL "
        . "WHERE NOT EXISTS ("
        . "  SELECT 1 FROM price_rules "
        . "  WHERE cinema_id = :c_check AND seat_type_id = :st_check "
        . "    AND format = :format_check "
        . "    AND valid_from <=> :valid_from_check"
        . ")";
    $stmt = $pdo->prepare($sql);

    foreach ($seatTypeIds as $code => $id) {
        $stmt->execute([
            ':cinema_id'        => $cinemaId,
            ':seat_type_id'     => $id,
            ':format'           => '2D',
            ':valid_from'       => null,
            ':valid_until'      => null,
            ':price_vnd'        => WAVE2_FIXTURE_PRICE_VND[$code],
            ':c_check'          => $cinemaId,
            ':st_check'         => $id,
            ':format_check'     => '2D',
            ':valid_from_check' => null,
        ]);
    }
}

/**
 * 4 showtime theo yêu cầu TASKS.md 3.2.2:
 *   - 1 sắp chiếu (status=open, starts_at gần hiện tại, sales_close_at gần)
 *   - 1 qua 00:00 (status=open, starts_at < 06:00 local)
 *   - 1 cancelled (status=cancelled)
 *   - 1 closed (status=closed, sales_close_at < now)
 *
 * Idempotency: khoá UQ showtimes(id, room_id) không dùng được (id PK auto
 * tăng); dùng (movie_id, room_id, starts_at) — UNIQUE? Không có. Dùng
 * INSERT ... WHERE NOT EXISTS trên title_snapshot = 'w2show-*' để
 * idempotency ổn định (các showtime khác cũng dùng title này).
 *
 * @return array<string, int>  Mỗi 'shortcut' (open1/open2/cancelled/closed) -> id
 */
function seedShowtimes(PDO $pdo, array $movieIds, int $room1Id, int $room2Id): array
{
    // Title snapshot dùng khoá ổn định. Nếu re-run, insert cùng title
    // (snapshot của cùng 1 suất) sẽ bị skip. Hơi yếu — 1 phim có thể
    // có nhiều suất cùng snapshot, nhưng test sẽ khẳng định idempotency
    // bằng cách chạy 2 lần và đếm COUNT.
    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

    // 4 fixture: [shortcut, room_id, movie_id, starts_offset_min, duration_min,
    //   status, sales_close_offset_from_starts_min, title_key]
    //   sales_close_offset_from_starts_min: phút so với starts_at.
    //     open1/open2: sales_close_at = starts_at - 30min.
    //     cancelled: NULL (không mở bán).
    //     closed:   sales_close_at = starts_at - 1h (đóng bán 1h trước khi
    //               chiếu, theo nghiệp vụ — và giờ đã qua starts_at).
    //   open3 ở R2 để có ghế vip 120.000 VND trong fixture showtime_seats.
    $fixtures = [
        ['open1',     $room1Id, $movieIds[0], +60,   120, 'open',      -30,  'w2show-open-1'],
        ['open2',     $room1Id, $movieIds[1], +180,  110, 'open',      -30,  'w2show-open-2-past-midnight'],
        ['open3',     $room2Id, $movieIds[2], +300,  100, 'open',      -30,  'w2show-open-3-vip'],
        ['cancelled', $room2Id, $movieIds[2], +240,  95,  'cancelled', null, 'w2show-cancelled'],
        ['closed',    $room2Id, $movieIds[0], -1440, 120, 'closed',    -60,  'w2show-closed'],
    ];

    $sql = "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, "
        . "occupied_until, sales_open_at, sales_close_at, "
        . "movie_title_snapshot, duration_minutes_snapshot, status, "
        . "created_at, updated_at) "
        . "SELECT :movie_id, :room_id, :starts_at, :ends_at, "
        . ":occupied_until, :sales_open_at, :sales_close_at, "
        . ":title, :duration, :status, "
        . "UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) "
        . "FROM DUAL "
        . "WHERE NOT EXISTS (SELECT 1 FROM showtimes "
        . "  WHERE movie_title_snapshot = :title_check)";
    $stmt = $pdo->prepare($sql);

    $out = [];
    foreach ($fixtures as [$key, $roomId, $movieId, $startOffsetMin, $durationMin,
                          $status, $salesCloseOffsetFromStartsMin, $titleKey]) {
        $startsAt = $now->modify("{$startOffsetMin} minutes");
        $endsAt = $startsAt->modify("+{$durationMin} minutes");
        $occupiedUntil = $endsAt->modify('+30 minutes');
        // sales_open_at: luôn trước sales_close_at. Cho open: mở 1 ngày trước.
        // Cho closed: mở 2 ngày trước, đóng 1h trước starts_at (cùng ngày
        // với closed theo offset). Cho cancelled: NULL.
        if ($status === 'cancelled') {
            $salesOpenAt = null;
            $salesCloseAt = null;
        } else {
            $salesOpenAt = $startsAt->modify('-1 day');
            $salesCloseAt = $salesCloseOffsetFromStartsMin === null
                ? null
                : $startsAt->modify("{$salesCloseOffsetFromStartsMin} minutes");
        }

        $stmt->execute([
            ':movie_id'        => $movieId,
            ':room_id'         => $roomId,
            ':starts_at'       => $startsAt->format('Y-m-d H:i:s'),
            ':ends_at'         => $endsAt->format('Y-m-d H:i:s'),
            ':occupied_until'  => $occupiedUntil->format('Y-m-d H:i:s'),
            ':sales_open_at'   => $salesOpenAt?->format('Y-m-d H:i:s'),
            ':sales_close_at'  => $salesCloseAt?->format('Y-m-d H:i:s'),
            ':title'           => $titleKey,
            ':duration'        => $durationMin,
            ':status'          => $status,
            ':title_check'     => $titleKey,
        ]);
        $out[$key] = (int) $pdo->query(
            "SELECT id FROM showtimes WHERE movie_title_snapshot = "
            . $pdo->quote($titleKey) . " LIMIT 1"
        )->fetchColumn();
    }
    return $out;
}

/**
 * Insert showtime_seats cho 2 suất 'open'. Mỗi suất lấy 1-2 ghế đầu tiên
 * trong room tương ứng, gán price_vnd theo seat_type (WAVE2_FIXTURE_PRICE_VND).
 * Suất cancelled/closed KHÔNG seed ghế.
 *
 * Ghi `row_index_snapshot` từ `seats.row_index` ngay lúc INSERT: đây là
 * thời điểm tạo inventory nên vị trí hàng vật lý là chân lý. Cột này cần
 * migration `2026_10_23_006_showtime_seats_row_index_snapshot` đã apply —
 * KHÔNG backfill hàng đã có (xem file migration).
 *
 * @param array<string, int> $showtimeIds
 * @param array<string, int> $seatTypeIds
 */
function seedShowtimeSeats(
    PDO $pdo,
    array $showtimeIds,
    int $room1Id,
    int $room2Id,
    array $seatTypeIds
): void {
    $sql = "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, "
        . "seat_type_id, seat_code_snapshot, row_label_snapshot, "
        . "col_index_snapshot, row_index_snapshot, seat_type_snapshot, price_vnd, status, "
        . "version, created_at, updated_at) "
        . "SELECT :showtime_id, :seat_id, :room_id, :seat_type_id, "
        . ":code, :row_label, :col_index, :row_index, :seat_type_label, :price_vnd, "
        . "'available', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) "
        . "FROM DUAL "
        . "WHERE NOT EXISTS (SELECT 1 FROM showtime_seats "
        . "  WHERE showtime_id = :st_check AND seat_id = :seat_check)";
    $stmt = $pdo->prepare($sql);

    // open1: R1, 2 ghế đầu tiên (standard).
    // `row_index` PHẢI nằm trong danh sách SELECT: chỉ ORDER BY không đưa cột
    // về kết quả, mà snapshot cần đúng giá trị đó tại thời điểm tạo inventory.
    $open1Seats = $pdo->query(
        "SELECT id, room_id, code, row_label, row_index, col_index, seat_type_id "
        . "FROM seats WHERE room_id = {$room1Id} "
        . "ORDER BY row_index ASC, col_index ASC LIMIT 2"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($open1Seats as $s) {
        $label = lookupSeatTypeLabel($pdo, (int) $s['seat_type_id']);
        $stmt->execute([
            ':showtime_id'   => $showtimeIds['open1'],
            ':seat_id'       => (int) $s['id'],
            ':room_id'       => (int) $s['room_id'],
            ':seat_type_id'  => (int) $s['seat_type_id'],
            ':code'          => $s['code'],
            ':row_label'     => $s['row_label'],
            ':col_index'     => (int) $s['col_index'],
            ':row_index'     => (int) $s['row_index'],
            ':seat_type_label' => $label,
            ':price_vnd'     => WAVE2_FIXTURE_PRICE_VND[$label] ?? 75000,
            ':st_check'      => $showtimeIds['open1'],
            ':seat_check'    => (int) $s['id'],
        ]);
    }

    // open2: R1, 1 ghế standard.
    $open2Seats = $pdo->query(
        "SELECT id, room_id, code, row_label, row_index, col_index, seat_type_id "
        . "FROM seats WHERE room_id = {$room1Id} "
        . "ORDER BY row_index ASC, col_index ASC LIMIT 1 OFFSET 2"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($open2Seats as $s) {
        $label = lookupSeatTypeLabel($pdo, (int) $s['seat_type_id']);
        $stmt->execute([
            ':showtime_id'   => $showtimeIds['open2'],
            ':seat_id'       => (int) $s['id'],
            ':room_id'       => (int) $s['room_id'],
            ':seat_type_id'  => (int) $s['seat_type_id'],
            ':code'          => $s['code'],
            ':row_label'     => $s['row_label'],
            ':col_index'     => (int) $s['col_index'],
            ':row_index'     => (int) $s['row_index'],
            ':seat_type_label' => $label,
            ':price_vnd'     => WAVE2_FIXTURE_PRICE_VND[$label] ?? 75000,
            ':st_check'      => $showtimeIds['open2'],
            ':seat_check'    => (int) $s['id'],
        ]);
    }

    // open3: R2, 1 ghế vip (id = 120 từ seedSeatsR2).
    $open3Seats = $pdo->query(
        "SELECT id, room_id, code, row_label, row_index, col_index, seat_type_id "
        . "FROM seats WHERE room_id = {$room2Id} AND seat_type_id IN ("
        . "SELECT id FROM seat_types WHERE code = 'vip') "
        . "ORDER BY row_index ASC, col_index ASC LIMIT 1"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($open3Seats as $s) {
        $label = lookupSeatTypeLabel($pdo, (int) $s['seat_type_id']);
        $stmt->execute([
            ':showtime_id'   => $showtimeIds['open3'],
            ':seat_id'       => (int) $s['id'],
            ':room_id'       => (int) $s['room_id'],
            ':seat_type_id'  => (int) $s['seat_type_id'],
            ':code'          => $s['code'],
            ':row_label'     => $s['row_label'],
            ':col_index'     => (int) $s['col_index'],
            ':row_index'     => (int) $s['row_index'],
            ':seat_type_label' => $label,
            ':price_vnd'     => WAVE2_FIXTURE_PRICE_VND[$label] ?? 120000,
            ':st_check'      => $showtimeIds['open3'],
            ':seat_check'    => (int) $s['id'],
        ]);
    }
}

function lookupSeatTypeLabel(PDO $pdo, int $seatTypeId): string
{
    $code = $pdo->query(
        "SELECT code FROM seat_types WHERE id = {$seatTypeId}"
    )->fetchColumn();
    return is_string($code) ? $code : 'standard';
}

// ================================================================
// Đợt 3 — Holds + Bookings + Concessions fixture (TASKS.md 3.3.1)
// ================================================================
//
// Phạm vi (theo docs/plans/2026-10-18-wave3-holds-bookings-concessions.md):
//   - 2 concessions (sku = w3fix-bap, w3fix-pepsi).
//   - 2 seat_holds (1 user đăng nhập + 1 session guest; cả 2 dùng showtime
//     fixture 'w2show-open-1' đã có sẵn từ đợt 2).
//   - 2 bookings (1 user đăng nhập + 1 có cả user_id và session_id NULL
//     để kiểm chứng schema, không đại diện đầy đủ guest). Mỗi booking
//     có public_code ngẫu nhiên nhưng INSERT ... SELECT ... FROM DUAL
//     WHERE NOT EXISTS chỉ dựa trên public_code. status='pending_payment'
//     để không trigger ck_bookings_confirmed_payment_required.
//   - 2 booking_items (1 mỗi booking, gắn vào 1 seat trong R1).
//   - KHÔNG seed user_sessions chung; tạo session tạm trong transaction,
//     cleanup ngay khi kết thúc (idempotency: SELECT DATABASE() check
//     trước; chỉ chạy trên cinema_booking_test).
//
// Nguyên tắc (phiên chốt):
//   - Idempotency: dùng khoá UQ ổn định (concessions.sku,
//     seat_holds.public_code, bookings.public_code,
//     booking_items(booking_id, seat_id)).
//   - Fixture nullable theo dictionary; 1 booking có cả user_id và
//     session_id NULL (chỉ kiểm tra schema, không đại diện guest).
//   - KHÔNG seed payment_transactions (thuộc đợt 4).
//   - KHÔNG gắn vào bin/seed.php CLI; runWave3() chỉ hàm nội bộ
//     để Wave3SeedTest gọi.

/**
 * Chạy fixture đợt 3 trong transaction. Trả về 0 nếu thành công, 1 nếu lỗi.
 * Hàm này ĐƯỢC gọi trực tiếp từ test (xem Wave3SeedTest::runSeedWave3).
 * KHÔNG gắn vào bin/seed.php CLI (chốt phiên hiện tại).
 *
 * @throws \RuntimeException khi guardrail vi phạm (do assertSeedEnv).
 */
function runWave3(PDO $pdo, string $dbName, string $appEnv): int
{
    try {
        assertSeedEnv($appEnv, $dbName, $pdo);
    } catch (\RuntimeException $e) {
        fwrite(STDERR, "[seed-wave3] " . $e->getMessage() . "\n");
        return 1;
    }

    try {
        $pdo->beginTransaction();

        // Lookup id thực tế từ fixture đợt 1+2 (KHÔNG hardcode).
        $open1Id = (int) $pdo->query(
            "SELECT id FROM showtimes WHERE movie_title_snapshot = 'w2show-open-1'"
        )->fetchColumn();
        if ($open1Id === 0) {
            throw new \RuntimeException(
                'Seed đợt 2 chưa chạy. Chạy runWave2() trước.'
            );
        }
        // Để KHÔNG phải tạo user/session tạm còn xót lại trong DB, cả 2
        // booking đều có user_id=NULL và session_id=NULL. Theo chốt
        // phiên hiện tại: "Booking với cả user_id và session_id NULL chỉ
        // kiểm tra schema, không đại diện đầy đủ guest". seat_holds cũng
        // đặt session_id=NULL vì không có session_id nào đang tồn tại
        // đảm bảo idempotent (user_sessions không seed chung).

        // 1) Concessions.
        seedConcessions($pdo);

        // 2) seat_holds.
        $hold1Id = seedSeatHold(
            $pdo,
            $open1Id,
            null,
            'w3fix-hold-1',
            10
        );
        $hold2Id = seedSeatHold(
            $pdo,
            $open1Id,
            null,
            'w3fix-hold-2',
            10
        );

        // 3) bookings — cả 2 đều user_id=NULL, session_id=NULL.
        $booking1Id = seedBooking(
            $pdo,
            null,
            null,
            $open1Id,
            $hold1Id,
            'w3fix-bk-1',
            100000,
            0
        );
        $booking2Id = seedBooking(
            $pdo,
            null,
            null,
            $open1Id,
            $hold2Id,
            'w3fix-bk-2',
            120000,
            20000
        );

        // 4) booking_items — mỗi booking 1 seat (2 seat khác nhau trong R1).
        seedBookingItems($pdo, $booking1Id, $booking2Id, $open1Id);

        // 5) booking_concessions — 1 record mỗi concession gắn vào booking1.
        seedBookingConcessions($pdo, $booking1Id);

        $pdo->commit();
        fwrite(STDOUT, "[seed-wave3] done. db={$dbName} env={$appEnv}\n");
        return 0;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "[seed-wave3] failed: " . $e->getMessage() . "\n");
        return 1;
    }
}

function seedConcessions(PDO $pdo): void
{
    $rows = [
        ['sku' => 'w3fix-bap',   'name' => 'Bắp rang bơ', 'price_vnd' => 45000],
        ['sku' => 'w3fix-pepsi', 'name' => 'Pepsi 500ml', 'price_vnd' => 25000],
    ];
    $sql = "INSERT INTO concessions (sku, name, price_vnd, is_active, created_at, updated_at)
            SELECT :sku, :name, :price, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM concessions WHERE sku = :sku_check)";
    $stmt = $pdo->prepare($sql);
    foreach ($rows as $r) {
        $stmt->execute([
            ':sku' => $r['sku'],
            ':name' => $r['name'],
            ':price' => $r['price_vnd'],
            ':sku_check' => $r['sku'],
        ]);
    }
}

function seedSeatHold(PDO $pdo, int $showtimeId, ?int $sessionId, string $publicCode, int $ttlMin): int
{
    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    $expiresAt = $now->modify("+{$ttlMin} minutes")->format('Y-m-d H:i:s');
    $hardExpiresAt = $now->modify('+30 minutes')->format('Y-m-d H:i:s'); // tối đa 30p từ now
    $sql = "INSERT INTO seat_holds (public_code, session_id, showtime_id, status,
                                    expires_at, hard_expires_at, created_at, updated_at)
            SELECT :pc, :sid, :st, 'active', :exp, :hard, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM seat_holds WHERE public_code = :pc_check)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':pc' => $publicCode,
        ':sid' => $sessionId,
        ':st' => $showtimeId,
        ':exp' => $expiresAt,
        ':hard' => $hardExpiresAt,
        ':pc_check' => $publicCode,
    ]);
    return (int) $pdo->query(
        "SELECT id FROM seat_holds WHERE public_code = " . $pdo->quote($publicCode)
    )->fetchColumn();
}

function seedBooking(
    PDO $pdo,
    ?int $userId,
    ?int $sessionId,
    int $showtimeId,
    ?int $holdId,
    string $publicCode,
    int $subtotalVnd,
    int $discountVnd
): int {
    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    $expiresAt = $now->modify('+30 minutes')->format('Y-m-d H:i:s');
    $totalVnd = $subtotalVnd - $discountVnd;
    $sql = "INSERT INTO bookings (public_code, user_id, session_id, showtime_id, hold_id,
                                  customer_name, customer_email, subtotal_vnd, discount_vnd,
                                  total_vnd, currency, status, expires_at, version,
                                  created_at, updated_at)
            SELECT :pc, :uid, :sid, :st, :hid, :cn, :ce, :sub, :disc, :tot, 'VND',
                   'pending_payment', :exp, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM bookings WHERE public_code = :pc_check)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':pc' => $publicCode,
        ':uid' => $userId,
        ':sid' => $sessionId,
        ':st' => $showtimeId,
        ':hid' => $holdId,
        ':cn' => 'W3 Fix Customer',
        ':ce' => 'w3fix-customer@w3fix.local',
        ':sub' => $subtotalVnd,
        ':disc' => $discountVnd,
        ':tot' => $totalVnd,
        ':exp' => $expiresAt,
        ':pc_check' => $publicCode,
    ]);
    return (int) $pdo->query(
        "SELECT id FROM bookings WHERE public_code = " . $pdo->quote($publicCode)
    )->fetchColumn();
}

function seedBookingItems(PDO $pdo, int $booking1Id, int $booking2Id, int $showtimeId): void
{
    // 2 ghế đầu tiên trong R1, đã có trong showtime_seats từ đợt 2.
    $seats = $pdo->query(
        "SELECT ss.seat_id, ss.seat_type_id, s.code, s.row_label, s.col_index
           FROM showtime_seats ss
           JOIN seats s ON s.id = ss.seat_id
          WHERE ss.showtime_id = {$showtimeId}
          ORDER BY s.row_index ASC, s.col_index ASC
          LIMIT 2"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($seats) < 2) {
        throw new \RuntimeException(
            "showtime_seats thiếu cho showtime id={$showtimeId} (cần ≥2 ghế)"
        );
    }

    $sql = "INSERT INTO booking_items (booking_id, showtime_id, seat_id,
                                       seat_code_snapshot, seat_type_snapshot,
                                       ticket_type_snapshot, unit_price_vnd,
                                       discount_vnd, final_price_vnd,
                                       created_at, updated_at)
            SELECT :bk, :st, :seat, :code, :stype, 'standard', :unit, :disc, :final,
                   UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM booking_items
                               WHERE booking_id = :bk_check AND seat_id = :seat_check)";
    $stmt = $pdo->prepare($sql);

    $assign = [
        [$booking1Id, $seats[0]],
        [$booking2Id, $seats[1]],
    ];
    // seat_type_snapshot = mã loại ghế (vd 'standard' / 'vip') — lookup
    // từ bảng seat_types theo seat_type_id.
    foreach ($assign as [$bk, $seat]) {
        $seatTypeCode = (string) $pdo->query(
            "SELECT st.code FROM seats s
               JOIN seat_types st ON st.id = s.seat_type_id
              WHERE s.id = " . (int) $seat['seat_id']
        )->fetchColumn();
        $stmt->execute([
            ':bk' => $bk,
            ':st' => $showtimeId,
            ':seat' => (int) $seat['seat_id'],
            ':code' => $seat['code'],
            ':stype' => $seatTypeCode !== '' ? $seatTypeCode : 'standard',
            ':unit' => 75000,
            ':disc' => 0,
            ':final' => 75000,
            ':bk_check' => $bk,
            ':seat_check' => (int) $seat['seat_id'],
        ]);
    }
}

function seedBookingConcessions(PDO $pdo, int $bookingId): void
{
    $rows = $pdo->query(
        "SELECT id, sku, name, price_vnd FROM concessions WHERE sku LIKE 'w3fix-%' ORDER BY sku"
    )->fetchAll(PDO::FETCH_ASSOC);

    $sql = "INSERT INTO booking_concessions (booking_id, concession_id, sku_snapshot,
                                             name_snapshot, quantity, unit_price_vnd,
                                             line_total_vnd, created_at, updated_at)
            SELECT :bk, :cid, :sku, :name, :qty, :unit, :line, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM booking_concessions
                               WHERE booking_id = :bk_check AND concession_id = :cid_check)";
    $stmt = $pdo->prepare($sql);

    // quantity map: w3fix-bap=2, w3fix-pepsi=3 (tổng 2+3=5 dòng / 2 concession)
    $qtyBySku = ['w3fix-bap' => 2, 'w3fix-pepsi' => 3];
    foreach ($rows as $r) {
        $qty = $qtyBySku[$r['sku']] ?? 1;
        $stmt->execute([
            ':bk' => $bookingId,
            ':cid' => (int) $r['id'],
            ':sku' => $r['sku'],
            ':name' => $r['name'],
            ':qty' => $qty,
            ':unit' => (int) $r['price_vnd'],
            ':line' => $qty * (int) $r['price_vnd'],
            ':bk_check' => $bookingId,
            ':cid_check' => (int) $r['id'],
        ]);
    }
}
