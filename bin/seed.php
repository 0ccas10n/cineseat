<?php

declare(strict_types=1);

/**
 * bin/seed.php — công cụ seed DML cho cinema_booking (đợt 1).
 *
 * Tách bạch với bin/migrate.php: chỉ chèn dữ liệu mẫu (INSERT),
 * KHÔNG CREATE/ALTER/DROP TABLE.
 *
 * Lệnh:
 *   php bin/seed.php status      (in trạng thái DB)
 *   php bin/seed.php seed        (chạy fixture đợt 1 trong transaction)
 *
 * Phạm vi lượt này (theo kế hoạch 2026-10-18-wave1-seed.md):
 *   8 bảng nghiệp vụ đợt 1 liên quan catalog/identity-structure
 *   (cinemas, genres, movie_genres, movies, roles, rooms, seat_types, seats).
 *   KHÔNG seed users/user_roles/user_sessions. KHÔNG sinh/in/kiểm thử mật khẩu.
 *
 * Guardrail (theo lệnh người dùng):
 *  1. CINEMA_APP_ENV phải ∈ {dev, test}. Từ chối nếu thiếu/rỗng/khác.
 *  2. SELECT DATABASE() trên kết nối thật phải bằng 'cinema_booking_test'.
 *     Không chỉ dựa vào CINEMA_DB_NAME.
 *  3. DB nằm trong FORBIDDEN_DATABASES → từ chối.
 *  4. Schema đợt 1 chưa migrate (thiếu 1 trong 8 bảng nghiệp vụ) → gợi ý migrate.
 *
 * Guardrail áp dụng CẢ khi gọi seed runner trực tiếp từ test.
 */

use App\Core\Database;

require __DIR__ . '/../vendor/autoload.php';

const SEED_FORBIDDEN_DATABASES = [
    'cinema_booking',
    'mysql',
    'information_schema',
    'performance_schema',
    'sys',
];

const SEED_EXPECTED_TABLES = [
    'cinemas', 'genres', 'movie_genres', 'movies',
    'roles', 'rooms', 'seat_types', 'seats',
];

const SEED_ALLOWED_APP_ENVS = ['dev', 'test'];

/**
 * Áp dụng guardrail. Thoát với exit code khi vi phạm. Trả về [pdo, dbName, appEnv]
 * nếu pass. Hàm này có thể gọi từ test (require) hoặc từ CLI.
 *
 * @param array<string, mixed> $config
 * @return array{PDO, string, string} [pdo, dbName, appEnv]
 */
function assertSeedGuard(array $config, string $appEnv): array
{
    if (!in_array($appEnv, SEED_ALLOWED_APP_ENVS, true)) {
        fwrite(STDERR, "[seed] CINEMA_APP_ENV must be one of "
            . implode('|', SEED_ALLOWED_APP_ENVS) . "; got '" . $appEnv . "'.\n");
        exit(4);
    }

    $dbName = (string) ($config['name'] ?? '');
    if ($dbName === '') {
        fwrite(STDERR, "[seed] CINEMA_DB_NAME is empty.\n");
        exit(2);
    }
    if (in_array($dbName, SEED_FORBIDDEN_DATABASES, true)) {
        fwrite(STDERR, "[seed] Refusing to seed against forbidden database: {$dbName}.\n");
        exit(3);
    }

    $db = new Database($config);
    try {
        $pdo = $db->pdo();
    } catch (\PDOException $e) {
        fwrite(STDERR, "[seed] Cannot connect to {$dbName}: connection failed.\n");
        exit(6);
    }

    $actualDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($actualDb !== 'cinema_booking_test') {
        fwrite(STDERR, "[seed] Actual database on connection is '{$actualDb}', "
            . "expected 'cinema_booking_test'. Refusing to seed.\n");
        exit(7);
    }

    // SHOW TABLES (cách portable, không đòi quyền SELECT trên
    // information_schema.tables của user hiện tại).
    $existing = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_NUM) as $row) {
        $existing[] = $row[0];
    }
    $missing  = array_diff(SEED_EXPECTED_TABLES, $existing);
    if ($missing) {
        fwrite(STDERR, "[seed] Schema not ready. Missing: "
            . implode(', ', $missing) . ". Run: php bin/migrate.php up\n");
        exit(5);
    }

    return [$pdo, $actualDb, $appEnv];
}

// =============== CLI dispatch ===============

$configFile = __DIR__ . '/../config/cinema/database.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "[seed] Missing config file: config/cinema/database.php\n");
    exit(2);
}
$config = require $configFile;

// ENV check chạy TRƯỚC cả subcommand check (theo lệnh người dùng:
// từ chối giá trị CINEMA_APP_ENV thiếu/không hợp lệ ngay khi khởi động,
// không phụ thuộc subcommand).
$appEnv = getenv('CINEMA_APP_ENV') ?: '';
if (!in_array($appEnv, SEED_ALLOWED_APP_ENVS, true)) {
    fwrite(STDERR, "[seed] CINEMA_APP_ENV must be one of "
        . implode('|', SEED_ALLOWED_APP_ENVS) . "; got '" . $appEnv . "'.\n");
    exit(4);
}

$cmd = $argv[1] ?? null;
if ($cmd !== 'status' && $cmd !== 'seed') {
    fwrite(STDERR, "[seed] Usage: php bin/seed.php {status|seed}\n");
    exit(2);
}

[$pdo, $dbName, $appEnv] = assertSeedGuard($config, $appEnv);

if ($cmd === 'status') {
    fwrite(STDOUT, "[seed] db={$dbName} env={$appEnv}\n");
    foreach (SEED_EXPECTED_TABLES as $t) {
        $n = (int) $pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
        fwrite(STDOUT, "[seed] {$t}: {$n}\n");
    }
    exit(0);
}

// $cmd === 'seed'
require __DIR__ . '/../database/seeds/dev/seed_runner.php';
$exit = \CinemaBooking\Seed\run($pdo, $dbName, $appEnv);
exit($exit);
