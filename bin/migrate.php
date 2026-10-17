<?php

declare(strict_types=1);

/**
 * bin/migrate.php — công cụ migration PHP CLI cho cinema_booking.
 *
 * Mục đích (theo docs/integration-plan.md mục 1 + docs/database-design.md mục 6):
 * - Chạy schema migrations (DDL) thuần PHP, không phụ thuộc framework.
 * - Tự quản lý phiên bản qua bảng metadata `schema_migrations` (tách khỏi
 *   bảng nghiệp vụ).
 * - Mỗi migration có 2 file: `<version>_<name>.up.sql` và `.down.sql`, đặt
 *   trong `database/migrations/`. Tên file = phiên bản (timestamp YYYYMMDD
 *   + số thứ tự + tên ngắn).
 * - Down viết tay (MySQL DDL implicit commit — không thể ROLLBACK xuyên bảng).
 *
 * Lệnh:
 *   php bin/migrate.php up
 *   php bin/migrate.php down
 *   php bin/migrate.php status
 *   php bin/migrate.php up --to=<version>     (chỉ chạy tới version)
 *   php bin/migrate.php down --to=<version>   (chỉ rollback tới version, giữ nguyên version đó)
 *
 * Biến môi trường (đọc qua App\Core\Database + config/database.php):
 *   CINEMA_DB_HOST, CINEMA_DB_PORT, CINEMA_DB_NAME, CINEMA_DB_USER, CINEMA_DB_PASSWORD
 *   CINEMA_APP_ENV (production → từ chối chạy down; từ chối cả up nếu không
 *                   tồn tại DB schema_migrations vì production phải chạy bằng
 *                   pipeline được review).
 *
 * Guardrail (chống trỏ nhầm DB):
 *   Từ chối thực thi nếu CINEMA_DB_NAME ∈ danh sách cấm:
 *     cinema_booking, mysql, information_schema, performance_schema, sys.
 *
 * An toàn:
 * - KHÔNG in mật khẩu, DSN, stack trace ra STDOUT/STDERR.
 * - Mọi lỗi PDO ném PDOException; tool in thông báo ngắn gọn + mã lỗi.
 * - Migrations thực thi TUẦN TỰ (không song song) để tránh xung đột FK
 *   giữa các bảng khi nhiều migration chạy cùng lúc.
 */

use App\Core\Database;

require __DIR__ . '/../vendor/autoload.php';

// Tự load config giống public/index.php (composer.json autoload chỉ nạp
// `app/` + `tests/`). Tự bao gồm nếu thiếu.
$configFile = __DIR__ . '/../config/database.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "Missing config file: config/database.php\n");
    exit(2);
}
$config = require $configFile;

$command = $argv[1] ?? 'status';
$versionArg = null;
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--to=(.+)$/', $arg, $m)) {
        $versionArg = $m[1];
    }
}

// Danh sách tên DB cấm (chống trỏ nhầm vào DB dev / system).
const FORBIDDEN_DATABASES = [
    'cinema_booking',          // dev DB — không chạm
    'mysql',                   // system
    'information_schema',
    'performance_schema',
    'sys',
];

/**
 * Hàm in lỗi gọn. KHÔNG in password/DSN.
 */
function fail(string $msg, int $code = 1): never
{
    fwrite(STDERR, "[migrate] {$msg}\n");
    exit($code);
}

/**
 * Lấy tên DB từ config (env đã được require đọc).
 */
function resolveDbName(array $config): string
{
    $name = $config['name'] ?? '';
    if (!is_string($name) || $name === '') {
        fail('CINEMA_DB_NAME is empty.', 2);
    }
    if (in_array($name, FORBIDDEN_DATABASES, true)) {
        $env = getenv('CINEMA_APP_ENV') ?: 'development';
        // Cho phép development tự chạy trên dev DB? Tài liệu nói KHÔNG.
        // Nhưng đợt 1 chưa chạy seed, migration chỉ chạy test DB.
        // Vẫn cứng nhắc: KHÔNG bao giờ cho chạy trên dev DB.
        fail("Refusing to migrate against forbidden database: {$name}. "
            . "Use CINEMA_DB_NAME=cinema_booking_test (or another non-dev name).", 3);
    }
    return $name;
}

$dbName = resolveDbName($config);
$env = getenv('CINEMA_APP_ENV') ?: 'development';
if ($env === 'production' && in_array($command, ['up', 'down'], true)) {
    fail("Refusing to run '{$command}' in production environment. "
        . "Run migrations via a reviewed pipeline.", 4);
}

// Tạo Database (PDO sẽ lazy connect trong lần gọi đầu).
$database = new Database($config);

// Tạo bảng metadata schema_migrations nếu chưa có.
// Bảng này TÁCH khỏi bảng nghiệp vụ; theo dõi phiên bản migration đã áp dụng.
function ensureMigrationsTable(Database $db): void
{
    $sql = <<<'SQL'
        CREATE TABLE IF NOT EXISTS schema_migrations (
            version    VARCHAR(64)  NOT NULL,
            applied_at DATETIME(6)  NOT NULL,
            checksum   CHAR(64)     NOT NULL,
            PRIMARY KEY (version),
            KEY idx_schema_migrations_applied_at (applied_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
    SQL;
    $db->pdo()->exec($sql);
}

// Tính checksum SHA-256 cho file SQL (dùng để phát hiện sửa file sau khi đã apply).
function checksumOfFile(string $path): string
{
    return hash_file('sha256', $path);
}

// Đọc danh sách file migration từ thư mục database/migrations/.
// Trả về mảng [['version' => '...', 'name' => '...', 'up' => path, 'down' => path], ...]
function discoverMigrations(string $migrationsDir): array
{
    if (!is_dir($migrationsDir)) {
        return [];
    }
    $files = scandir($migrationsDir) ?: [];
    $pairs = [];
    foreach ($files as $f) {
        if (preg_match('/^(\d{4}(?:_\d{2}){2}_\d{3}_[a-z0-9_]+)\.(up|down)\.sql$/', $f, $m)) {
            $version = $m[1];
            $kind = $m[2];
            if (!isset($pairs[$version])) {
                $pairs[$version] = ['version' => $version, 'up' => null, 'down' => null];
            }
            $pairs[$version][$kind] = $migrationsDir . DIRECTORY_SEPARATOR . $f;
        }
    }
    ksort($pairs);
    return array_values($pairs);
}

// Lấy danh sách version đã apply (đã sắp xếp theo version tăng dần).
function appliedVersions(Database $db): array
{
    $rows = $db->pdo()->query('SELECT version, applied_at, checksum FROM schema_migrations ORDER BY version ASC')
        ->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $out[$r['version']] = $r;
    }
    return $out;
}

$migrationsDir = __DIR__ . '/../database/migrations';
$migrations = discoverMigrations($migrationsDir);

if ($migrations === [] && in_array($command, ['up', 'down'], true)) {
    fail("No migration files found in {$migrationsDir}.", 5);
}

// Đảm bảo bảng metadata tồn tại TRƯỚC khi chạy status/up/down.
ensureMigrationsTable($database);

$applied = appliedVersions($database);
$appliedVersions = array_keys($applied);

switch ($command) {
    case 'status':
        printStatus($migrations, $applied);
        exit(0);

    case 'up':
        runUp($database, $migrations, $applied, $versionArg, $dbName);
        exit(0);

    case 'down':
        runDown($database, $migrations, $applied, $versionArg, $dbName);
        exit(0);

    default:
        fail("Unknown command: {$command}. Use one of: status, up, down.", 6);
}

// ================== Hàm lệnh cụ thể ==================

function printStatus(array $migrations, array $applied): void
{
    echo "Migrations directory: " . realpath(__DIR__ . '/../database/migrations') . "\n";
    echo "Database name (from env CINEMA_DB_NAME): " . getenv('CINEMA_DB_NAME') . "\n";
    echo str_repeat('-', 80) . "\n";
    printf("%-40s %-22s %s\n", 'VERSION', 'STATUS', 'CHECKSUM');
    echo str_repeat('-', 80) . "\n";
    foreach ($migrations as $m) {
        $version = $m['version'];
        $status = isset($applied[$version]) ? 'applied' : 'pending';
        $checksum = $applied[$version]['checksum'] ?? '(not applied)';
        // Nếu đã apply nhưng checksum khác file hiện tại → cảnh báo
        if (isset($applied[$version]) && $m['up'] !== null) {
            $current = checksumOfFile($m['up']);
            if ($current !== $applied[$version]['checksum']) {
                $checksum = 'MISMATCH (db=' . substr($applied[$version]['checksum'], 0, 12)
                    . '..., file=' . substr($current, 0, 12) . '...)';
            }
        }
        printf("%-40s %-22s %s\n", $version, $status, $checksum);
    }
    echo str_repeat('-', 80) . "\n";
    echo "Total: " . count($migrations) . " file(s); "
        . count($applied) . " applied.\n";
}

/**
 * @param array<int, array{version:string, up:?string, down:?string}> $migrations
 * @param array<string, array{version:string, applied_at:string, checksum:string}> $applied
 */
function runUp(
    Database $database,
    array $migrations,
    array $applied,
    ?string $versionArg,
    string $dbName
): void {
    foreach ($migrations as $m) {
        $version = $m['version'];
        // Đã apply rồi thì bỏ qua (idempotent).
        if (isset($applied[$version])) {
            continue;
        }
        // Có --to: chỉ chạy đến version đó (bao gồm cả --to).
        if ($versionArg !== null && strcmp($version, $versionArg) > 0) {
            continue;
        }
        if ($m['up'] === null) {
            fail("Migration {$version} is missing .up.sql file.", 7);
        }
        $sql = file_get_contents($m['up']);
        if ($sql === false) {
            fail("Cannot read {$m['up']}.", 7);
        }
        $checksum = checksumOfFile($m['up']);
        applyOne($database, $version, $sql, $checksum, $dbName);
        echo "[up]   applied {$version}\n";
    }
    echo "[up] done.\n";
}

/**
 * @param array<int, array{version:string, up:?string, down:?string}> $migrations
 * @param array<string, array{version:string, applied_at:string, checksum:string}> $applied
 */
function runDown(
    Database $database,
    array $migrations,
    array $applied,
    ?string $versionArg,
    string $dbName
): void {
    if ($applied === []) {
        echo "[down] no migrations to roll back.\n";
        return;
    }
    // Sắp theo thứ tự version giảm dần; rollback từng bản.
    $ordered = array_reverse($migrations);
    $stopped = false;
    foreach ($ordered as $m) {
        $version = $m['version'];
        if (!isset($applied[$version])) {
            continue;
        }
        // --to=<v>: chỉ rollback tới (nhưng giữ) version <v>. Ví dụ: --to=001 →
        //   rollback 002 trở đi, giữ 001 đã apply.
        if ($versionArg !== null && strcmp($version, $versionArg) <= 0) {
            continue;
        }
        if ($m['down'] === null) {
            fail("Migration {$version} is missing .down.sql file. "
                . "Refusing to continue rollback (MySQL DDL implicit commit).", 8);
        }
        $sql = file_get_contents($m['down']);
        if ($sql === false) {
            fail("Cannot read {$m['down']}.", 7);
        }
        rollbackOne($database, $version, $sql, $dbName);
        echo "[down] rolled back {$version}\n";
    }
    echo "[down] done.\n";
}

/**
 * Chạy UP cho 1 migration. Insert metadata SAU khi DDL thành công.
 */
function applyOne(
    Database $database,
    string $version,
    string $sql,
    string $checksum,
    string $dbName
): void {
    $pdo = $database->pdo();
    try {
        // Tách câu lệnh theo `;` ở cuối dòng để chạy từng câu (DDL implicit
        // commit nên mỗi CREATE TABLE đã commit; chạy cả khối qua exec() vẫn
        // được vì không có DML nào phụ thuộc transaction ngầm).
        // Để đơn giản: exec cả khối; PDO MySQL chấp nhận nhiều câu cách nhau bởi `;`.
        $pdo->exec($sql);
    } catch (\PDOException $e) {
        $code = $e->getCode();
        // KHÔNG in message đầy đủ — có thể chứa đường dẫn/identifier.
        fail("UP failed for {$version} on database '{$dbName}': "
            . "PDOException code={$code} (check syntax/FK/UNIQUE/CHECK).", 9);
    }

    // Ghi metadata SAU khi DDL OK.
    $stmt = $pdo->prepare(
        'INSERT INTO schema_migrations (version, applied_at, checksum) '
        . 'VALUES (:version, UTC_TIMESTAMP(6), :checksum)'
    );
    $stmt->execute([':version' => $version, ':checksum' => $checksum]);
}

function rollbackOne(
    Database $database,
    string $version,
    string $sql,
    string $dbName
): void {
    $pdo = $database->pdo();
    try {
        $pdo->exec($sql);
    } catch (\PDOException $e) {
        $code = $e->getCode();
        fail("DOWN failed for {$version} on database '{$dbName}': "
            . "PDOException code={$code}.", 9);
    }
    // Xoá metadata.
    $stmt = $pdo->prepare('DELETE FROM schema_migrations WHERE version = :version');
    $stmt->execute([':version' => $version]);
}
