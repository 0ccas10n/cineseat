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
    $movies = [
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
    ];
    $genres = [
        // tmdb_id = NULL: schema không có UQ name, dùng name làm khoá ổn
        // định cho idempotency (kiểm tra app-level, KHÔNG qua UNIQUE index).
        // Tên đặt theo namespace 'fixture-genre-*' để dễ nhận diện fixture.
        ['tmdb_id' => null, 'name' => 'fixture-genre-action'],
        ['tmdb_id' => null, 'name' => 'fixture-genre-drama'],
        ['tmdb_id' => null, 'name' => 'fixture-genre-history'],
    ];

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
