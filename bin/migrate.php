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
 *   php bin/migrate.php up|status --allow-dev-db   (mở đường DDL cho DB dev)
 *   php bin/migrate.php up|down --sql-client=<path>  (đường dẫn client SQL, mặc định /usr/bin/mysql)
 *     `--sql-client` là executable DO NGƯỜI VẬN HÀNH tin cậy chọn: không kiểm
 *     chữ ký, không allowlist. Ai truyền cờ này đã có quyền chạy code trong
 *     container `app`. Preflight chỉ xác nhận client chạy được (--version exit 0,
 *     có output) — KHÔNG dùng chuỗi --version làm bằng chứng đây là MySQL client.
 *
 * Biến môi trường (đọc qua App\Core\Database + config/cinema/database.php):
 *   CINEMA_DB_HOST, CINEMA_DB_PORT, CINEMA_DB_NAME, CINEMA_DB_USER, CINEMA_DB_PASSWORD
 *   CINEMA_APP_ENV (production → từ chối chạy up/down)
 *
 * Guardrail (chống trỏ nhầm DB) — logic ở bin/lib/migrate_safety.php:
 *   Mặc định từ chối nếu CINEMA_DB_NAME ∈ danh sách cấm:
 *     cinema_booking, mysql, information_schema, performance_schema, sys.
 *   `--allow-dev-db` mở DUY NHẤT `cinema_booking`, và chỉ khi Cả ba đúng:
 *     (1) cờ tường minh trên CLI, (2) CINEMA_APP_ENV khai báo TƯỜNG MINH = development,
 *     (3) SELECT DATABASE() trên connection thật khớp tên DB trong config.
 *   Cờ này KHÔNG mở DB hệ thống và KHÔNG mở `down` trên dev DB.
 *   Guard chạy trước MỌI DDL, kể cả CREATE TABLE schema_migrations.
 *   `down` từ chối với exit 15 khi DB đã có marker Laravel legacy baseline.
 *
 * `status` là lệnh CHỈ ĐỌC:
 *   - KHÔNG tạo bảng `schema_migrations`, KHÔNG DDL/DML.
 *   - Bảng metadata chưa có → mọi migration là "pending", không tạo bảng.
 *   - Lỗi connection / quyền truy cập → báo lỗi thật, KHÔNG coi là "chưa migrate".
 *
 * Executor DDL (client SQL, xem bin/lib/sql_client.php):
 *   - MỌI file `.up.sql` / `.down.sql` chạy qua client `mysql`, nội dung đi
 *     NGUYÊN VĂN qua stdin: không sửa file, không parser/split SQL, không đổi
 *     checksum. Không giữ đường `PDO::exec(cả khối)` riêng cho 001–004.
 *   - Lý do: `DELIMITER` là chỉ dẫn phía CLIENT; `PDO::exec()` đưa cả file cho
 *     server nên server coi `DELIMITER $$` là SQL (lỗi 1064) trong khi các câu
 *     trước đã implicit commit. Client hiểu `DELIMITER` nên chạy được trọn 005.
 *   - Client chạy BATCH (không `--force`): SQL lỗi ⇒ exit ≠ 0 và dừng tại câu đó.
 *   - Metadata ghi CHỈ sau khi client exit 0 VÀ đã giao ĐỦ byte SQL qua stdin.
 *     Broken pipe / client đọc một phần rồi thoại 0 / fwrite hụt dữ liệu ⇒ lỗi,
 *     không ghi metadata, không apply version sau. Lỗi khởi chạy/ghi option file
 *     ⇒ exit 13.
 *   - Mật khẩu không nằm trong argv/log: option file tạm trong `sys_get_temp_dir()`
 *     với quyền 0600, xoá trong `finally`. Client dùng ĐÚNG server/DB/user
 *     đã được guard xác nhận.
 *
 * `up` và `down` đều có PREFLIGHT:
 *   - Trước mọi DDL (kể cả CREATE TABLE schema_migrations), xác nhận executor
 *     sẵn sàng (client hiện diện và chạy được). Thiếu client ⇒ từ chối TOÀN
 *     LƯỢT (exit 12) trước khi tạo bảng metadata và trước khi apply/rollback
 *     version đầu tiên. `down` chỉ preflight khi CÓ version cần rollback.
 *   - Mọi file `.up.sql` của lượt `up` phải tồn tại và đọc được; thiếu ⇒ exit 14
 *     trước mọi DDL (nếu không, SQL rỗng đi qua client, client thoát 0 và
 *     metadata bị ghi cho version chưa hề chạy DDL nào).
 *   - `--to` giới hạn phạm vi: preflight chỉ liên quan version trong lượt đó.
 *
 * An toàn:
 * - KHÔNG in mật khẩu, DSN, stack trace ra STDOUT/STDERR.
 * - Mọi lỗi PDO ném PDOException; tool in thông báo ngắn gọn + mã lỗi.
 * - Migrations thực thi TUẦN TỰ (không song song) để tránh xung đột FK
 *   giữa các bảng khi nhiều migration chạy cùng lúc.
 */

use App\Core\Database;
use CinemaBooking\Migrate\MigrateRefused;
use CinemaBooking\Migrate\SqlClientFailed;
use function CinemaBooking\Migrate\assertClientReady;
use function CinemaBooking\Migrate\assertConnectedToTarget;
use function CinemaBooking\Migrate\assertDatabaseAllowed;
use function CinemaBooking\Migrate\assertLegacyDownAllowed;
use function CinemaBooking\Migrate\detectMetadataState;
use function CinemaBooking\Migrate\executeUp;
use function CinemaBooking\Migrate\rawAppEnv;
use function CinemaBooking\Migrate\redactSecrets;
use function CinemaBooking\Migrate\resolveAppliedVersions;
use function CinemaBooking\Migrate\runSqlFile;
use function CinemaBooking\Migrate\shouldEnsureMetadataTable;
use const CinemaBooking\Migrate\SQL_CLIENT_PATH;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/migrate_safety.php';
require __DIR__ . '/lib/sql_client.php';

// Tự load config giống public/index.php (composer.json autoload chỉ nạp
// `app/` + `tests/`). Tự bao hàm nếu thiếu.
$configFile = __DIR__ . '/../config/cinema/database.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "Missing config file: config/cinema/database.php\n");
    exit(2);
}
$config = require $configFile;

$command = $argv[1] ?? 'status';
$versionArg = null;
$allowDevDb = false;
$clientArg = null;
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--to=(.+)$/', $arg, $m)) {
        $versionArg = $m[1];
    } elseif ($arg === '--allow-dev-db') {
        $allowDevDb = true;
    } elseif (preg_match('/^--sql-client=(.+)$/', $arg, $m)) {
        $clientArg = $m[1];
    }
}

/**
 * Hàm in lỗi gọn. KHÔNG in password/DSN.
 */
function fail(string $msg, int $code = 1): never
{
    fwrite(STDERR, "[migrate] {$msg}\n");
    exit($code);
}

// Env đọc THẲNG, KHÔNG fallback: 'development' phải được khai báo tường minh.
$appEnv = rawAppEnv();

// Guard trước khi mở connection (và trước mọi DDL, kể cả tạo
// schema_migrations): tên DB có được phép chạy DDL không.
try {
    $configName = $config['name'] ?? null;
    $dbName = assertDatabaseAllowed(
        is_string($configName) ? $configName : null,
        $appEnv,
        $command,
        $allowDevDb
    );
} catch (MigrateRefused $e) {
    fail($e->getMessage(), $e->exitCode());
}

if ($appEnv === 'production' && in_array($command, ['up', 'down'], true)) {
    fail("Refusing to run '{$command}' in production environment. "
        . "Run migrations via a reviewed pipeline.", 4);
}

// Tạo Database (PDO sẽ lazy connect trong lần gọi đầu).
$database = new Database($config);

/**
 * Client SQL có dùng được không?
 *
 * Preflight `up` gọi hàm này TRƯỚC mọi DDL: thiếu client ⇒ từ chối toàn lượt.
 * Chỉ kiểm tra executable tồn tại + chạy được (`--version`), KHÔNG kết nối DB
 * (kết nối thật sẽ do chính lượt apply phát hiện, và lỗi đó cũng chặn metadata).
 */
function clientUsable(string $clientPath): bool
{
    if (!is_file($clientPath) || !is_executable($clientPath)) {
        return false;
    }

    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $process = @proc_open([$clientPath, '--version'], $descriptors, $pipes);
    if (!is_resource($process)) {
        return false;
    }

    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }

    return proc_close($process) === 0 && $out !== '';
}

/**
 * Chạy nội dung SQL của 1 version qua client, dùng ĐÚNG config đã được guard
 * xác nhận (host/port/name/user/password) — không lấy target từ nguồn khác.
 *
 * @return array{exit:int, stdout:string, stderr:string}
 */
function runClientForMigration(
    string $sql,
    string $version,
    string $dbName,
    array $dbConfig,
    string $clientPath
): array {
    try {
        return runSqlFile($dbConfig, $sql, $clientPath);
    } catch (SqlClientFailed $e) {
        // Không khởi chạy được client / không ghi được option file ⇒ chặn
        // metadata (ném lên ⇒ applyOne dừng trước bước INSERT).
        fail("UP failed for {$version} on database '{$dbName}': {$e->getMessage()}", 13);
    }
}

/**
 * Tóm tắt lỗi của client cho thông báo: redact mật khẩu trước, cắt ngắn.
 *
 * @param array{exit:int, stdout:string, stderr:string} $result
 * @param array<string,mixed> $dbConfig để lấy mật khẩu cần redact
 */
function clientErrorSummary(array $result, array $dbConfig): string
{
    $text = trim($result['stderr'] . "\n" . $result['stdout']);
    $text = redactSecrets($text, [
        (string) ($dbConfig['password'] ?? ''),
        (string) ($dbConfig['user'] ?? '') . ':' . (string) ($dbConfig['password'] ?? ''),
    ]);

    if ($text === '') {
        return 'The client produced no diagnostics.';
    }

    if (strlen($text) > \CinemaBooking\Migrate\SQL_CLIENT_OUTPUT_KEEP) {
        $text = '(...)' . substr($text, -\CinemaBooking\Migrate\SQL_CLIENT_OUTPUT_KEEP);
    }

    return str_replace(["\r\n", "\n"], ' ', $text);
}

/**
 * Tạo bảng metadata schema_migrations nếu chưa có.
 * Bảng này TÁCH khỏi bảng nghiệp vụ; theo dõi phiên bản migration đã áp dụng.
 */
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

/**
 * Tính checksum SHA-256 cho file SQL (dùng để phát hiện sửa file sau khi đã apply).
 */
function checksumOfFile(string $path): string
{
    return hash_file('sha256', $path);
}

/**
 * Đọc danh sách file migration từ thư mục database/migrations/.
 * Trả về mảng [['version' => '...', 'name' => '...', 'up' => path, 'down' => path], ...]
 */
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

/**
 * Bảng metadata `schema_migrations` có tồn tại không? (CHỈ ĐỌC)
 *
 * Dùng `SELECT ... FROM information_schema.tables` — không đụng DDL/DML.
 * Lỗi connection / quyền truy cập KHÔNG bị nuốt: chỉ trả false khi bảng
 * thực sự không tồn tại; mọi lỗi khác nổi lên để caller báo lỗi thật.
 */
function metadataTableExists(Database $db): bool
{
    $sql = 'SELECT COUNT(*) FROM information_schema.tables '
        . 'WHERE table_schema = DATABASE() AND table_name = \'schema_migrations\'';

    return (int) $db->pdo()->query($sql)->fetchColumn() > 0;
}

/**
 * Lấy danh sách version đã apply (đã sắp xếp theo version tăng dần).
 */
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

// Đường dev: sau khi đã có connection thật, xác nhận DB trên connection
// khớp tên DB trong config. CINEMA_DB_NAME là biến môi trường nên có thể
// nói dối; chỉ SELECT DATABASE() trên chính connection này mới đáng tin.
// Đặt TRƯỚC mọi DDL nên DB bị từ chối không hề đổi schema.
if ($allowDevDb && $dbName === \CinemaBooking\Migrate\DEV_DATABASE) {
    try {
        assertConnectedToTarget(
            $dbName,
            (string) $database->pdo()->query('SELECT DATABASE()')->fetchColumn()
        );
    } catch (MigrateRefused $e) {
        fail($e->getMessage(), $e->exitCode());
    }
}

if ($command === 'down') {
    try {
        $pdo = $database->pdo();
        $repositoryExists = (bool) $pdo->query(
            "SELECT EXISTS(SELECT 1 FROM information_schema.tables "
            . "WHERE table_schema = DATABASE() AND table_name = 'migrations')"
        )->fetchColumn();

        assertLegacyDownAllowed($repositoryExists, static function (string $marker) use ($pdo): bool {
            $statement = $pdo->prepare('SELECT EXISTS(SELECT 1 FROM migrations WHERE migration = ?)');
            $statement->execute([$marker]);
            return (bool) $statement->fetchColumn();
        });
    } catch (MigrateRefused $e) {
        fail($e->getMessage(), $e->exitCode());
    } catch (\PDOException $e) {
        fail('Cannot read Laravel legacy baseline state: PDOException code='
            . $e->getCode() . ' (connection, permission or schema problem).', 11);
    }
}

// ---- Đọc trạng thái metadata (CHỈ ĐỌC) ----
// `status` và `down` KHÔNG tạo bảng metadata. `up` tạo bảng metadata SAU khi
// preflight đã đạt (xem runUp → executeUp), để lượt bị từ chối không đụng DDL.
$metadataState = null;
try {
    $metadataState = detectMetadataState(
        static fn (): bool => metadataTableExists($database)
    );
} catch (\PDOException $e) {
    // Lỗi connection / quyền → báo lỗi thật, KHÔNG coi như "chưa migrate".
    fail('Cannot read schema_migrations state: PDOException code='
        . $e->getCode() . ' (connection or permission problem).', 11);
}

try {
    $applied = resolveAppliedVersions(
        $metadataState,
        static fn (): array => appliedVersions($database)
    );
} catch (\PDOException $e) {
    fail('Cannot read applied migrations: PDOException code='
        . $e->getCode() . ' (connection or permission problem).', 11);
}

switch ($command) {
    case 'status':
        printStatus($migrations, $applied);
        exit(0);

    case 'up':
        runUp(
            $database,
            $migrations,
            $applied,
            $versionArg,
            $dbName,
            $command,
            $metadataState,
            $config,
            $clientArg ?? SQL_CLIENT_PATH
        );
        exit(0);

    case 'down':
        runDown(
            $database,
            $migrations,
            $applied,
            $versionArg,
            $dbName,
            $config,
            $clientArg ?? SQL_CLIENT_PATH
        );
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
    string $dbName,
    string $command,
    string $metadataState,
    array $dbConfig,
    string $clientPath
): void {
    // executeUp() lo: (1) PREFLIGHT executor phải sẵn sàng → refuse TRƯỚC mọi
    // DDL; (2) apply tuần tự, mỗi version ghi metadata SAU khi client exit 0.
    try {
        $done = executeUp(
            $migrations,
            $applied,
            $versionArg,
            static function () use ($clientPath): void {
                assertClientReady($clientPath, clientUsable($clientPath));
            },
            static function () use ($database, $command, $metadataState): void {
                // Tạo bảng metadata CHỈ sau khi preflight đã đạt.
                if (shouldEnsureMetadataTable($command)
                    && $metadataState === \CinemaBooking\Migrate\METADATA_MISSING) {
                    ensureMigrationsTable($database);
                }
            },
            static function (string $version) use ($database, $migrations, $dbName, $dbConfig, $clientPath): void {
                $upPath = null;
                foreach ($migrations as $m) {
                    if ($m['version'] === $version) {
                        $upPath = $m['up'];
                        break;
                    }
                }
                // Chặn KHÔNG để SQL rỗng đi qua client (client thoát 0 ⇒ metadata
                // bị ghi cho version chưa hề chạy DDL nào). Preflight
                // assertUpFilesReadable() đã chặn trước mọi DDL; đây là lưới an toàn
                // cho file hỏng giữa lúc preflight và lúc apply.
                if ($upPath === null || !is_readable($upPath)) {
                    fail("Cannot read .up.sql for {$version}.", 14);
                }
                $sql = file_get_contents($upPath);
                if ($sql === false) {
                    fail("Cannot read {$upPath}.", 14);
                }
                applyOne($database, $version, $sql, checksumOfFile($upPath), $dbName, $dbConfig, $clientPath);
                echo "[up]   applied {$version}\n";
            }
        );
    } catch (MigrateRefused $e) {
        fail($e->getMessage(), $e->exitCode());
    }

    echo "[up] done. applied " . count($done) . " migration(s).\n";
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
    string $dbName,
    array $dbConfig,
    string $clientPath
): void {
    if ($applied === []) {
        echo "[down] no migrations to roll back.\n";
        return;
    }
    // PREFLIGHT đường down (mặc định của lượt `up`, chỉ giới hạn bởi `--to`):
    // thiếu client lẽ ra phải bị chặn TRƯỚC khi rollback version đầu tiên,
    // không phải sau khi đã chạy được nửa chuỗi. Cách chọn version và cấm
    // `down` trên dev KHÔNG đổi — chỉ thêm bước kiểm tra này.
    try {
        assertClientReady($clientPath, clientUsable($clientPath), 'down');
    } catch (MigrateRefused $e) {
        fail($e->getMessage(), $e->exitCode());
    }
    // Sắp theo thứ tự version giảm dần; rollback từng bản.
    $ordered = array_reverse($migrations);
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
        rollbackOne($database, $version, $sql, $dbName, $dbConfig, $clientPath);
        echo "[down] rolled back {$version}\n";
    }
    echo "[down] done.\n";
}

/**
 * Chạy UP cho 1 migration qua client SQL. Insert metadata SAU khi client exit 0.
 *
 * Nội dung file đi NGUYÊN VĂN qua stdin: không sửa file, không parser/split
 * SQL, không đổi checksum. Client chạy batch (không `--force`) nên SQL lỗi ở
 * đâu thì dừng ở đó và câu sau không chạy — nếu exit ≠ 0 thì KHÔNG ghi
 * metadata cho version này, và `executeUp()` dừng luôn (không apply version sau).
 *
 * `schema_migrations` vẫn ghi bằng PDO prepared statement: đó là 1 câu DML đơn
 * lẻ do PHP kiểm soát, không thuộc phạm vi "chạy file SQL của migration".
 */
function applyOne(
    Database $database,
    string $version,
    string $sql,
    string $checksum,
    string $dbName,
    array $dbConfig,
    string $clientPath
): void {
    $pdo = $database->pdo();

    // Chạy NGUYÊN VĂN file qua client `mysql` (nội dung đi qua stdin, không
    // sửa file, không split SQL). Client hiểu `DELIMITER` nên chạy được cả 005.
    $result = runClientForMigration($sql, $version, $dbName, $dbConfig, $clientPath);
    if ($result['exit'] !== 0) {
        // Client đã dừng tại câu lỗi (không --force) ⇒ KHÔNG ghi metadata,
        // KHÔNG apply version sau. Thông báo đã redact mật khẩu.
        fail("UP failed for {$version} on database '{$dbName}': SQL client "
            . "exit={$result['exit']}. " . clientErrorSummary($result, $dbConfig), 9);
    }

    // Ghi metadata CHỈ sau khi client exit 0.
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
    string $dbName,
    array $dbConfig,
    string $clientPath
): void {
    $pdo = $database->pdo();
    $result = runClientForMigration($sql, $version, $dbName, $dbConfig, $clientPath);
    if ($result['exit'] !== 0) {
        fail("DOWN failed for {$version} on database '{$dbName}': SQL client "
            . "exit={$result['exit']}. " . clientErrorSummary($result, $dbConfig), 9);
    }
    // Xoá metadata.
    $stmt = $pdo->prepare('DELETE FROM schema_migrations WHERE version = :version');
    $stmt->execute([':version' => $version]);
}
